<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Services\Procurement\Document\BlobRetentionPolicy;
use App\Services\Procurement\Document\DocumentBlobEviction;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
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
        // Rotate a bounded batch so a damaged object or repeated veto cannot starve the next document.
        $cursorKey = 'documents.retention.cursor.'.Config::string('documents.retention.platform').'.'.$mode->value;
        $after = $apply ? Cache::get($cursorKey, 0) : 0;
        foreach ($repository->candidates($policy, is_int($after) ? $after : 0) as $candidate) {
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
            if ($evicted >= $limit || $eligible >= max(10, $limit * 2)) {
                Cache::put($cursorKey, $candidate->documentId, now()->addDay());
                break;
            }
        }
        $this->line(($apply ? 'apply' : 'dry-run')." policy={$mode->value} eligible={$eligible} bytes={$bytes} evicted={$evicted} skipped={$skipped} failed={$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
