<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\Evaluation\EvalCiStatus;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use Illuminate\Support\Facades\DB;

/**
 * Запись `prc_ai_eval_runs`/`prc_ai_eval_results` — `estimate:eval:run`.
 */
final readonly class EvalRunStoreRepository
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function start(array $attributes): EvalRun
    {
        return EvalRun::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function finish(EvalRun $run, array $attributes): void
    {
        $run->update($attributes);
    }

    public function markDispatchFailedIfQueued(int $runId, string $reason): bool
    {
        return DB::transaction(function () use ($runId, $reason): bool {
            $run = EvalRun::query()
                ->whereKey($runId)
                ->where('ci_status', EvalCiStatus::Queued->value)
                ->whereNull('finished_at')
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                return false;
            }

            $metrics = $run->metrics?->all() ?? [];
            $metrics['queued'] = false;
            $metrics['dispatch_failed'] = true;
            $metrics['error'] = $reason;
            $metrics['gate'] = [
                'verdict' => 'reject',
                'passed' => false,
                'reasons' => ['Ошибка постановки EvalRunJob в очередь: '.$reason],
                'baseline_run_id' => null,
                'deltas' => [],
            ];

            $run->update([
                'ci_status' => EvalCiStatus::Fail->value,
                'finished_at' => now(),
                'metrics' => $metrics,
            ]);

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function storeResult(array $attributes): EvalResult
    {
        return EvalResult::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function storeOrUpdateResult(int $evalRunId, int $datasetExampleId, string $metric, string $value, array $details): EvalResult
    {
        return EvalResult::query()->updateOrCreate(
            [
                'eval_run_id' => $evalRunId,
                'dataset_example_id' => $datasetExampleId,
                'metric' => $metric,
            ],
            [
                'value' => $value,
                'details' => $details,
            ],
        );
    }
}
