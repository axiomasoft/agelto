<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalPredictionGateway;
use App\Services\Procurement\Screening\ScreeningEvalMetrics;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use Illuminate\Support\Collection;

final readonly class EvalExampleRunner
{
    public function __construct(
        private EvalRunReadRepository $evalRunReads,
        private EvalRunStoreRepository $evalRuns,
        private ScreeningEvalMetrics $screeningMetrics,
        private EvalPredictionGateway $predictor,
        private EvalResultAggregation $aggregation,
        private ExtractionScore $scoring,
        private EvalMetricValues $numbers,
    ) {}

    private function recordFailedExample(EvalRun $run, DatasetExample $example, string $task, string $error, string $rulesHash): void
    {
        $this->evalRuns->storeOrUpdateResult(
            evalRunId: $run->id,
            datasetExampleId: $example->id,
            metric: $task === 'screening' ? 'accuracy' : 'f1',
            value: '0.000000',
            details: [
                'evaluation_outcome' => 'failed',
                'error' => $error,
                'row_coverage' => 0.0,
                'per_field' => [],
                'cost_micros' => 0,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'latency_ms' => 0,
                'rules_hash' => $rulesHash,
            ],
        );
    }

    /**
     * @param  Collection<int, DatasetExample>  $examples
     * @param  array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}>  $resolvedInputs
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}  $splitMeta
     * @return array{completed: bool, metrics: array<string, mixed>}
     */
    public function evaluateSlice(
        EvalRun $run,
        Collection $examples,
        array $resolvedInputs,
        ResolvedExecutionTarget $target,
        ComposedPrompt $composed,
        string $task,
        string $split,
        array $splitMeta,
        string $fingerprint,
        ?int $maxExamplesPerSlice,
        ?int $sliceDeadlineSeconds,
    ): array {
        /** @var Collection<int, EvalResult> $existingResultsByExample */
        $existingResultsByExample = $this->evalRunReads->resultsByExample($run);

        $evaluatedCount = 0;
        $unsupportedCount = 0;
        $failedCount = 0;
        $totalCostMicros = 0;
        $totalPromptTokens = 0;
        $totalCompletionTokens = 0;
        $totalLatencyMs = 0;
        $processedInSlice = 0;
        $sliceDeadlineNs = $sliceDeadlineSeconds !== null && $sliceDeadlineSeconds > 0
            ? hrtime(true) + ($sliceDeadlineSeconds * 1_000_000_000)
            : null;

        foreach ($examples as $example) {
            /** @var DatasetExample $example */
            /** @var EvalResult|null $priorResult */
            $priorResult = $existingResultsByExample->get($example->id);
            if ($priorResult !== null) {
                $priorOutcome = $this->aggregation->resolveEvaluationOutcome($priorResult);
                $priorDetails = $priorResult->details?->all() ?? [];
                match ($priorOutcome) {
                    'supported' => $evaluatedCount++,
                    'unsupported' => $unsupportedCount++,
                    'failed' => $failedCount++,
                };
                $totalCostMicros += $this->numbers->intFromMixed($priorDetails['cost_micros'] ?? 0);
                $totalPromptTokens += $this->numbers->intFromMixed($priorDetails['prompt_tokens'] ?? 0);
                $totalCompletionTokens += $this->numbers->intFromMixed($priorDetails['completion_tokens'] ?? 0);
                $totalLatencyMs += $this->numbers->intFromMixed($priorDetails['latency_ms'] ?? 0);

                continue;
            }

            if (($maxExamplesPerSlice !== null && $maxExamplesPerSlice > 0 && $processedInSlice >= $maxExamplesPerSlice)
                || ($sliceDeadlineNs !== null && hrtime(true) >= $sliceDeadlineNs)) {
                $progressMetrics = array_merge($run->metrics?->all() ?? [], [
                    'is_dry_run' => false,
                    'is_canonical' => true,
                    'split' => $split,
                    'split_snapshot' => $splitMeta,
                    'rules_hash' => $composed->rulesHash,
                    'run_fingerprint' => $fingerprint,
                    'examples_total' => $examples->count(),
                    'examples_evaluated' => $evaluatedCount,
                    'examples_unsupported' => $unsupportedCount,
                    'examples_failed' => $failedCount,
                ]);
                $this->evalRuns->finish($run, [
                    'metrics' => $progressMetrics,
                    'ci_status' => 'running',
                    'finished_at' => null,
                ]);

                return ['completed' => false, 'metrics' => $progressMetrics];
            }

            $processedInSlice++;
            $resolvedInput = $resolvedInputs[$example->id];

            if (isset($resolvedInput['skip'])) {
                $failedCount++;
                $this->recordFailedExample($run, $example, $task, $resolvedInput['skip'], $composed->rulesHash);

                continue;
            }

            try {
                if ($task === 'extraction') {
                    $prediction = $this->predictor->predictExtraction(
                        evalRun: $run,
                        example: $example,
                        target: $target,
                        prompt: $composed,
                        inputText: $resolvedInput['text'],
                    );

                    /** @var list<array<string, mixed>> $goldEstimates */
                    $goldEstimates = array_values(array_filter(
                        is_array($example->gold?->get('estimates')) ? $example->gold->get('estimates') : [],
                        is_array(...),
                    ));
                    $scored = $this->scoring->scoreExtractionExample($goldEstimates, $prediction['estimates']);

                    $totalCostMicros += $prediction['cost_micros'];
                    $totalPromptTokens += $prediction['prompt_tokens'];
                    $totalCompletionTokens += $prediction['completion_tokens'];
                    $totalLatencyMs += $prediction['latency_ms'];

                    $evaluationOutcome = $scored['f1'] === null ? 'unsupported' : 'supported';
                    $f1Value = $scored['f1'] ?? '0.0000';
                    if ($evaluationOutcome === 'unsupported') {
                        $unsupportedCount++;
                    } else {
                        $evaluatedCount++;
                    }

                    $this->evalRuns->storeOrUpdateResult(
                        evalRunId: $run->id,
                        datasetExampleId: $example->id,
                        metric: 'f1',
                        value: $this->numbers->formatDbDecimal($f1Value),
                        details: [
                            'evaluation_outcome' => $evaluationOutcome,
                            'precision' => $scored['precision'],
                            'recall' => $scored['recall'],
                            'f1' => $scored['f1'],
                            'row_coverage' => $scored['row_coverage'],
                            'per_field' => $scored['per_field'],
                            'passport' => $scored['passport'],
                            'resources' => $scored['resources'],
                            'totals' => $scored['totals'],
                            'passport_f1' => $scored['passport_f1'],
                            'regulatory_base_f1' => $scored['regulatory_base_f1'],
                            'resources_f1' => $scored['resources_f1'],
                            'exact_kopek_total_matched' => $scored['exact_kopek_total_matched'],
                            'exact_kopek_total_support' => $scored['exact_kopek_total_support'],
                            'exact_kopek_total_accuracy' => $scored['exact_kopek_total_accuracy'],
                            'tax_regime_matched' => $scored['tax_regime_matched'],
                            'tax_regime_support' => $scored['tax_regime_support'],
                            'tax_regime_match' => $scored['tax_regime_match'],
                            'cost_micros' => $prediction['cost_micros'],
                            'prompt_tokens' => $prediction['prompt_tokens'],
                            'completion_tokens' => $prediction['completion_tokens'],
                            'latency_ms' => $prediction['latency_ms'],
                            'rules_hash' => $composed->rulesHash,
                        ],
                    );
                } else {
                    $prediction = $this->predictor->predictScreening(
                        evalRun: $run,
                        example: $example,
                        target: $target,
                        prompt: $composed,
                        inputText: $resolvedInput['text'],
                    );

                    $goldArray = $example->gold?->all() ?? [];
                    $comparison = $this->screeningMetrics->compare($goldArray, $prediction['result']);

                    $totalCostMicros += $prediction['cost_micros'];
                    $totalPromptTokens += $prediction['prompt_tokens'];
                    $totalCompletionTokens += $prediction['completion_tokens'];
                    $totalLatencyMs += $prediction['latency_ms'];
                    $evaluatedCount++;

                    $accuracyVal = $comparison['match'] ? '1.0000' : '0.0000';

                    $this->evalRuns->storeOrUpdateResult(
                        evalRunId: $run->id,
                        datasetExampleId: $example->id,
                        metric: 'accuracy',
                        value: $this->numbers->formatDbDecimal($accuracyVal),
                        details: [
                            ...$comparison,
                            'evaluation_outcome' => 'supported',
                            'cost_micros' => $prediction['cost_micros'],
                            'prompt_tokens' => $prediction['prompt_tokens'],
                            'completion_tokens' => $prediction['completion_tokens'],
                            'latency_ms' => $prediction['latency_ms'],
                            'rules_hash' => $composed->rulesHash,
                        ],
                    );
                }
            } catch (\Throwable $failure) {
                $failedCount++;
                $this->recordFailedExample($run, $example, $task, $failure->getMessage(), $composed->rulesHash);
            }
        }

        $totalExamples = $examples->count();
        $avgLatencyMs = $totalExamples > 0
            ? (float) bcround(bcdiv((string) $totalLatencyMs, (string) $totalExamples, 4), 2, \RoundingMode::HalfAwayFromZero)
            : 0.0;

        return ['completed' => true, 'metrics' => [
            'examples_total' => $totalExamples,
            'examples_evaluated' => $evaluatedCount,
            'examples_unsupported' => $unsupportedCount,
            'examples_failed' => $failedCount,
            'cost_micros' => $totalCostMicros,
            'prompt_tokens' => $totalPromptTokens,
            'completion_tokens' => $totalCompletionTokens,
            'avg_latency_ms' => $avgLatencyMs,
        ]];
    }
}
