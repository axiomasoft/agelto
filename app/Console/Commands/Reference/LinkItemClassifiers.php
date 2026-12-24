<?php

declare(strict_types=1);

namespace App\Console\Commands\Reference;

use App\Repositories\Procurement\ProcurementDetailStoreRepository;
use App\Services\Reference\ClassifierResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Проверяет недостающие связи ОКПД2 и КТРУ по сохранённым полям позиций')]
#[AsCommand(name: 'ref:link-item-classifiers')]
#[Signature('ref:link-item-classifiers {--after=0} {--limit=100} {--apply : Заполнить пустые связи по точному коду}')]
final class LinkItemClassifiers extends Command
{
    public function handle(ProcurementDetailStoreRepository $store, ClassifierResolver $resolver): int
    {
        $after = filter_var($this->option('after'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! is_int($after) || $after < 0 || ! is_int($limit) || $limit < 1 || $limit > 500) {
            $this->error('Требуется after >= 0 и limit от 1 до 500.');

            return self::FAILURE;
        }

        $apply = $this->option('apply') === true;
        $report = DB::transaction(static function () use ($store, $resolver, $after, $limit, $apply): array {
            $items = $store->classifierBatch($after, $limit, $apply);
            $matched = $unresolved = 0;
            foreach ($items as $item) {
                $evidence = $item->getAttribute('classifier_evidence');
                if (! is_array($evidence)) {
                    throw new \UnexpectedValueException('Недопустимая структура полей классификатора.');
                }
                $links = [];
                foreach (['okpd2', 'ktru'] as $scheme) {
                    $code = $evidence[$scheme] ?? null;
                    if (! is_string($code) || $item->getAttribute($scheme.'_ref_id') !== null) {
                        continue;
                    }
                    $id = $scheme === 'okpd2' ? $resolver->resolveOkpd2($code) : $resolver->resolveKtru($code);
                    if ($id === null) {
                        $unresolved++;

                        continue;
                    }
                    $links[$scheme] = $id;
                    $matched++;
                }
                if ($apply && $links !== []) {
                    $store->fillClassifierLinks($item, $links['okpd2'] ?? null, $links['ktru'] ?? null);
                }
                $after = $item->getKey();
            }

            return ['applied' => $apply, 'items' => $items->count(), 'matched' => $matched, 'unresolved' => $unresolved, 'after' => $after];
        });

        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
