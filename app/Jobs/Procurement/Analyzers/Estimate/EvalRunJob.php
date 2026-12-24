<?php

declare(strict_types=1);

namespace App\Jobs\Procurement\Analyzers\Estimate;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Evaluation\EvalCiStatus;
use App\Enums\Procurement\Ai\Evaluation\EvalSplit;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Фоновый прогон Golden Eval Gate по golden-датасету (`prc_ai_dataset_examples`).
 * Без очередных retry-свойств (соблюдает JobRetryContractGuardTest).
 */
final class EvalRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $task = AnalysisStep::Extraction->value,
        public readonly string $split = EvalSplit::All->value,
        public readonly ?string $datasetVersion = null,
        public readonly ?int $limit = null,
        public readonly ?int $promptId = null,
        public readonly ?int $dictionaryId = null,
        public readonly ?int $routingPolicyId = null,
        public readonly ?int $triggeredBy = null,
        public readonly bool $force = false,
        public readonly ?int $runId = null,
        public readonly ?int $maxExamplesPerSlice = null,
        public readonly ?int $sliceDeadlineSeconds = null,
    ) {}

    public function handle(GoldenEvalGateService $gate): void
    {
        $sliceLimit = $this->maxExamplesPerSlice ?? $this->configuredPositiveInt('ai.eval.job_slice_examples');
        $deadlineSeconds = $this->sliceDeadlineSeconds ?? $this->configuredPositiveInt('ai.eval.job_slice_deadline_seconds');

        $result = $gate->run(
            task: $this->task,
            split: $this->split,
            datasetVersion: $this->datasetVersion,
            limit: $this->limit,
            dryRun: false,
            allowDryRunStub: false,
            promptId: $this->promptId,
            dictionaryId: $this->dictionaryId,
            routingPolicyId: $this->routingPolicyId,
            force: $this->force,
            runId: $this->runId,
            maxExamplesPerSlice: $sliceLimit,
            sliceDeadlineSeconds: $deadlineSeconds,
        );

        if (! $result['completed']) {
            self::dispatch(
                task: $this->task,
                split: $this->split,
                datasetVersion: $this->datasetVersion,
                limit: $this->limit,
                promptId: $this->promptId,
                dictionaryId: $this->dictionaryId,
                routingPolicyId: $this->routingPolicyId,
                triggeredBy: $this->triggeredBy,
                force: false,
                runId: $result['run']->id,
                maxExamplesPerSlice: $this->maxExamplesPerSlice,
                sliceDeadlineSeconds: $this->sliceDeadlineSeconds,
            );
        }
    }

    public function failed(Throwable $exception): void
    {
        if ($this->runId === null) {
            return;
        }

        DB::transaction(function () use ($exception): void {
            $run = app(EvalRunReadRepository::class)->lockRun($this->runId);
            if ($run === null || $run->finished_at !== null || ! in_array($run->ci_status, [EvalCiStatus::Queued->value, EvalCiStatus::Running->value], true)) {
                return;
            }

            $metrics = $run->metrics?->all() ?? [];
            $metrics['interrupted'] = true;
            $metrics['error'] = $exception->getMessage();
            $metrics['exception_class'] = $exception::class;
            $metrics['gate'] = [
                'verdict' => 'reject',
                'passed' => false,
                'reasons' => ['Выполнение EvalRunJob прервано с ошибкой: '.$exception->getMessage()],
                'baseline_run_id' => null,
                'deltas' => [],
            ];

            app(EvalRunStoreRepository::class)->finish($run, [
                'ci_status' => EvalCiStatus::Fail->value,
                'finished_at' => now(),
                'metrics' => $metrics,
            ]);
        });
    }

    private function configuredPositiveInt(string $key): ?int
    {
        $raw = config($key);

        return is_int($raw) && $raw > 0 ? $raw : null;
    }
}
