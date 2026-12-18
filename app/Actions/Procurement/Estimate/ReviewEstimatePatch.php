<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Estimate\Review\EstimatePatchRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateToContractMapper;
use App\Services\Procurement\Extraction\Overlay\EstimatePatchOverlayService;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class ReviewEstimatePatch
{
    public function __construct(
        private EstimatePatchRepository $patches,
        private EstimatePatchOverlayService $overlay,
        private EstimateToContractMapper $mapper,
        private ProcessTransaction $transaction,
    ) {}

    /** @return array{original:array<string,mixed>,current:array<string,mixed>,revision:int,hash:string,history:list<string>} */
    public function read(Estimate $estimate): array
    {
        return $this->snapshot($this->patches->get($estimate->id));
    }

    /** @return array{original:array<string,mixed>,current:array<string,mixed>,revision:int,hash:string,history:list<string>} */
    private function snapshot(Estimate $estimate): array
    {
        $base = $this->mapper->toContract($estimate);
        $base['total_amount'] = $estimate->total_amount;
        $current = $base;
        $revision = 0;
        $history = [];
        foreach ($this->patches->history($estimate->id) as $patch) {
            if (++$revision !== $patch->int('revision') || ! hash_equals($patch->string('base_hash'), self::hash($current))) {
                throw new InvalidArgumentException('Исходные данные сметы изменились. Требуется сверка версий.');
            }
            $current = $this->apply($current, $patch->string('operations'));
            $history[] = '#'.$revision.' · '.$patch->string('created_at').' · автор '.$patch->int('actor_id').' · '.$patch->string('reason');
        }

        return ['original' => $base, 'current' => $current, 'hash' => self::hash($current), 'revision' => $revision, 'history' => $history];
    }

    public function save(Estimate $estimate, User $actor, string $hash, int $revision, string $json, string $reason): void
    {
        if (! $actor->hasPermission(EstimatePermission::Update, panelId: 'admin')) {
            throw new AuthorizationException;
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 512 || strlen($json) > 65536 || str_contains($json, '\\u0000') || str_contains($reason, "\0")) {
            throw new InvalidArgumentException('Укажите обоснование до 512 символов и изменения до 64 КиБ.');
        }
        $this->transaction->run(function () use ($estimate, $actor, $hash, $revision, $json, $reason): void {
            $state = $this->snapshot($this->patches->get($estimate->id, lock: true));
            if ($state['revision'] !== $revision || ! hash_equals($state['hash'], $hash)) {
                throw new InvalidArgumentException('Смета уже изменилась. Откройте её заново.');
            }
            if (self::hash($this->apply($state['current'], $json)) === $hash) {
                throw new InvalidArgumentException('Нет изменений для сохранения.');
            }
            $this->patches->append($estimate->id, $revision + 1, $actor->id, $reason, $hash, $json);
        });
    }

    /** @param array<string,mixed> $document
     * @return array<string,mixed> */
    private function apply(array $document, string $json): array
    {
        $ops = json_decode($json, true, 64);
        if (! is_array($ops) || ! array_is_list($ops) || $ops === [] || count($ops) > 100 || ! str_starts_with(ltrim($json), '[')) {
            throw new InvalidArgumentException('Ожидается список из 1–100 операций JSON Patch.');
        }
        $checked = [];
        foreach ($ops as $op) {
            if (! is_array($op) || ! is_string($op['op'] ?? null) || ! is_string($op['path'] ?? null)
                || ! in_array($op['op'], ['test', 'replace', 'remove', 'add'], true)
                || ($op['op'] !== 'remove' && ! array_key_exists('value', $op))) {
                throw new InvalidArgumentException('Проверьте поля op, path и value.');
            }
            $checked[] = ['op' => $op['op'], 'path' => $op['path'], 'value' => $op['value'] ?? null];
        }
        $result = $this->overlay->apply($document, $checked);
        if (array_filter(array_keys($result), 'is_int') !== [] || ! is_array($result['rows'] ?? null) || ! array_is_list($result['rows'])
            || ($result['ordinal'] ?? null) !== ($document['ordinal'] ?? null)) {
            throw new InvalidArgumentException('Сохраните номер сметы и список строк.');
        }

        /** @var array<string,mixed> $result */
        return $result;
    }

    /** @param array<array-key,mixed> $document */
    private static function hash(array $document): string
    {
        return hash('sha256', json_encode(self::ordered($document), JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed> */
    private static function ordered(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::ordered($child);
            }
        }

        return $value;
    }
}
