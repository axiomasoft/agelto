<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:blobs:gc', description: 'Показать объём исходников ЕИС для очистки или применить включённую политику хранения')]
#[Signature('documents:blobs:gc {--apply : Применить включённую политику} {--limit=100 : Размер партии при удалении} {--policy= : Политика только для отчёта}')]
final class DocumentBlobGcCommand extends Command
{
    public function handle(BlobRetentionRepository $repository, DocumentBlobEviction $eviction): int
    {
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
        if ($mode === RetentionMode::AfterAnalysis && (! is_int($hours) || $hours < 1)) {
            $this->error('Укажите целое число часов хранения не меньше 1.');

            return self::INVALID;
        }
        $policy = new BlobRetentionPolicy($mode);
        $eligible = $bytes = $evicted = $failed = $skipped = 0;
        $cursor = RetentionCursor::originals(Config::string('documents.retention.platform'), $mode);
        $rows = $apply
            ? $repository->scan($policy, $cursor->position(), max(10, $limit * 2))
            : $repository->candidates($policy);
        $lastExamined = null;
        foreach ($rows as $id => $candidate) {
            $lastExamined = $id;
            if ($candidate === null) {
                continue;
            }
            $eligible++;
            $bytes += $candidate->blob->sizeBytes;
            if (! $apply) {
                continue;
            }
            try {
                if ($eviction->evict($candidate, $policy)) {
                    $evicted++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $error) {
                $failed++;
                $this->error('Ошибка обработки оригинала '.$candidate->blob->id->value.' ('.$error::class.').');
            }
            if ($evicted >= $limit) {
                break;
            }
        }
        if ($apply && $lastExamined !== null) {
            $cursor->advance($lastExamined);
        }
        $this->line(($apply ? 'apply' : 'dry-run')." policy={$mode->value} eligible={$eligible} bytes={$bytes} evicted={$evicted} skipped={$skipped} failed={$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
