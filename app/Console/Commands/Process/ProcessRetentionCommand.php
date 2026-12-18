<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Services\Cleanup\CleanupPipeline;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:retention')]
#[Signature('process:retention {--limit=500} {--batches=1}')]
final class ProcessRetentionCommand extends Command
{
    public function handle(CleanupPipeline $pipeline): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $batches = filter_var($this->option('batches'), FILTER_VALIDATE_INT);
        if (! $limit || ! $batches || $limit < 1 || $batches < 1) {
            return self::INVALID;
        }

        $keys = ['process.transitions', 'process.outbox', 'process.raw', 'process.staged', 'analysis.diagnostics', 'documents.temporary'];
        $published = 0;
        $exit = self::SUCCESS;
        for ($batch = 0; $batch < min(100, $batches) && $keys !== []; $batch++) {
            $results = $pipeline->run($keys, dryRun: false, limit: $limit);
            $keys = [];
            foreach ($results as $key => $result) {
                if ($key === 'process.outbox') {
                    $published += $result->deleted;
                }
                if ($result->failed > 0) {
                    $exit = self::FAILURE;
                } elseif (in_array($key, ['process.outbox', 'process.raw'], true) && $result->deleted >= $limit) {
                    $keys[] = $key;
                }
            }
        }
        $this->info("Published outbox messages removed: {$published}.");

        return $exit;
    }
}
