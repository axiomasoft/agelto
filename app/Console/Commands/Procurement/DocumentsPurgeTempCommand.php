<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:purge-temp', description: 'Удалить устаревшие временные файлы и рабочие каталоги конвейера документов')]
#[Signature('documents:purge-temp {--seconds= : Максимальный возраст в секундах (по умолчанию documents.temporary_stale_seconds)}')]
final class DocumentsPurgeTempCommand extends Command
{
    public function handle(): int
    {
        $override = $this->option('seconds');
        $rawSeconds = is_string($override) && trim($override) !== ''
            ? trim($override)
            : config('documents.temporary_stale_seconds', 86400);

        $seconds = filter_var($rawSeconds, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($seconds === false) {
            $this->error('Некорректный порог --seconds: ожидается положительное целое число секунд.');

            return self::INVALID;
        }

        $removed = PipelineTemporaryFile::purgeOlderThan($seconds);
        $this->info("Удалено устаревших временных объектов конвейера: {$removed}.");

        return self::SUCCESS;
    }
}
