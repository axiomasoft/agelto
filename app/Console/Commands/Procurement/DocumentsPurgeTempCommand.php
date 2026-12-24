<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupHandlerStatus;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Cleanup\CleanupPipeline;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:purge-temp', description: 'Удалить устаревшие временные файлы и рабочие каталоги конвейера документов')]
#[Signature('documents:purge-temp {--seconds= : Максимальный возраст в секундах (по умолчанию documents.temporary_stale_seconds)}')]
final class DocumentsPurgeTempCommand extends Command
{
    public function handle(CleanupPipeline $pipeline, CleanupPolicyRepository $policies): int
    {
        $key = CleanupHandlerKey::DocumentsTemporary;
        $override = $this->option('seconds');
        if (! is_string($override) || trim($override) === '') {
            $result = $pipeline->run([$key], dryRun: false)[$key->value];
            if ($result->handlerStatus() !== CleanupHandlerStatus::Success) {
                return self::FAILURE;
            }
            $removed = $result->deleted;
        } else {
            // Ручной режим с точностью до секунды сохранён для обслуживания рабочего каталога.
            $seconds = filter_var(trim($override), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($seconds === false) {
                $this->error('Укажите положительный порог --seconds.');

                return self::INVALID;
            }
            $policy = $policies->get($key);
            if (! $policy->active()) {
                return self::FAILURE;
            }
            $removed = PipelineTemporaryFile::purgeOlderThan($seconds, $policy->batch_limit);
        }
        $this->info("Удалено устаревших временных объектов конвейера: {$removed}.");

        return self::SUCCESS;
    }
}
