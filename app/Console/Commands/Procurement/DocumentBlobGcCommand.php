<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupHandlerStatus;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\Handlers\DocumentBlobs;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:blobs:gc', description: 'Показать или очистить оригиналы ЕИС и блобы без ссылок')]
#[Signature('documents:blobs:gc {--apply : Применить включённую политику} {--limit=100 : Размер партии при удалении} {--policy= : Политика только для отчёта}')]
final class DocumentBlobGcCommand extends Command
{
    public function handle(CleanupPipeline $pipeline, DocumentBlobs $blobs, CleanupPolicyRepository $policies): int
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
        if (! is_int($hours) || $hours < 1) {
            $this->error('Укажите целое число часов хранения не меньше 1.');

            return self::INVALID;
        }
        $key = CleanupHandlerKey::DocumentsBlobs;
        $hours = $override === null ? $policies->get($key)->hours()
            : ($mode === RetentionMode::AfterAnalysis ? $hours : 0);
        $result = $apply
            ? $pipeline->run([$key], dryRun: false, limit: $limit)[$key->value]
            : $blobs->preview($mode, $hours);
        $this->line(($apply ? 'apply' : 'dry-run')." policy={$mode->value} eligible={$result->eligible} bytes={$result->bytes} evicted={$result->deleted} skipped={$result->skipped} failed={$result->failed} orphans={$result->orphans}");

        return $result->handlerStatus() === CleanupHandlerStatus::Success ? self::SUCCESS : self::FAILURE;
    }
}
