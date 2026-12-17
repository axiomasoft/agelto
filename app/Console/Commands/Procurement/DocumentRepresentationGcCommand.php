<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\DocumentRepresentationEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:representations:gc', description: 'Проверить срок хранения заменённых представлений и архивировать их метаданные')]
#[Signature('documents:representations:gc {--non-estimates : Удалить байты представлений подтверждённых несметных документов} {--apply : Освободить ссылки} {--limit=100 : Размер партии}')]
final class DocumentRepresentationGcCommand extends Command
{
    public function handle(RepresentationRetentionRepository $repository, DocumentRepresentationEviction $eviction, EvictedDocumentRepository $evicted, DocumentBlobEviction $blobs): int
    {
        $apply = $this->option('apply') === true;
        $days = Config::get('documents.retention.representation_days');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (! is_int($days) || $days < 1 || $days > 36500 || $limit === false) {
            $this->error('Проверьте срок хранения от 1 до 36500 дней и размер партии от 1 до 1000.');

            return self::INVALID;
        }
        if ($apply && ! Config::boolean('documents.retention.representations_enabled')) {
            $this->error('Очистка представлений выключена.');

            return self::FAILURE;
        }
        if ($this->option('non-estimates') === true) {
            if ($apply && ! Config::boolean('documents.retention.enabled')) {
                $this->error('Очистка оригиналов выключена.');

                return self::FAILURE;
            }

            return $this->nonEstimates($evicted, $blobs, $limit, $apply);
        }
        $cursor = RetentionCursor::representations($days);
        $rows = $repository->candidates($days, $limit, $apply ? $cursor->position() : 0);
        $failed = $retired = 0;
        if ($apply && $rows !== []) {
            foreach ($rows as $candidate) {
                try {
                    $retired += (int) $eviction->retire($candidate, $days);
                } catch (\Throwable $failure) {
                    $failed++;
                    $this->error('Ошибка архивации представления '.$candidate->id.' ('.$failure::class.').');
                }
            }
            // Повреждённая замена не должна блокировать все следующие партии.
            $cursor->advance($rows[array_key_last($rows)]->id);
        }
        $this->line(($apply ? 'apply' : 'dry-run').' eligible='.count($rows).' archived='.$retired.' failed='.$failed);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function nonEstimates(EvictedDocumentRepository $repository, DocumentBlobEviction $eviction, int $limit, bool $apply): int
    {
        $cursor = RetentionCursor::evictedRepresentations();
        $rows = $repository->representations($limit, $cursor->position());
        $failed = $evicted = $eligible = $bytes = 0;
        foreach ($rows as $id => $row) {
            if ($row === null) {
                continue;
            }
            $eligible++;
            $bytes += $row->int('size_bytes');
            if ($apply) {
                try {
                    $evicted += (int) $eviction->evictRepresentation($row);
                } catch (\Throwable $failure) {
                    $failed++;
                    $this->error('Ошибка очистки представления '.$id.' ('.$failure::class.').');
                }
            }
        }
        if ($apply && $rows !== []) {
            $cursor->advance(array_key_last($rows));
        }
        $this->line(($apply ? 'apply' : 'dry-run')." eligible={$eligible} bytes={$bytes} evicted={$evicted} failed={$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
