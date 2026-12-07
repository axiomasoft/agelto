<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:purge-temp')]
#[Signature('documents:purge-temp {--seconds= : Override stale threshold in seconds}')]
final class PurgeTemporaryFilesCommand extends Command
{
    public function handle(): int
    {
        $override = $this->option('seconds');
        $seconds = is_numeric($override)
            ? (int) $override
            : config('documents.temporary_stale_seconds', 86400);

        if (! is_int($seconds) || $seconds < 1) {
            throw new \UnexpectedValueException('documents.temporary_stale_seconds must be a positive integer.');
        }

        $removed = PipelineTemporaryFile::purgeOlderThan($seconds);
        $this->info("Removed stale pipeline temporary entries: {$removed}.");

        return self::SUCCESS;
    }
}
