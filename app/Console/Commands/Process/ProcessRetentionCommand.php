<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use App\Services\Procurement\Process\Diagnostics\RawArtifactRetention;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:retention')]
#[Signature('process:retention {--limit=500 : Maximum rows per batch for retired raw objects and published outbox messages} {--batches=1 : Maximum sequential batches per run}')]
final class ProcessRetentionCommand extends Command
{
    private const int OUTBOX_RETENTION_DAYS = 7;

    private const int STAGED_OUTBOUND_TTL_SECONDS = 7200;

    private const float MAX_WALL_SECONDS = 20.0;

    public function handle(RawArtifactRetention $raw, OutboxRepository $outbox, ?AnalysisDiagnosticsSandbox $diagnosticsSandbox = null): int
    {
        $seconds = config('documents.temporary_stale_seconds');
        if (! is_int($seconds) || $seconds < 1) {
            throw new \UnexpectedValueException('documents.temporary_stale_seconds must be a positive integer.');
        }
        $result = $this->call('process:prune-history');
        if ($result !== self::SUCCESS) {
            return $result;
        }
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $batches = max(1, min(100, (int) $this->option('batches')));
        $deadline = microtime(true) + self::MAX_WALL_SECONDS;

        $published = 0;
        for ($i = 0; $i < $batches && microtime(true) < $deadline; $i++) {
            $batch = $outbox->prunePublished(retentionDays: self::OUTBOX_RETENTION_DAYS, limit: $limit);
            $published += $batch;
            if ($batch < $limit) {
                break;
            }
        }

        $removed = 0;
        for ($i = 0; $i < $batches && microtime(true) < $deadline; $i++) {
            $batch = $raw->prune($limit);
            $removed += $batch;
            if ($batch < $limit) {
                break;
            }
        }

        $temporary = PipelineTemporaryFile::purgeOlderThan($seconds);
        $staged = $this->purgeStaleStagedOutbound($limit * $batches);
        $runtimePruned = $this->purgeExpiredAnalysisRuntime($diagnosticsSandbox ?? new AnalysisDiagnosticsSandbox, $limit * $batches);
        $this->info("Retired raw objects: {$removed}; temporary objects: {$temporary}; staged outbound: {$staged}.");
        $this->info("Published outbox messages removed: {$published}.");
        $this->info("Expired analysis runtime directories removed: {$runtimePruned}.");

        return self::SUCCESS;
    }

    private function purgeExpiredAnalysisRuntime(AnalysisDiagnosticsSandbox $sandbox, int $maxDeletes): int
    {
        try {
            return $sandbox->purgeExpired(maxDeletes: $maxDeletes);
        } catch (\Throwable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return 0;
        }
    }

    private function purgeStaleStagedOutbound(int $maxDeletes): int
    {
        $deleted = 0;
        $cutoff = time() - self::STAGED_OUTBOUND_TTL_SECONDS;
        try {
            $disk = Storage::disk('local');
            if (! $disk->directoryExists('outbound/staged')) {
                return 0;
            }
            foreach ($disk->files('outbound/staged') as $path) {
                if ($deleted >= $maxDeletes) {
                    break;
                }
                if ($disk->lastModified($path) < $cutoff && $disk->delete($path)) {
                    $deleted++;
                }
            }
        } catch (\Throwable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
        }

        return $deleted;
    }
}
