<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisDiagnosticsRepository
{
    public function runExists(string $analysisRunId): bool
    {
        return DB::table('prc_analysis_runs')->where('id', $analysisRunId)->exists();
    }

    public function store(string $analysisRunId, string $namespace, string $payload, DateTimeInterface $now, DateTimeInterface $expiresAt): void
    {
        DB::table('prc_analysis_run_states')->updateOrInsert(
            [
                'analysis_run_id' => $analysisRunId,
                'namespace' => $namespace,
                'state_key' => '',
            ],
            [
                'locked' => false,
                'payload' => $payload,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function clear(string $analysisRunId, string $namespace): void
    {
        DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $analysisRunId)
            ->where('namespace', $namespace)
            ->delete();
    }

    public function payload(string $runId, string $namespace): mixed
    {
        return DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $runId)
            ->where('namespace', $namespace)
            ->where('state_key', '')
            ->value('payload');
    }
}
