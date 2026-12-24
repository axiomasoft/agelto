<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Evaluation\EvalCiStatus;
use App\Enums\Procurement\Ai\Evaluation\EvalSplit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalRun;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalDataset;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalExampleRunner;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalMetricValues;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalResultAggregation;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalRunAllocation;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalVerdict;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\EvalWorkload;
use App\Services\Procurement\Analyzers\Estimate\Eval\Gate\ExtractionScore;
use App\Services\Procurement\Screening\ScreeningEvalMetrics;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Enums\DocumentTypeScope;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Единый Golden Eval Gate:
 * - прогоняет кандидатов (промпт / словарь / политику маршрутизации) через SmartTargetResolver;
 * - считает метрики строго в PHP 8.6 BCMath (precision/recall/F1, row_coverage,
 *   exact_kopek_total_accuracy, tax_regime_match, resources_f1, passport_f1, regulatory_base_f1,
 *   стоимость и латентность);
 * - закрывается fail-closed при пустом датасете, dry-run/симуляции, утечке holdout или любой
 *   регрессии на holdout-подвыборке.
 */
final readonly class GoldenEvalGateService
{
    private ExtractionScore $scoring;

    private EvalExampleRunner $examples;

    private EvalWorkload $workload;

    private EvalDataset $dataset;

    private EvalVerdict $gate;

    private EvalRunAllocation $runs;

    public function __construct(
        private DatasetExampleReadRepository $datasetExamples,
        private EvalRunReadRepository $evalRunReads,
        private EvalRunStoreRepository $evalRuns,
        private EvalSplitPlanner $splitPlanner,
        SmartTargetResolver $targetResolver,
        PromptComposer $promptComposer,
        private DatasetInputBuilder $inputBuilder,
        EvalMetrics $evalMetrics,
        ScreeningEvalMetrics $screeningMetrics,
        EvalPredictionGateway $predictor,
    ) {
        $numbers = new EvalMetricValues;
        $aggregation = new EvalResultAggregation($numbers);
        $this->scoring = new ExtractionScore($evalMetrics, $numbers);
        $this->examples = new EvalExampleRunner(
            $evalRunReads,
            $evalRuns,
            $screeningMetrics,
            $predictor,
            $aggregation,
            $this->scoring,
            $numbers,
        );
        $this->workload = new EvalWorkload($evalRunReads, $targetResolver, $promptComposer);
        $this->dataset = new EvalDataset($datasetExamples);
        $this->gate = new EvalVerdict($evalRunReads, $this->dataset, $aggregation, $numbers);
        $this->runs = new EvalRunAllocation($evalRunReads, $evalRuns, $this->gate);
    }

    /**
     * @return array{
     *     run: EvalRun,
     *     gate: array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>},
     *     deduplicated: bool,
     *     completed: bool,
     * }
     */
    public function run(
        string $task = AnalysisStep::Extraction->value,
        string $split = EvalSplit::All->value,
        ?string $datasetVersion = null,
        ?int $limit = null,
        bool $dryRun = false,
        bool $allowDryRunStub = false,
        ?int $promptId = null,
        ?int $dictionaryId = null,
        ?int $routingPolicyId = null,
        bool $force = false,
        ?int $runId = null,
        ?int $maxExamplesPerSlice = null,
        ?int $sliceDeadlineSeconds = null,
    ): array {
        if (! in_array($task, [AnalysisStep::Extraction->value, AnalysisStep::Screening->value], true)) {
            throw new UnexpectedValueException("Неизвестный --task={$task} (ожидается extraction|screening).");
        }

        if (! in_array($split, [EvalSplit::Tune->value, EvalSplit::Holdout->value, EvalSplit::All->value], true)) {
            throw new UnexpectedValueException("Неизвестный --split={$split} (ожидается tune|holdout|all).");
        }

        $resolvedDatasetVersion = $this->dataset->resolveDatasetVersion($datasetVersion);
        if ($split !== EvalSplit::All->value) {
            $this->splitPlanner->loadHoldoutCodes();
        }
        $splitMeta = $this->dataset->loadSplitMetadata();
        $holdoutCodes = $splitMeta['holdout'];
        $examples = $this->datasetExamples->forTask($task, $split, $holdoutCodes, $limit);
        $documentType = $task === AnalysisStep::Screening->value ? DocumentTypeScope::Any->value : AiDocumentType::Estimate->value;

        if ($dryRun || $examples->isEmpty()) {
            return $this->runs->finishWithoutPredictions(
                $task, $documentType, $resolvedDatasetVersion, $split, $splitMeta, $dryRun, $runId,
            );
        }

        try {
            if ($task === AnalysisStep::Extraction->value) {
                $baseline = $this->evalRunReads->latestPassedBaseline($task, $documentType, $resolvedDatasetVersion, $runId ?? 0);
                if ($baseline !== null && $baseline->metrics?->get('metrics_version') !== EvalMetrics::VERSION) {
                    throw new UnexpectedValueException('Разные версии метрик. Для нового эталона задайте отдельный --dataset-version.');
                }
            }

            $composed = $this->workload->composePinnedPrompt($task, $promptId, $dictionaryId);

            /** @var array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}> $resolvedInputs */
            $resolvedInputs = [];
            foreach ($examples as $example) {
                /** @var DatasetExample $example */
                $resolvedInputs[$example->id] = $this->inputBuilder->resolveInput($example->documentVersion);
            }

            $workloadRouting = $this->workload->deriveWorkloadRoutingInputs($composed, $examples, $resolvedInputs);
            $target = $this->workload->resolveExecutionTarget($task, $routingPolicyId, $workloadRouting);
        } catch (\Throwable $failure) {
            if ($runId !== null) {
                DB::transaction(function () use ($runId, $failure): void {
                    $preRun = $this->evalRunReads->lockRun($runId);
                    if ($preRun !== null && ! $this->runs->isFinalizedRun($preRun)) {
                        $existingMetrics = $preRun->metrics?->all() ?? [];
                        $existingMetrics['error'] = $failure->getMessage();
                        $this->evalRuns->finish($preRun, [
                            'ci_status' => EvalCiStatus::Fail->value,
                            'finished_at' => now(),
                            'metrics' => $existingMetrics,
                        ]);
                    }
                });
            }

            throw $failure;
        }

        $providerCode = $target->account->provider->code;
        $modelKey = $target->model->model_key;
        $crossSplitVersionIds = $this->dataset->detectExampleVersionLeakage($examples, $holdoutCodes);

        $fingerprint = $this->workload->computeRunFingerprint(
            task: $task,
            documentType: $documentType,
            datasetVersion: $resolvedDatasetVersion,
            split: $split,
            target: $target,
            promptVersionSet: $composed->promptVersionSet,
            rulesHash: $composed->rulesHash,
            attachedUserInstruction: $composed->attachedUserInstruction,
            examples: $examples,
            resolvedInputs: $resolvedInputs,
            splitMeta: $splitMeta,
            crossSplitVersionIds: $crossSplitVersionIds,
            workloadRouting: $workloadRouting,
            promptId: $promptId,
            dictionaryId: $dictionaryId,
            routingPolicyId: $routingPolicyId,
        );

        $this->evalRunReads->lockFingerprint($fingerprint);

        try {
            $allocation = $this->runs->resolveOrAllocateRun(
                fingerprint: $fingerprint,
                task: $task,
                documentType: $documentType,
                datasetVersion: $resolvedDatasetVersion,
                providerCode: $providerCode,
                modelKey: $modelKey,
                composed: $composed,
                force: $force,
                runId: $runId,
            );

            if ($allocation['finalized'] !== null) {
                return [
                    'run' => $allocation['finalized'],
                    'gate' => $this->gate->evaluateFinalizedHit($allocation['finalized']),
                    'deduplicated' => true,
                    'completed' => true,
                ];
            }

            /** @var EvalRun $run */
            $run = $allocation['run'];
            /** @var EvalRun|null $trackedToLink */
            $trackedToLink = $allocation['tracked_to_link'];

            $slice = $this->examples->evaluateSlice(
                $run, $examples, $resolvedInputs, $target, $composed, $task, $split,
                $splitMeta, $fingerprint, $maxExamplesPerSlice, $sliceDeadlineSeconds,
            );
            if (! $slice['completed']) {
                $progressMetrics = $slice['metrics'];

                return [
                    'run' => $this->evalRunReads->refresh($run),
                    'gate' => [
                        'verdict' => 'reject',
                        'passed' => false,
                        'reasons' => ["Прогон #{$run->id} выполняется частями (in_progress)."],
                        'baseline_run_id' => null,
                        'deltas' => [],
                        'metrics' => $progressMetrics,
                    ],
                    'deduplicated' => false,
                    'completed' => false,
                ];
            }

            $runMetrics = [
                'is_dry_run' => false,
                'is_canonical' => true,
                ...($task === AnalysisStep::Extraction->value ? ['metrics_version' => EvalMetrics::VERSION] : []),
                'split' => $split,
                'split_snapshot' => $splitMeta,
                'rules_hash' => $composed->rulesHash,
                'run_fingerprint' => $fingerprint,
                'prompt_id' => $promptId,
                'dictionary_id' => $dictionaryId,
                'routing_policy_id' => $routingPolicyId,
                'workload_routing_inputs' => $workloadRouting,
                ...$slice['metrics'],
            ];

            /** @var array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>} $gate */
            $gate = DB::transaction(function () use ($run, $task, $documentType, $resolvedDatasetVersion, $runMetrics, $splitMeta): array {
                $baseline = $this->evalRunReads->latestPassedBaseline($task, $documentType, $resolvedDatasetVersion, $run->id);

                $run->setAttribute('metrics', collect($runMetrics));
                $evaluated = $this->evaluateRun($run, $baseline, $splitMeta);
                $finalMetrics = array_merge($runMetrics, $evaluated['metrics'], [
                    'gate' => [
                        'verdict' => $evaluated['verdict'],
                        'passed' => $evaluated['passed'],
                        'reasons' => $evaluated['reasons'],
                        'baseline_run_id' => $evaluated['baseline_run_id'],
                        'deltas' => $evaluated['deltas'],
                    ],
                ]);

                $this->evalRuns->finish($run, [
                    'metrics' => $finalMetrics,
                    'ci_status' => $evaluated['passed'] ? EvalCiStatus::Pass->value : EvalCiStatus::Fail->value,
                    'finished_at' => now(),
                ]);

                return $evaluated;
            });

            $canonicalRun = $this->evalRunReads->refresh($run);

            if ($trackedToLink !== null && $trackedToLink->id !== $canonicalRun->id) {
                $linked = $this->runs->linkTrackedRunToCanonical($trackedToLink, $canonicalRun, $gate, $fingerprint);

                return [
                    'run' => $linked,
                    'gate' => $gate,
                    'deduplicated' => true,
                    'completed' => true,
                ];
            }

            return [
                'run' => $canonicalRun,
                'gate' => $gate,
                'deduplicated' => false,
                'completed' => true,
            ];
        } finally {
            try {
                $this->evalRunReads->unlockFingerprint($fingerprint);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Оценка уже сохранённого EvalRun (и опционально сравнение с baseline) — всегда fail-closed.
     *
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}|null  $splitMetaOverride
     * @return array{
     *     verdict: 'accept'|'reject',
     *     passed: bool,
     *     reasons: list<string>,
     *     baseline_run_id: ?int,
     *     deltas: array<string, mixed>,
     *     metrics: array<string, mixed>,
     * }
     */
    public function evaluateRun(EvalRun $candidate, ?EvalRun $baseline = null, ?array $splitMetaOverride = null): array
    {
        return $this->gate->evaluateRun($candidate, $baseline, $splitMetaOverride);
    }

    /**
     * Подсчёт метрик одного примера extraction строго в BCMath (включая exact-kopek, tax_regime,
     * passport/regulatory_base и resources).
     *
     * @param  list<array<string, mixed>>  $goldEstimates
     * @param  list<array<string, mixed>>  $predictedEstimates
     * @return array{
     *     precision: ?string,
     *     recall: ?string,
     *     f1: ?string,
     *     row_coverage: string,
     *     per_field: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     passport: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     resources: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     totals: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     passport_f1: ?string,
     *     regulatory_base_f1: ?string,
     *     resources_f1: ?string,
     *     exact_kopek_total_matched: int,
     *     exact_kopek_total_support: int,
     *     exact_kopek_total_accuracy: ?string,
     *     tax_regime_matched: int,
     *     tax_regime_support: int,
     *     tax_regime_match: ?string,
     * }
     */
    public function scoreExtractionExample(array $goldEstimates, array $predictedEstimates): array
    {
        return $this->scoring->scoreExtractionExample($goldEstimates, $predictedEstimates);
    }

    /**
     * Форматирует дифф точности строк, сходимости итогов, налогового режима, стоимости и латентности для UI/CLI.
     *
     * @param  array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>}  $evaluation
     */
    public function formatGateSummary(array $evaluation): string
    {
        $overall = is_array($evaluation['metrics']['overall'] ?? null) ? $evaluation['metrics']['overall'] : [];
        $holdout = is_array($evaluation['metrics']['holdout'] ?? null) ? $evaluation['metrics']['holdout'] : [];
        $deltas = $evaluation['deltas'];

        $f1 = is_scalar($overall['f1'] ?? null) ? (string) $overall['f1'] : 'n/a';
        $cov = is_scalar($overall['row_coverage'] ?? null) ? (string) $overall['row_coverage'] : 'n/a';
        $kopek = is_scalar($overall['exact_kopek_total_accuracy'] ?? null) ? (string) $overall['exact_kopek_total_accuracy'] : 'n/a';
        $tax = is_scalar($overall['tax_regime_match'] ?? null) ? (string) $overall['tax_regime_match'] : 'n/a';
        $holdoutF1 = is_scalar($holdout['f1'] ?? null) ? (string) $holdout['f1'] : 'n/a';
        $rawCost = $evaluation['metrics']['cost_micros'] ?? 0;
        $costMicros = is_int($rawCost) || is_numeric($rawCost) ? (int) $rawCost : 0;
        $rawLatency = $evaluation['metrics']['avg_latency_ms'] ?? 0;
        $latencyMs = is_scalar($rawLatency) ? (string) $rawLatency : '0';

        $parts = [
            "Вердикт: {$evaluation['verdict']}",
            "F1={$f1}",
            "row_cov={$cov}",
            "exact_kopek={$kopek}",
            "tax_regime={$tax}",
            "holdout_F1={$holdoutF1}",
            "cost={$costMicros}µUSD",
            "latency={$latencyMs}ms",
        ];

        if (is_string($deltas['holdout_f1_delta'] ?? null)) {
            $parts[] = "Δholdout_F1={$deltas['holdout_f1_delta']}";
        }
        if (is_int($deltas['cost_micros_delta'] ?? null) || is_float($deltas['cost_micros_delta'] ?? null)) {
            $parts[] = 'Δcost='.((string) $deltas['cost_micros_delta']).'µUSD';
        }
        if (is_scalar($deltas['avg_latency_ms_delta'] ?? null)) {
            $parts[] = 'Δlatency='.((string) $deltas['avg_latency_ms_delta']).'ms';
        }
        if ($evaluation['reasons'] !== []) {
            $parts[] = 'Причины: '.implode('; ', $evaluation['reasons']);
        }

        return implode(' | ', $parts);
    }
}
