<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupHandlerStatus;
use App\Services\Cleanup\CleanupPipeline;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:representations:gc', description: 'Проверить срок хранения заменённых представлений и архивировать их метаданные')]
#[Signature('documents:representations:gc {--non-estimates : Удалить байты представлений подтверждённых несметных документов} {--apply : Освободить ссылки} {--limit=100 : Размер партии}')]
final class DocumentRepresentationGcCommand extends Command
{
    public function handle(CleanupPipeline $pipeline): int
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
        $nonEstimates = $this->option('non-estimates') === true;
        $key = $nonEstimates ? CleanupHandlerKey::DocumentsNonEstimates : CleanupHandlerKey::DocumentsRepresentations;
        $result = $pipeline->run([$key], dryRun: ! $apply, limit: $limit)[$key->value];
        $stats = $nonEstimates ? "bytes={$result->bytes} evicted={$result->deleted}" : "archived={$result->archived}";
        $this->line(($apply ? 'apply' : 'dry-run')." eligible={$result->eligible} {$stats} failed={$result->failed}");

        return $result->handlerStatus() === CleanupHandlerStatus::Success ? self::SUCCESS : self::FAILURE;
    }
}
