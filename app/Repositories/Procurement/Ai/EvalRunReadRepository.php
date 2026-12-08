<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Models\Procurement\Ai\EvalRun;

/**
 * Чтение `prc_ai_eval_runs` — `estimate:eval:compare`.
 */
final readonly class EvalRunReadRepository
{
    public function find(int $id): ?EvalRun
    {
        return EvalRun::query()->find($id);
    }

    public function findCompletedByFingerprint(string $fingerprint): ?EvalRun
    {
        return EvalRun::query()
            ->where('provider', '!=', 'dry-run')
            ->whereNotIn('ci_status', ['dry_run', 'insufficient_data', 'queued', 'running'])
            ->whereNotNull('finished_at')
            ->whereNotNull('metrics')
            ->whereRaw("metrics->>'run_fingerprint' = ?", [$fingerprint])
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->whereHas('results')
            ->orderByDesc('id')
            ->first();
    }

    public function findInFlightByFingerprint(string $fingerprint, ?int $excludeRunId = null): ?EvalRun
    {
        $query = EvalRun::query()
            ->where('provider', '!=', 'dry-run')
            ->whereNull('finished_at')
            ->whereNotIn('ci_status', ['dry_run', 'insufficient_data', 'queued'])
            ->whereNotNull('metrics')
            ->whereRaw("metrics->>'run_fingerprint' = ?", [$fingerprint])
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->orderByDesc('id');

        if ($excludeRunId !== null) {
            $query->where('id', '!=', $excludeRunId);
        }

        return $query->first();
    }

    public function latestPassedBaseline(string $task, string $documentType, string $datasetVersion, int $excludeRunId): ?EvalRun
    {
        return EvalRun::query()
            ->where('id', '!=', $excludeRunId)
            ->where('task', $task)
            ->where('document_type', $documentType)
            ->where('dataset_version', $datasetVersion)
            ->where('provider', '!=', 'dry-run')
            ->where('model', '!=', 'dry-run')
            ->where('ci_status', 'pass')
            ->whereNotNull('finished_at')
            ->whereNotNull('metrics')
            ->whereRaw("COALESCE((metrics->>'is_dry_run')::boolean, false) = false")
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->whereHas('results')
            ->orderByDesc('id')
            ->first();
    }
}
