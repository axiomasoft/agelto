<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:blobs:gc', description: 'Показать или очистить оригиналы ЕИС и блобы без ссылок')]
#[Signature('documents:blobs:gc {--apply : Применить включённую политику} {--limit=100 : Размер партии при удалении} {--policy= : Политика только для отчёта}')]
final class DocumentBlobGcCommand extends Command
{
    public function handle(
        BlobRetentionRepository $repository,
        DocumentBlobEviction $eviction,
        ArtifactGcRepository $artifacts,
        ArtifactGarbageCollector $collector,
    ): int {
        $override = $this->option('policy');
        $apply = $this->option('apply') === true;
        if ($apply && ($override !== null || ! Config::boolean('documents.retention.enabled'))) {
            $this->error('Удаление требует включённой политики без переопределения --policy.');

            return self::FAILURE;
        }
        $mode = RetentionMode::tryFrom(is_string($override) ? $override : Config::string('documents.retention.policy'));
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($mode === null || $limit === false) {
            $this->error('Выберите combined, after_analysis, after_processing или after_closure и размер партии от 1 до 1000.');

            return self::INVALID;
        }

        $hours = Config::get('documents.retention.after_analysis_hours');
        if (! is_int($hours) || $hours < 1) {
            $this->error('Укажите целое число часов хранения не меньше 1.');

            return self::INVALID;
        }
        $policy = new BlobRetentionPolicy($mode);
        $eligible = $orphans = $bytes = $evicted = $failed = $skipped = 0;
        $cursor = RetentionCursor::originals(Config::string('documents.retention.platform'), $mode);
        $budget = $apply ? max(10, $limit * 2) : PHP_INT_MAX;
        $originals = $repository->scan($policy, $apply ? $cursor->position() : 0, $budget);
        $lastExamined = null;
        $removedSources = [];
        foreach ($this->candidates($originals, $artifacts, $budget) as $id => $candidate) {
            if (is_int($id)) {
                $lastExamined = $id;
            }
            if ($candidate === null) {
                continue;
            }
            // Страница может содержать и архив, и его вложения. После удаления архива
            // вложения уже нельзя проверить, а в отчёте нельзя дважды считать место.
            if ($candidate instanceof BlobRetentionCandidate && isset($removedSources[$candidate->sourceDocumentId])) {
                continue;
            }
            $blob = $candidate instanceof BlobReference ? $candidate : $candidate->blob;
            $orphans += (int) ($candidate instanceof BlobReference);
            $eligible++;
            $bytes += $blob->sizeBytes;
            if (! $apply) {
                if ($candidate instanceof BlobRetentionCandidate && $candidate->archive === null) {
                    $removedSources[$candidate->documentId] = true;
                }

                continue;
            }
            try {
                if ($candidate instanceof BlobReference) {
                    $ticket = $artifacts->markDeletion($candidate, ArtifactGcRepository::ORPHAN_GRACE_SECONDS);
                    $removed = $ticket !== null && $collector->deleteMarked($ticket);
                } else {
                    $removed = $eviction->evict($candidate, $policy);
                }
                if ($removed) {
                    $evicted++;
                    if ($candidate instanceof BlobRetentionCandidate && $candidate->archive === null) {
                        $removedSources[$candidate->documentId] = true;
                    }
                } else {
                    $skipped++;
                }
            } catch (\Throwable $error) {
                $failed++;
                $this->error('Ошибка обработки блоба '.$blob->id->value.' ('.$error::class.').');
            }
            if ($evicted >= $limit) {
                break;
            }
        }
        if ($apply && $lastExamined !== null) {
            $cursor->advance($lastExamined);
        }
        $this->line(($apply ? 'apply' : 'dry-run')." policy={$mode->value} eligible={$eligible} bytes={$bytes} evicted={$evicted} skipped={$skipped} failed={$failed} orphans={$orphans}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Курсор оригиналов числовой. Сироты идут отдельно по времени проверки и UUID.
     *
     * @param  \Generator<int, BlobRetentionCandidate|null>  $originals
     * @return \Generator<int|string, BlobRetentionCandidate|BlobReference|null>
     */
    private function candidates(\Generator $originals, ArtifactGcRepository $artifacts, int $budget): \Generator
    {
        yield from $originals;

        $verifiedAt = $id = null;
        do {
            $size = min(100, $budget);
            $batch = $artifacts->unreferencedBatch(ArtifactGcRepository::ORPHAN_GRACE_SECONDS, $size, $verifiedAt, $id);
            foreach ($batch as $item) {
                $verifiedAt = $item->verifiedAt;
                $id = $item->blob->id;
                yield $id->value => $item->blob;
            }
            $budget -= count($batch);
        } while (count($batch) === $size && $budget > 0);
    }
}
