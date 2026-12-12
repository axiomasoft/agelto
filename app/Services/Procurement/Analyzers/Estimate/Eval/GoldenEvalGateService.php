<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\DecimalNormalizer;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Screening\ScreeningEvalMetrics;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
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
    private const int METRIC_SCALE = 4;

    private const int RESULT_DB_SCALE = 6;

    public function __construct(
        private DatasetExampleReadRepository $datasetExamples,
        private EvalRunReadRepository $evalRunReads,
        private EvalRunStoreRepository $evalRuns,
        private EvalSplitPlanner $splitPlanner,
        private SmartTargetResolver $targetResolver,
        private PromptComposer $promptComposer,
        private DatasetInputBuilder $inputBuilder,
        private EvalMetrics $evalMetrics,
        private ScreeningEvalMetrics $screeningMetrics,
        private EvalPredictionGateway $predictor,
    ) {}

    /**
     * @return array{
     *     run: EvalRun,
     *     gate: array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>},
     *     deduplicated: bool,
     *     completed: bool,
     * }
     */
    public function run(
        string $task = 'extraction',
        string $split = 'all',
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
        if (! in_array($task, ['extraction', 'screening'], true)) {
            throw new UnexpectedValueException("Неизвестный --task={$task} (ожидается extraction|screening).");
        }

        if (! in_array($split, ['tune', 'holdout', 'all'], true)) {
            throw new UnexpectedValueException("Неизвестный --split={$split} (ожидается tune|holdout|all).");
        }

        $resolvedDatasetVersion = $this->resolveDatasetVersion($datasetVersion);
        if ($split !== 'all') {
            $this->splitPlanner->loadHoldoutCodes();
        }
        $splitMeta = $this->loadSplitMetadata();
        $holdoutCodes = $splitMeta['holdout'];
        $examples = $this->datasetExamples->forTask($task, $split, $holdoutCodes, $limit);
        $documentType = $task === 'screening' ? DocumentTypeScope::Any->value : AiDocumentType::Estimate->value;

        if ($dryRun || $examples->isEmpty()) {
            $nonPassingStatus = $dryRun ? 'dry_run' : 'insufficient_data';
            $providerLabel = $dryRun ? 'dry-run' : 'none';
            $modelLabel = $dryRun ? 'dry-run' : 'none';
            $baseMetrics = [
                'is_dry_run' => $dryRun,
                'insufficient_data' => ! $dryRun,
                'split' => $split,
                'split_snapshot' => $splitMeta,
                'examples_total' => 0,
                'examples_evaluated' => 0,
                'examples_unsupported' => 0,
                'examples_failed' => 0,
            ];

            $runOutcome = DB::transaction(function () use ($runId, $documentType, $task, $resolvedDatasetVersion, $providerLabel, $modelLabel, $baseMetrics, $nonPassingStatus): array {
                if ($runId !== null) {
                    $existing = $this->evalRunReads->lockRun($runId)
                        ?? throw new RuntimeException("EvalRun #{$runId} не найден.");

                    if ($this->isFinalizedRun($existing)) {
                        return ['run' => $existing, 'already_finalized' => true];
                    }

                    $this->evalRuns->finish($existing, [
                        'document_type' => $documentType,
                        'task' => $task,
                        'dataset_version' => $resolvedDatasetVersion,
                        'provider' => $providerLabel,
                        'model' => $modelLabel,
                        'prompt_version_set' => null,
                        'metrics' => $baseMetrics,
                        'ci_status' => $nonPassingStatus,
                        'finished_at' => now(),
                    ]);

                    return ['run' => $this->evalRunReads->refresh($existing), 'already_finalized' => false];
                }

                $created = $this->evalRuns->start([
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $resolvedDatasetVersion,
                    'provider' => $providerLabel,
                    'model' => $modelLabel,
                    'prompt_version_set' => null,
                    'metrics' => $baseMetrics,
                    'ci_status' => $nonPassingStatus,
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);

                return ['run' => $created, 'already_finalized' => false];
            });

            /** @var EvalRun $run */
            $run = $runOutcome['run'];
            if ($runOutcome['already_finalized']) {
                return [
                    'run' => $run,
                    'gate' => $this->evaluateFinalizedHit($run),
                    'deduplicated' => true,
                    'completed' => true,
                ];
            }

            $gate = $this->evaluateRun($run, null, $splitMeta);
            $this->evalRuns->finish($run, [
                'metrics' => array_merge($baseMetrics, $gate['metrics'], [
                    'gate' => [
                        'verdict' => $gate['verdict'],
                        'passed' => false,
                        'reasons' => $gate['reasons'],
                        'baseline_run_id' => $gate['baseline_run_id'],
                        'deltas' => $gate['deltas'],
                    ],
                ]),
                'ci_status' => $nonPassingStatus,
            ]);

            return [
                'run' => $this->evalRunReads->refresh($run),
                'gate' => $gate,
                'deduplicated' => false,
                'completed' => true,
            ];
        }

        try {
            if ($task === 'extraction') {
                $baseline = $this->evalRunReads->latestPassedBaseline($task, $documentType, $resolvedDatasetVersion, $runId ?? 0);
                if ($baseline !== null && $baseline->metrics?->get('metrics_version') !== EvalMetrics::VERSION) {
                    throw new UnexpectedValueException('Разные версии метрик. Для нового эталона задайте отдельный --dataset-version.');
                }
            }

            $composed = $this->composePinnedPrompt($task, $promptId, $dictionaryId);

            /** @var array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}> $resolvedInputs */
            $resolvedInputs = [];
            foreach ($examples as $example) {
                /** @var DatasetExample $example */
                $resolvedInputs[$example->id] = $this->inputBuilder->resolveInput($example->documentVersion);
            }

            $workloadRouting = $this->deriveWorkloadRoutingInputs($composed, $examples, $resolvedInputs);
            $target = $this->resolveExecutionTarget($task, $routingPolicyId, $workloadRouting);
        } catch (\Throwable $failure) {
            if ($runId !== null) {
                DB::transaction(function () use ($runId, $failure): void {
                    $preRun = $this->evalRunReads->lockRun($runId);
                    if ($preRun !== null && ! $this->isFinalizedRun($preRun)) {
                        $existingMetrics = $preRun->metrics?->all() ?? [];
                        $existingMetrics['error'] = $failure->getMessage();
                        $this->evalRuns->finish($preRun, [
                            'ci_status' => 'fail',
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
        $crossSplitVersionIds = $this->detectExampleVersionLeakage($examples, $holdoutCodes);

        $fingerprint = $this->computeRunFingerprint(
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
            $allocation = $this->resolveOrAllocateRun(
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
                    'gate' => $this->evaluateFinalizedHit($allocation['finalized']),
                    'deduplicated' => true,
                    'completed' => true,
                ];
            }

            /** @var EvalRun $run */
            $run = $allocation['run'];
            /** @var EvalRun|null $trackedToLink */
            $trackedToLink = $allocation['tracked_to_link'];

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
                    $priorOutcome = $this->resolveEvaluationOutcome($priorResult);
                    $priorDetails = $priorResult->details?->all() ?? [];
                    if ($priorOutcome === 'supported') {
                        $evaluatedCount++;
                        $totalCostMicros += $this->intFromMixed($priorDetails['cost_micros'] ?? 0);
                        $totalPromptTokens += $this->intFromMixed($priorDetails['prompt_tokens'] ?? 0);
                        $totalCompletionTokens += $this->intFromMixed($priorDetails['completion_tokens'] ?? 0);
                        $totalLatencyMs += $this->intFromMixed($priorDetails['latency_ms'] ?? 0);

                        continue;
                    }
                    if ($priorOutcome === 'unsupported') {
                        $unsupportedCount++;
                        $totalCostMicros += $this->intFromMixed($priorDetails['cost_micros'] ?? 0);
                        $totalPromptTokens += $this->intFromMixed($priorDetails['prompt_tokens'] ?? 0);
                        $totalCompletionTokens += $this->intFromMixed($priorDetails['completion_tokens'] ?? 0);
                        $totalLatencyMs += $this->intFromMixed($priorDetails['latency_ms'] ?? 0);

                        continue;
                    }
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
                        $scored = $this->scoreExtractionExample($goldEstimates, $prediction['estimates']);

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
                            value: $this->formatDbDecimal($f1Value),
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
                            value: $this->formatDbDecimal($accuracyVal),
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

            $runMetrics = [
                'is_dry_run' => false,
                'is_canonical' => true,
                ...($task === 'extraction' ? ['metrics_version' => EvalMetrics::VERSION] : []),
                'split' => $split,
                'split_snapshot' => $splitMeta,
                'rules_hash' => $composed->rulesHash,
                'run_fingerprint' => $fingerprint,
                'prompt_id' => $promptId,
                'dictionary_id' => $dictionaryId,
                'routing_policy_id' => $routingPolicyId,
                'workload_routing_inputs' => $workloadRouting,
                'examples_total' => $totalExamples,
                'examples_evaluated' => $evaluatedCount,
                'examples_unsupported' => $unsupportedCount,
                'examples_failed' => $failedCount,
                'cost_micros' => $totalCostMicros,
                'prompt_tokens' => $totalPromptTokens,
                'completion_tokens' => $totalCompletionTokens,
                'avg_latency_ms' => $avgLatencyMs,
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
                    'ci_status' => $evaluated['passed'] ? 'pass' : 'fail',
                    'finished_at' => now(),
                ]);

                return $evaluated;
            });

            $canonicalRun = $this->evalRunReads->refresh($run);

            if ($trackedToLink !== null && $trackedToLink->id !== $canonicalRun->id) {
                $linked = $this->linkTrackedRunToCanonical($trackedToLink, $canonicalRun, $gate, $fingerprint);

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
        $reasons = [];
        $candidateMetrics = $candidate->metrics?->all() ?? [];
        $resultsRun = $this->resolveCanonicalRun($candidate);

        if ($candidate->provider === 'dry-run'
            || $candidate->model === 'dry-run'
            || $candidate->ci_status === 'dry_run'
            || ($candidateMetrics['is_dry_run'] ?? false) === true) {
            $reasons[] = 'Прогон является симуляцией (dry-run) — допуск запрещён.';
        }

        if ($candidate->ci_status === 'insufficient_data' || ($candidateMetrics['insufficient_data'] ?? false) === true) {
            $reasons[] = 'Недостаточно данных для оценки (insufficient_data) — допуск запрещён.';
        }

        if ($candidateMetrics === []) {
            $reasons[] = 'Метрики прогона отсутствуют — допуск запрещён.';
        }

        if ($candidate->prompt_version_set === null || $candidate->prompt_version_set->isEmpty()) {
            $reasons[] = 'Отсутствует закреплённый prompt_version_set.';
        }

        if (! is_string($candidateMetrics['rules_hash'] ?? null) || $candidateMetrics['rules_hash'] === '') {
            $reasons[] = 'Отсутствует закреплённый rules_hash.';
        }

        $results = $this->evalRunReads->orderedResults($resultsRun);

        if ($results->isEmpty()) {
            $reasons[] = 'Датасет эталонов пуст — нет ни одного результата оценки.';
        }

        $splitMeta = $splitMetaOverride ?? $this->loadSplitMetadata();
        if (! $splitMeta['exists']) {
            $reasons[] = 'Файл разбиения holdout/tune не найден — невозможно подтвердить отсутствие регрессии на holdout.';
        } else {
            if ($splitMeta['overlap'] !== []) {
                $reasons[] = 'Обнаружена утечка holdout: коды ['.implode(', ', $splitMeta['overlap']).'] присутствуют одновременно в holdout и tune.';
            }
            if ($splitMeta['holdout'] === []) {
                $reasons[] = 'Подвыборка holdout пуста — невозможно подтвердить отсутствие регрессии.';
            }
        }

        $aggregated = $this->aggregateResults($results, $splitMeta['holdout'], $candidateMetrics);

        if ($splitMeta['exists'] && $splitMeta['holdout'] !== []) {
            if ($aggregated['holdout']['examples'] === 0) {
                $reasons[] = 'В прогоне нет ни одного результата на holdout-подвыборке — допуск запрещён.';
            } elseif ($aggregated['holdout']['succeeded_examples'] <= 0 || $aggregated['holdout']['supported_examples'] <= 0) {
                $reasons[] = 'На holdout-подвыборке нет ни одной успешной поддержанной оценки — допуск запрещён.';
            } elseif ($aggregated['holdout']['failed_examples'] > 0) {
                $reasons[] = 'На holdout есть ошибки извлечения — допуск запрещён.';
            } elseif (bccomp($aggregated['holdout']['f1'] ?? '0', '0', 4) <= 0) {
                $reasons[] = 'Для допуска требуется положительный F1 на holdout.';
            }
        }

        $leakageVersions = $this->detectVersionLeakage($results, $splitMeta['holdout']);
        if ($leakageVersions !== []) {
            $reasons[] = 'Утечка holdout через общие document_version_id или одинаковое содержимое в tune: ['.implode(', ', $leakageVersions).'].';
        }

        if (($candidateMetrics['examples_evaluated'] ?? $aggregated['overall']['succeeded_examples']) <= 0
            || $aggregated['overall']['succeeded_examples'] <= 0
            || $aggregated['overall']['supported_examples'] <= 0) {
            $reasons[] = 'Ни один пример датасета не оценён успешно с поддержанной метрикой.';
        }

        $deltas = [];
        if ($baseline !== null) {
            $baselineRun = $this->resolveCanonicalRun($baseline);
            $baselineReasons = $this->validateBaseline($baselineRun);
            if ($resultsRun->metrics?->get('metrics_version') !== $baselineRun->metrics?->get('metrics_version')) {
                $baselineReasons[] = 'Разные версии метрик. Для нового эталона задайте отдельный --dataset-version.';
            }
            if ($baselineReasons !== []) {
                array_push($reasons, ...$baselineReasons);
            } else {
                $baselineResults = $this->evalRunReads->orderedResults($baselineRun);
                $baselineMetrics = $baselineRun->metrics?->all() ?? [];
                $baselineAgg = $this->aggregateResults($baselineResults, $splitMeta['holdout'], $baselineMetrics);

                $deltas = $this->computeDeltas($baselineAgg, $aggregated);

                foreach (['f1', 'row_coverage', 'exact_kopek_total_accuracy', 'tax_regime_match', 'resources_f1', 'passport_f1', 'regulatory_base_f1'] as $metricKey) {
                    $baseHoldoutVal = $baselineAgg['holdout'][$metricKey] ?? null;
                    $candHoldoutVal = $aggregated['holdout'][$metricKey] ?? null;

                    if ($baseHoldoutVal !== null && $candHoldoutVal === null) {
                        $reasons[] = "Метрика holdout.{$metricKey} исчезла относительно baseline #{$baselineRun->id}.";

                        continue;
                    }

                    if ($baseHoldoutVal !== null && bccomp($candHoldoutVal, $baseHoldoutVal, self::METRIC_SCALE) < 0) {
                        $reasons[] = "Регрессия holdout.{$metricKey}: {$baseHoldoutVal} -> {$candHoldoutVal} (baseline #{$baselineRun->id}).";
                    }
                }

                // Per-fixture holdout regression guard
                $candScores = $this->holdoutFixtureScores($results, $splitMeta['holdout']);
                foreach ($this->holdoutFixtureScores($baselineResults, $splitMeta['holdout']) as $code => $baseScore) {
                    $candScore = $candScores[$code] ?? null;
                    if ($candScore === null) {
                        $reasons[] = "Эталон holdout {$code} отсутствует (или не оценён успешно) в прогоне-кандидате.";
                    } elseif (bccomp($candScore, $baseScore, self::METRIC_SCALE) < 0) {
                        $reasons[] = "Регрессия holdout-эталона {$code}: {$baseScore} -> {$candScore}.";
                    }
                }
            }
        }

        $passed = $reasons === [];

        return [
            'verdict' => $passed ? 'accept' : 'reject',
            'passed' => $passed,
            'reasons' => $reasons,
            'baseline_run_id' => $baseline?->id,
            'deltas' => $deltas,
            'metrics' => $aggregated,
        ];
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
        $eval = $this->evalMetrics->compare($goldEstimates, $predictedEstimates);
        $matches = $this->evalMetrics->matchEstimates($goldEstimates, $predictedEstimates);

        $kopekMatched = 0;
        $kopekSupport = 0;
        $taxMatched = 0;
        $taxSupport = 0;

        foreach ($matches as $slot) {
            $goldEst = $slot['gold_index'] !== null ? ($goldEstimates[$slot['gold_index']] ?? null) : null;
            $predEst = $slot['predicted_index'] !== null ? ($predictedEstimates[$slot['predicted_index']] ?? null) : null;

            $goldTotal = $goldEst !== null ? $this->extractGrandTotalKopeks($goldEst) : null;
            if ($goldTotal !== null) {
                $kopekSupport++;
                $predTotal = $predEst !== null ? $this->extractGrandTotalKopeks($predEst) : null;
                if ($predTotal !== null && bccomp($goldTotal, $predTotal, 2) === 0) {
                    $kopekMatched++;
                }
            }

            $goldTax = $goldEst !== null ? $this->extractTaxRegime($goldEst) : null;
            if ($goldTax !== null) {
                $taxSupport++;
                $predTax = $predEst !== null ? $this->extractTaxRegime($predEst) : null;
                if ($predTax !== null && $goldTax === $predTax) {
                    $taxMatched++;
                }
            }
        }

        return [
            'precision' => $eval['overall']['precision'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['precision']),
            'recall' => $eval['overall']['recall'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['recall']),
            'f1' => $eval['overall']['f1'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['f1']),
            'row_coverage' => $this->formatMetricDecimal((string) $eval['row_coverage']),
            'per_field' => $eval['per_field'],
            'passport' => $eval['passport'],
            'resources' => $eval['resources'],
            'totals' => $eval['totals'],
            'passport_f1' => $this->averageNonNullF1($eval['passport']),
            'regulatory_base_f1' => $this->formatNullableMetric($eval['passport']['regulatory_base']['f1'] ?? null),
            'resources_f1' => $this->averageNonNullF1($eval['resources']),
            'exact_kopek_total_matched' => $kopekMatched,
            'exact_kopek_total_support' => $kopekSupport,
            'exact_kopek_total_accuracy' => $kopekSupport === 0
                ? null
                : bcround(bcdiv((string) $kopekMatched, (string) $kopekSupport, 8), self::METRIC_SCALE, \RoundingMode::HalfAwayFromZero),
            'tax_regime_matched' => $taxMatched,
            'tax_regime_support' => $taxSupport,
            'tax_regime_match' => $taxSupport === 0
                ? null
                : bcround(bcdiv((string) $taxMatched, (string) $taxSupport, 8), self::METRIC_SCALE, \RoundingMode::HalfAwayFromZero),
        ];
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

    /**
     * @return array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>}
     */
    private function evaluateFinalizedHit(EvalRun $existing): array
    {
        $canonical = $this->resolveCanonicalRun($existing);
        $metricsSource = $existing->metrics?->all() ?? [];
        $canonicalMetrics = $canonical->metrics?->all() ?? [];
        $recordedGate = $metricsSource['gate'] ?? $canonicalMetrics['gate'] ?? null;

        if (is_array($recordedGate)
            && array_key_exists('verdict', $recordedGate)
            && array_key_exists('passed', $recordedGate)) {
            $recordedBaselineId = $recordedGate['baseline_run_id'] ?? null;
            $baselineRunId = is_int($recordedBaselineId) || (is_string($recordedBaselineId) && ctype_digit($recordedBaselineId))
                ? (int) $recordedBaselineId
                : null;

            $passed = $existing->ci_status === 'pass' && (bool) $recordedGate['passed'];
            $reasons = array_values(array_filter(
                is_array($recordedGate['reasons'] ?? null) ? $recordedGate['reasons'] : [],
                is_string(...),
            ));
            if (! $passed && $reasons === []) {
                $reasons = ["Прогон #{$existing->id} ранее отклонён (ci_status={$existing->ci_status})."];
            }

            /** @var array<string, mixed> $deltas */
            $deltas = [];
            if (is_array($recordedGate['deltas'] ?? null)) {
                foreach ($recordedGate['deltas'] as $k => $v) {
                    if (is_string($k)) {
                        $deltas[$k] = $v;
                    }
                }
            }

            $storedMetrics = $metricsSource !== [] ? $metricsSource : $canonicalMetrics;
            if (is_array($storedMetrics['overall'] ?? null)
                && is_array($storedMetrics['tune'] ?? null)
                && is_array($storedMetrics['holdout'] ?? null)) {
                $metrics = [
                    'overall' => $storedMetrics['overall'],
                    'tune' => $storedMetrics['tune'],
                    'holdout' => $storedMetrics['holdout'],
                    'cost_micros' => $this->intFromMixed($storedMetrics['cost_micros'] ?? 0),
                    'prompt_tokens' => $this->intFromMixed($storedMetrics['prompt_tokens'] ?? 0),
                    'completion_tokens' => $this->intFromMixed($storedMetrics['completion_tokens'] ?? 0),
                    'avg_latency_ms' => is_float($storedMetrics['avg_latency_ms'] ?? null) || is_int($storedMetrics['avg_latency_ms'] ?? null)
                        ? (float) $storedMetrics['avg_latency_ms']
                        : 0.0,
                ];
            } else {
                $splitSnap = is_array($storedMetrics['split_snapshot'] ?? null) ? $storedMetrics['split_snapshot'] : null;
                $holdout = is_array($splitSnap['holdout'] ?? null)
                    ? array_values(array_filter($splitSnap['holdout'], is_string(...)))
                    : $this->loadSplitMetadata()['holdout'];
                $results = $this->evalRunReads->orderedResults($canonical);
                $metrics = $this->aggregateResults($results, $holdout, $storedMetrics);
            }

            return [
                'verdict' => $passed ? 'accept' : 'reject',
                'passed' => $passed,
                'reasons' => $reasons,
                'baseline_run_id' => $baselineRunId,
                'deltas' => $deltas,
                'metrics' => $metrics,
            ];
        }

        // Legacy rows without a recorded gate payload fall back to live evaluation against latest passed baseline.
        $baseline = $this->evalRunReads->latestPassedBaseline(
            $canonical->task,
            $canonical->document_type,
            $canonical->dataset_version,
            $canonical->id,
        );

        $gate = $this->evaluateRun($existing, $baseline);

        if ($existing->ci_status !== 'pass') {
            $gate['passed'] = false;
            $gate['verdict'] = 'reject';
            if ($gate['reasons'] === []) {
                $gate['reasons'] = ["Прогон #{$existing->id} ранее отклонён (ci_status={$existing->ci_status})."];
            }
        }

        return $gate;
    }

    /**
     * @param  array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}  $workloadRouting
     */
    private function resolveExecutionTarget(string $task, ?int $routingPolicyId, array $workloadRouting): ResolvedExecutionTarget
    {
        $request = new TargetSelectionRequest(
            docType: $task === 'screening' ? 'any' : AiDocumentType::Estimate->value,
            purpose: $task === 'screening' ? TaskPurpose::Screening : TaskPurpose::AttachedFull,
            tier: $task === 'screening' ? ComplexityTier::Triage : ComplexityTier::Any,
            estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
            pageCount: $workloadRouting['page_count'],
            expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
            isBackgroundRun: true,
            isScanned: $workloadRouting['is_scanned'],
            spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? 'doc_ver:'.$workloadRouting['document_version_id'] : null,
        );

        if ($routingPolicyId !== null) {
            /** @var LlmRoutingPolicy|null $policy */
            $policy = $this->evalRunReads->routingPolicy($routingPolicyId);

            if ($policy === null) {
                throw new RuntimeException("Политика маршрутизации #{$routingPolicyId} не найдена.");
            }

            $resolved = $this->targetResolver->resolveForCandidatePolicy($request, $policy);
            if ($resolved instanceof AllTargetsExhausted && $task !== 'screening') {
                $fallbackRequest = new TargetSelectionRequest(
                    docType: AiDocumentType::Estimate->value,
                    purpose: TaskPurpose::Rows,
                    tier: ComplexityTier::Any,
                    estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
                    pageCount: $workloadRouting['page_count'],
                    expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
                    isBackgroundRun: true,
                    isScanned: $workloadRouting['is_scanned'],
                    spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? 'doc_ver:'.$workloadRouting['document_version_id'] : null,
                );
                $resolved = $this->targetResolver->resolveForCandidatePolicy($fallbackRequest, $policy);
            }
            if ($resolved instanceof AllTargetsExhausted) {
                throw new OperationDenied('llm_all_routes_exhausted');
            }

            return $resolved;
        }

        $resolved = $this->targetResolver->resolve($request);
        if ($resolved instanceof AllTargetsExhausted && $task !== 'screening') {
            $fallbackRequest = new TargetSelectionRequest(
                docType: AiDocumentType::Estimate->value,
                purpose: TaskPurpose::Rows,
                tier: ComplexityTier::Any,
                estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
                pageCount: $workloadRouting['page_count'],
                expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
                isBackgroundRun: true,
                isScanned: $workloadRouting['is_scanned'],
                spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? 'doc_ver:'.$workloadRouting['document_version_id'] : null,
            );
            $resolved = $this->targetResolver->resolve($fallbackRequest);
        }
        if ($resolved instanceof AllTargetsExhausted) {
            throw new OperationDenied('llm_all_routes_exhausted');
        }

        return $resolved;
    }

    private function composePinnedPrompt(string $task, ?int $promptId, ?int $dictionaryId): ComposedPrompt
    {
        $candidatePrompt = $promptId !== null ? $this->evalRunReads->candidatePrompt($promptId) : null;
        $candidateDictionary = $dictionaryId !== null
            ? $this->evalRunReads->candidateDictionary($dictionaryId)
            : null;

        $step = $this->resolvePromptStepForCandidate($task, $candidatePrompt, $candidateDictionary);

        $composed = $this->promptComposer->compose(
            step: $step,
            candidatePrompt: $candidatePrompt,
            context: $candidateDictionary !== null ? ['candidate_dictionary' => $candidateDictionary] : [],
        );

        if ($step === EstimatePromptStep::ExtractionAttachedFull) {
            $attachedUser = AttachedEstimateContract::resolveAttachedUserInstructionWithCandidate($step, $candidatePrompt);
            if ($attachedUser !== null) {
                return new ComposedPrompt(
                    systemPart: $composed->systemPart,
                    rulesHash: $composed->rulesHash,
                    promptVersionSet: $composed->promptVersionSet,
                    attachedUserInstruction: $attachedUser,
                );
            }
        }

        return $composed;
    }

    private function resolvePromptStepForCandidate(string $task, ?Prompt $candidatePrompt, ?ParsingDictionary $candidateDictionary): PromptStep
    {
        if ($task === 'screening') {
            return CorePromptStep::ScreeningClassify;
        }

        if ($candidatePrompt !== null) {
            if ($candidatePrompt->step === CorePromptStep::Global->value
                || $candidatePrompt->step === EstimatePromptStep::ExtractionGlobal->value) {
                return EstimatePromptStep::ExtractionAttachedFull;
            }

            $resolved = EstimatePromptStep::tryFrom($candidatePrompt->step);
            if ($resolved === null) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' step '{$candidatePrompt->step}' is incompatible with task '{$task}'.");
            }

            return $resolved;
        }

        if ($candidateDictionary !== null) {
            $steps = $candidateDictionary->applies_to_steps;
            if (in_array(EstimatePromptStep::ExtractionAttachedFull->value, $steps, true)) {
                return EstimatePromptStep::ExtractionAttachedFull;
            }
            foreach ($steps as $stepValue) {
                $candidateStep = EstimatePromptStep::tryFrom($stepValue);
                if ($candidateStep !== null) {
                    return $candidateStep;
                }
            }

            throw new InvalidArgumentException("Candidate dictionary '{$candidateDictionary->code}' does not apply to any extraction step.");
        }

        return EstimatePromptStep::ExtractionAttachedFull;
    }

    /**
     * @param  Collection<int, DatasetExample>  $examples
     * @param  array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}>  $resolvedInputs
     * @return array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}
     */
    private function deriveWorkloadRoutingInputs(ComposedPrompt $composed, Collection $examples, array $resolvedInputs): array
    {
        $systemTokens = $composed->systemPart === '' ? 0 : (int) ceil(strlen($composed->systemPart) / 4);
        $versionIds = $examples
            ->map(static fn (DatasetExample $example): int => (int) $example->document_version_id)
            ->filter()->unique()->values()->all();

        /** @var array<int, list<DocumentRepresentation>> $repsByVersion */
        $repsByVersion = [];
        if ($versionIds !== []) {
            foreach ($this->evalRunReads->representations($versionIds) as $repRow) {
                $repsByVersion[(int) $repRow->document_version_id][] = $repRow;
            }
        }

        $maxExampleTokens = 0;
        $maxPageCount = 1;
        $anyScanned = false;

        foreach ($examples as $example) {
            /** @var DatasetExample $example */
            $resolvedInput = $resolvedInputs[$example->id] ?? null;
            $versionReps = $repsByVersion[(int) $example->document_version_id] ?? [];
            $repr = null;
            if (is_array($resolvedInput) && isset($resolvedInput['representation_kind'])) {
                foreach ($versionReps as $candidateRep) {
                    if ($candidateRep->kind === $resolvedInput['representation_kind']) {
                        $repr = $candidateRep;
                        break;
                    }
                }
            }
            $repr ??= $versionReps[0] ?? null;

            $pageCount = 1;
            $isScanned = false;
            if ($repr !== null) {
                $manifest = $this->decodeJsonMap($repr->getAttribute('coverage_manifest'));
                $meta = $this->decodeJsonMap($repr->meta);
                $sourceUnits = is_int($manifest['source_units'] ?? null) ? $manifest['source_units'] : null;
                $pageCount = max(1, (int) ($sourceUnits ?? $repr->page_count ?? 1));

                $pages = $manifest['pages'] ?? null;
                if (is_array($pages) && $pages !== []) {
                    $ocrPages = 0;
                    $nativePages = 0;
                    foreach ($pages as $page) {
                        if (! is_array($page)) {
                            continue;
                        }
                        $status = $page['status'] ?? null;
                        if ($status === PageTextStatus::OcrText->value) {
                            $ocrPages++;
                        } elseif ($status === PageTextStatus::NativeText->value) {
                            $nativePages++;
                        }
                    }
                    if ($ocrPages > 0 && $ocrPages >= $nativePages) {
                        $isScanned = true;
                    }
                } elseif ($meta !== []) {
                    $isScanned = ($meta['is_scanned'] ?? $meta['scanned'] ?? false) === true;
                }
            }

            $exampleTokens = 0;
            if ($repr !== null && is_int($repr->token_estimate) && $repr->token_estimate > 0) {
                $exampleTokens = $repr->token_estimate;
            } elseif (is_array($resolvedInput) && isset($resolvedInput['text'])) {
                $exampleTokens = (int) ceil(strlen($resolvedInput['text']) / 4);
            } elseif ($repr !== null && is_int($repr->size_bytes) && $repr->size_bytes > 0) {
                $exampleTokens = (int) ceil($repr->size_bytes / 4);
            }

            $maxExampleTokens = max($maxExampleTokens, $exampleTokens);
            $maxPageCount = max($maxPageCount, $pageCount);
            $anyScanned = $anyScanned || $isScanned;
        }

        return [
            'estimated_input_tokens' => $systemTokens + $maxExampleTokens,
            'page_count' => $maxPageCount,
            'is_scanned' => $anyScanned,
            'expected_prefix_reuses' => max(1, $examples->count()),
            'document_version_id' => $examples->count() === 1 ? $examples->first()?->document_version_id : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(mixed $value): array
    {
        if ($value instanceof Collection) {
            /** @var array<string, mixed> $mapped */
            $mapped = [];
            foreach ($value->all() as $k => $v) {
                if (is_string($k)) {
                    $mapped[$k] = $v;
                }
            }

            return $mapped;
        }

        if (is_string($value) && $value !== '') {
            try {
                $decoded = json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);
                $value = is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                return [];
            }
        }

        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $mapped */
        $mapped = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $mapped[$k] = $v;
            }
        }

        return $mapped;
    }

    /**
     * @param  array<string, int>  $promptVersionSet
     * @param  Collection<int, DatasetExample>  $examples
     * @param  array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}>  $resolvedInputs
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}  $splitMeta
     * @param  list<int>  $crossSplitVersionIds
     * @param  array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}  $workloadRouting
     */
    private function computeRunFingerprint(
        string $task,
        string $documentType,
        string $datasetVersion,
        string $split,
        ResolvedExecutionTarget $target,
        array $promptVersionSet,
        string $rulesHash,
        ?string $attachedUserInstruction,
        Collection $examples,
        array $resolvedInputs,
        array $splitMeta,
        array $crossSplitVersionIds,
        array $workloadRouting,
        ?int $promptId,
        ?int $dictionaryId,
        ?int $routingPolicyId,
    ): string {
        ksort($promptVersionSet);
        $holdoutCodes = $splitMeta['holdout'];
        $sortedHoldout = $holdoutCodes;
        sort($sortedHoldout);
        $sortedTune = $splitMeta['tune'];
        sort($sortedTune);
        $sortedOverlap = $splitMeta['overlap'];
        sort($sortedOverlap);

        $examplePins = $examples
            ->sortBy('id')
            ->map(static function (DatasetExample $ex) use ($resolvedInputs, $holdoutCodes): array {
                $input = $resolvedInputs[$ex->id] ?? ['skip' => 'unresolved'];
                $inputHash = isset($input['skip'])
                    ? 'skip:'.$input['skip']
                    : hash('sha256', $input['representation_kind']->value.':'.$input['text']);
                $code = $ex->fixture?->code;

                return [
                    'id' => $ex->id,
                    'version' => $ex->version,
                    'document_version_id' => $ex->document_version_id,
                    'split_membership' => ($code !== null && in_array($code, $holdoutCodes, true)) ? 'holdout' : 'tune',
                    'gold_hash' => hash('sha256', CanonicalJson::encode($ex->gold?->all() ?? [])),
                    'input_hash' => $inputHash,
                ];
            })
            ->values()
            ->all();

        return hash('sha256', CanonicalJson::encode([
            'task' => $task,
            ...($task === 'extraction' ? ['metrics_version' => EvalMetrics::VERSION] : []),
            'document_type' => $documentType,
            'dataset_version' => $datasetVersion,
            'split' => $split,
            'provider' => $target->account->provider->code,
            'account_id' => $target->account->id,
            'execution_via' => $target->account->execution_via,
            'model' => $target->model->model_key,
            'remote_model_id' => $target->target->remote_model_id,
            'policy_settings' => [
                'policy_id' => $target->policy->id,
                'document_type' => $target->policy->scope_key,
                'purpose' => $target->policy->purpose,
                'complexity_tier' => $target->policy->complexity_tier,
                'min_pages' => $target->policy->minPages(),
                'max_pages' => $target->policy->maxPages(),
                'effort' => $target->policy->effort,
                'input_mode' => $target->inputMode,
                'service_tier' => $target->serviceTier,
                'resolved_effort' => $target->resolvedEffort,
                'max_output_tokens' => $target->policy->max_output_tokens,
                'max_cost_usd_micros' => $target->policy->max_cost_usd_micros,
                'preferred_execution_via' => $target->policy->preferred_execution_via,
                'pinned_account_id' => $target->policy->pinned_account_id,
                'requires_raw_pdf_vision' => $target->policy->requiresRawPdfVision(),
                'api_surface' => $target->apiSurface,
                'planned_cache_ttl' => $target->plannedCacheTtl,
            ],
            'workload_routing_inputs' => $workloadRouting,
            'prompt_version_set' => $promptVersionSet,
            'rules_hash' => $rulesHash,
            'attached_user_hash' => $attachedUserInstruction !== null ? hash('sha256', $attachedUserInstruction) : null,
            'split_snapshot' => [
                'exists' => $splitMeta['exists'],
                'holdout' => $sortedHoldout,
                'tune' => $sortedTune,
                'overlap' => $sortedOverlap,
                'cross_split_version_ids' => $crossSplitVersionIds,
            ],
            'examples' => $examplePins,
            'prompt_id' => $promptId,
            'dictionary_id' => $dictionaryId,
            'routing_policy_id' => $routingPolicyId,
        ]));
    }

    /**
     * @return array{finalized: ?EvalRun, run: ?EvalRun, tracked_to_link: ?EvalRun}
     */
    private function resolveOrAllocateRun(
        string $fingerprint,
        string $task,
        string $documentType,
        string $datasetVersion,
        string $providerCode,
        string $modelKey,
        ComposedPrompt $composed,
        bool $force,
        ?int $runId,
    ): array {
        if ($runId !== null) {
            return DB::transaction(function () use (
                $fingerprint,
                $task,
                $documentType,
                $datasetVersion,
                $providerCode,
                $modelKey,
                $composed,
                $force,
                $runId,
            ): array {
                $tracked = $this->evalRunReads->lockRun($runId)
                    ?? throw new RuntimeException("EvalRun #{$runId} не найден.");

                $boundFingerprint = $tracked->metrics?->get('run_fingerprint');
                $canonicalOfTracked = $this->resolveCanonicalRun($tracked);
                $effectiveFingerprint = is_string($boundFingerprint) && $boundFingerprint !== ''
                    ? $boundFingerprint
                    : $canonicalOfTracked->metrics?->get('run_fingerprint');

                if ($this->isFinalizedRun($tracked)) {
                    if ($effectiveFingerprint === $fingerprint || $effectiveFingerprint === null) {
                        return ['finalized' => $tracked, 'run' => null, 'tracked_to_link' => null];
                    }

                    // Finalized tracked run had different inputs: allocate/reuse a separate canonical run without reopening $tracked.
                    return $this->allocateCanonicalWithoutTracked(
                        $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
                    );
                }

                if (is_string($boundFingerprint) && $boundFingerprint !== '') {
                    if ($boundFingerprint === $fingerprint) {
                        $metrics = array_merge($tracked->metrics->all(), [
                            'is_dry_run' => false,
                            'is_canonical' => true,
                            'rules_hash' => $composed->rulesHash,
                            'run_fingerprint' => $fingerprint,
                        ]);
                        $this->evalRuns->finish($tracked, [
                            'document_type' => $documentType,
                            'task' => $task,
                            'dataset_version' => $datasetVersion,
                            'provider' => $providerCode,
                            'model' => $modelKey,
                            'prompt_version_set' => $composed->promptVersionSet,
                            'metrics' => $metrics,
                            'ci_status' => 'running',
                            'finished_at' => null,
                        ]);

                        return ['finalized' => null, 'run' => $this->evalRunReads->refresh($tracked), 'tracked_to_link' => null];
                    }

                    // Unfinished tracked run already bound to a different fingerprint: allocate a new canonical run.
                    return $this->allocateCanonicalWithoutTracked(
                        $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
                    );
                }

                // Fresh queued run (not yet bound to any fingerprint).
                if (! $force) {
                    $existing = $this->evalRunReads->findCompletedByFingerprint($fingerprint);
                    if ($existing !== null && $existing->id !== $tracked->id) {
                        $gate = $this->evaluateFinalizedHit($existing);
                        $linked = $this->linkTrackedRunToCanonical($tracked, $existing, $gate, $fingerprint);

                        return ['finalized' => $linked, 'run' => null, 'tracked_to_link' => null];
                    }

                    $inFlight = $this->evalRunReads->findInFlightByFingerprint($fingerprint, excludeRunId: $tracked->id);
                    if ($inFlight !== null) {
                        return ['finalized' => null, 'run' => $inFlight, 'tracked_to_link' => $tracked];
                    }
                }

                $metrics = array_merge($tracked->metrics?->all() ?? [], [
                    'is_dry_run' => false,
                    'is_canonical' => true,
                    'rules_hash' => $composed->rulesHash,
                    'run_fingerprint' => $fingerprint,
                ]);
                $this->evalRuns->finish($tracked, [
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $datasetVersion,
                    'provider' => $providerCode,
                    'model' => $modelKey,
                    'prompt_version_set' => $composed->promptVersionSet,
                    'metrics' => $metrics,
                    'ci_status' => 'running',
                    'finished_at' => null,
                ]);

                return ['finalized' => null, 'run' => $this->evalRunReads->refresh($tracked), 'tracked_to_link' => null];
            });
        }

        return $this->allocateCanonicalWithoutTracked(
            $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
        );
    }

    /**
     * @return array{finalized: ?EvalRun, run: ?EvalRun, tracked_to_link: ?EvalRun}
     */
    private function allocateCanonicalWithoutTracked(
        string $fingerprint,
        string $task,
        string $documentType,
        string $datasetVersion,
        string $providerCode,
        string $modelKey,
        ComposedPrompt $composed,
        bool $force,
    ): array {
        if (! $force) {
            $existing = $this->evalRunReads->findCompletedByFingerprint($fingerprint);
            if ($existing !== null) {
                return ['finalized' => $existing, 'run' => null, 'tracked_to_link' => null];
            }

            $inFlight = $this->evalRunReads->findInFlightByFingerprint($fingerprint);
            if ($inFlight !== null) {
                return ['finalized' => null, 'run' => $inFlight, 'tracked_to_link' => null];
            }
        }

        $created = $this->evalRuns->start([
            'document_type' => $documentType,
            'task' => $task,
            'dataset_version' => $datasetVersion,
            'provider' => $providerCode,
            'model' => $modelKey,
            'prompt_version_set' => $composed->promptVersionSet,
            'metrics' => [
                'is_dry_run' => false,
                'is_canonical' => true,
                'rules_hash' => $composed->rulesHash,
                'run_fingerprint' => $fingerprint,
            ],
            'ci_status' => 'running',
            'started_at' => now(),
            'finished_at' => null,
        ]);

        return ['finalized' => null, 'run' => $created, 'tracked_to_link' => null];
    }

    /**
     * @param  array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>}  $gate
     */
    private function linkTrackedRunToCanonical(EvalRun $tracked, EvalRun $canonical, array $gate, string $fingerprint): EvalRun
    {
        $canonicalRun = $this->resolveCanonicalRun($canonical);
        $canonicalMetrics = $canonicalRun->metrics?->all() ?? [];
        unset($canonicalMetrics['run_fingerprint']);

        $linkedMetrics = array_merge($canonicalMetrics, [
            'is_canonical' => false,
            'canonical_eval_run_id' => $canonicalRun->id,
            'deduplicated_from_run_id' => $canonicalRun->id,
            'matched_run_fingerprint' => $fingerprint,
            'gate' => [
                'verdict' => $gate['verdict'],
                'passed' => $gate['passed'],
                'reasons' => $gate['reasons'],
                'baseline_run_id' => $gate['baseline_run_id'],
                'deltas' => $gate['deltas'],
            ],
        ]);

        $this->evalRuns->finish($tracked, [
            'document_type' => $canonicalRun->document_type,
            'task' => $canonicalRun->task,
            'dataset_version' => $canonicalRun->dataset_version,
            'provider' => $canonicalRun->provider,
            'model' => $canonicalRun->model,
            'prompt_version_set' => $canonicalRun->prompt_version_set?->all(),
            'metrics' => $linkedMetrics,
            'ci_status' => $gate['passed'] ? 'pass' : 'fail',
            'finished_at' => now(),
        ]);

        return $this->evalRunReads->refresh($tracked);
    }

    private function resolveCanonicalRun(EvalRun $run): EvalRun
    {
        $seen = [$run->id => true];
        $current = $run;

        while (true) {
            $linkedId = $current->metrics?->get('canonical_eval_run_id');
            if (! is_int($linkedId) && ! (is_string($linkedId) && ctype_digit($linkedId))) {
                return $current;
            }
            $nextId = (int) $linkedId;
            if (isset($seen[$nextId])) {
                return $current;
            }
            $seen[$nextId] = true;
            $next = $this->evalRunReads->find($nextId);
            if ($next === null) {
                return $current;
            }
            $current = $next;
        }
    }

    private function isFinalizedRun(EvalRun $run): bool
    {
        return $run->finished_at !== null
            || ! in_array($run->ci_status, ['queued', 'running'], true);
    }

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
                'rules_hash' => $rulesHash,
            ],
        );
    }

    private function resolveDatasetVersion(?string $datasetVersion): string
    {
        $resolved = ($datasetVersion === null || $datasetVersion === '')
            ? config('ai.eval.dataset_version', 'v1')
            : $datasetVersion;

        if (! is_string($resolved) || $resolved === '') {
            throw new UnexpectedValueException('Значение --dataset-version и config(ai.eval.dataset_version) должно быть непустой строкой.');
        }

        return $resolved;
    }

    /**
     * @return array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}
     */
    private function loadSplitMetadata(): array
    {
        $path = config('ai.fixtures.splits_path');
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $decoded = json_decode($raw, associative: true);
        if (! is_array($decoded)) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $holdout = is_array($decoded['holdout'] ?? null)
            ? array_values(array_filter($decoded['holdout'], is_string(...)))
            : [];
        $tune = is_array($decoded['tune'] ?? null)
            ? array_values(array_filter($decoded['tune'], is_string(...)))
            : [];
        $overlap = array_values(array_intersect($holdout, $tune));

        return ['exists' => true, 'holdout' => $holdout, 'tune' => $tune, 'overlap' => $overlap];
    }

    /**
     * @param  Collection<int, DatasetExample>  $examples
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    private function detectExampleVersionLeakage(Collection $examples, array $holdoutCodes): array
    {
        if ($holdoutCodes === []) {
            return [];
        }

        $holdoutVersionIds = [];
        $tuneVersionIds = [];
        $evaluatedVersionIds = [];

        foreach ($examples as $example) {
            $versionId = (int) $example->document_version_id;
            $evaluatedVersionIds[] = $versionId;
            $code = $example->fixture?->code;
            if ($code === null) {
                continue;
            }

            if (in_array($code, $holdoutCodes, true)) {
                $holdoutVersionIds[$versionId] = true;
            } else {
                $tuneVersionIds[$versionId] = true;
            }
        }

        $directLeakage = array_map('intval', array_keys(array_intersect_key($holdoutVersionIds, $tuneVersionIds)));
        $crossSplitDb = $this->datasetExamples->crossSplitDocumentVersionIds($evaluatedVersionIds, $holdoutCodes);

        $all = array_values(array_unique([...$directLeakage, ...$crossSplitDb]));
        sort($all);

        return $all;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    private function detectVersionLeakage(Collection $results, array $holdoutCodes): array
    {
        if ($holdoutCodes === []) {
            return [];
        }

        $holdoutVersionIds = [];
        $tuneVersionIds = [];
        $evaluatedVersionIds = [];

        foreach ($results as $result) {
            $example = $result->datasetExample;
            if ($example === null) {
                continue;
            }
            $versionId = (int) $example->document_version_id;
            $evaluatedVersionIds[] = $versionId;
            $code = $example->fixture?->code;
            if ($code === null) {
                continue;
            }

            if (in_array($code, $holdoutCodes, true)) {
                $holdoutVersionIds[$versionId] = true;
            } else {
                $tuneVersionIds[$versionId] = true;
            }
        }

        $directLeakage = array_map('intval', array_keys(array_intersect_key($holdoutVersionIds, $tuneVersionIds)));
        $crossSplitDb = $this->datasetExamples->crossSplitDocumentVersionIds($evaluatedVersionIds, $holdoutCodes);

        $all = array_values(array_unique([...$directLeakage, ...$crossSplitDb]));
        sort($all);

        return $all;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @param  array<string, mixed>  $runMetrics
     * @return array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }
     */
    private function aggregateResults(Collection $results, array $holdoutCodes, array $runMetrics): array
    {
        $all = [];
        $tune = [];
        $holdout = [];

        foreach ($results as $result) {
            $all[] = $result;
            $code = $result->datasetExample?->fixture?->code;
            if ($code !== null && in_array($code, $holdoutCodes, true)) {
                $holdout[] = $result;
            } else {
                $tune[] = $result;
            }
        }

        $costMicros = $runMetrics['cost_micros'] ?? null;
        $promptTokens = $runMetrics['prompt_tokens'] ?? null;
        $completionTokens = $runMetrics['completion_tokens'] ?? null;
        $avgLatency = $runMetrics['avg_latency_ms'] ?? null;

        return [
            'overall' => $this->aggregateBucket($all),
            'tune' => $this->aggregateBucket($tune),
            'holdout' => $this->aggregateBucket($holdout),
            'cost_micros' => is_int($costMicros) || is_numeric($costMicros)
                ? (int) $costMicros
                : $this->sumDetailInt($results, 'cost_micros'),
            'prompt_tokens' => is_int($promptTokens) || is_numeric($promptTokens)
                ? (int) $promptTokens
                : $this->sumDetailInt($results, 'prompt_tokens'),
            'completion_tokens' => is_int($completionTokens) || is_numeric($completionTokens)
                ? (int) $completionTokens
                : $this->sumDetailInt($results, 'completion_tokens'),
            'avg_latency_ms' => is_float($avgLatency) || is_int($avgLatency)
                ? (float) $avgLatency
                : $this->averageLatency($results),
        ];
    }

    /**
     * @param  list<EvalResult>  $bucket
     * @return array{
     *     examples: int,
     *     succeeded_examples: int,
     *     failed_examples: int,
     *     unsupported_examples: int,
     *     supported_examples: int,
     *     f1: ?numeric-string,
     *     precision: ?numeric-string,
     *     recall: ?numeric-string,
     *     row_coverage: ?numeric-string,
     *     exact_kopek_total_accuracy: ?numeric-string,
     *     tax_regime_match: ?numeric-string,
     *     resources_f1: ?numeric-string,
     *     passport_f1: ?numeric-string,
     *     regulatory_base_f1: ?numeric-string,
     * }
     */
    private function aggregateBucket(array $bucket): array
    {
        if ($bucket === []) {
            return [
                'examples' => 0,
                'succeeded_examples' => 0,
                'failed_examples' => 0,
                'unsupported_examples' => 0,
                'supported_examples' => 0,
                'f1' => null,
                'precision' => null,
                'recall' => null,
                'row_coverage' => null,
                'exact_kopek_total_accuracy' => null,
                'tax_regime_match' => null,
                'resources_f1' => null,
                'passport_f1' => null,
                'regulatory_base_f1' => null,
            ];
        }

        $succeededCount = 0;
        $failedCount = 0;
        $unsupportedCount = 0;
        $supportedCount = 0;
        $f1Sum = '0';
        $f1Count = 0;
        $precSum = '0';
        $precCount = 0;
        $recSum = '0';
        $recCount = 0;
        $covSum = '0';
        $covCount = 0;
        $resSum = '0';
        $resCount = 0;
        $passSum = '0';
        $passCount = 0;
        $regSum = '0';
        $regCount = 0;
        $kopekMatched = 0;
        $kopekSupport = 0;
        $taxMatched = 0;
        $taxSupport = 0;

        foreach ($bucket as $result) {
            $details = $result->details?->all() ?? [];
            $outcome = $this->resolveEvaluationOutcome($result);

            if ($outcome === 'failed') {
                $failedCount++;
                $f1Sum = bcadd($f1Sum, '0', 8);
                $f1Count++;

                continue;
            }

            $succeededCount++;

            if ($outcome === 'unsupported') {
                $unsupportedCount++;
            } else {
                $primaryVal = $this->resolvePrimaryMetricValue($result, $outcome);
                if ($primaryVal !== null) {
                    $supportedCount++;
                    $f1Sum = bcadd($f1Sum, $primaryVal, 8);
                    $f1Count++;
                } else {
                    $unsupportedCount++;
                }
            }

            $prec = $this->nullableNumericString($details['precision'] ?? null);
            if ($prec !== null) {
                $precSum = bcadd($precSum, $prec, 8);
                $precCount++;
            }

            $rec = $this->nullableNumericString($details['recall'] ?? null);
            if ($rec !== null) {
                $recSum = bcadd($recSum, $rec, 8);
                $recCount++;
            }

            $cov = $this->nullableNumericString($details['row_coverage'] ?? null);
            if ($cov !== null) {
                $covSum = bcadd($covSum, $cov, 8);
                $covCount++;
            }

            $resF1 = $this->nullableNumericString($details['resources_f1'] ?? null);
            if ($resF1 !== null) {
                $resSum = bcadd($resSum, $resF1, 8);
                $resCount++;
            }

            $passF1 = $this->nullableNumericString($details['passport_f1'] ?? null);
            if ($passF1 !== null) {
                $passSum = bcadd($passSum, $passF1, 8);
                $passCount++;
            }

            $regF1 = $this->nullableNumericString($details['regulatory_base_f1'] ?? null);
            if ($regF1 !== null) {
                $regSum = bcadd($regSum, $regF1, 8);
                $regCount++;
            }

            $kopekSupport += $this->intFromMixed($details['exact_kopek_total_support'] ?? 0);
            $kopekMatched += $this->intFromMixed($details['exact_kopek_total_matched'] ?? 0);
            $taxSupport += $this->intFromMixed($details['tax_regime_support'] ?? 0);
            $taxMatched += $this->intFromMixed($details['tax_regime_matched'] ?? 0);
        }

        return [
            'examples' => count($bucket),
            'succeeded_examples' => $succeededCount,
            'failed_examples' => $failedCount,
            'unsupported_examples' => $unsupportedCount,
            'supported_examples' => $supportedCount,
            'f1' => $f1Count === 0 ? null : $this->bcRoundScale(bcdiv($f1Sum, (string) $f1Count, 8)),
            'precision' => $precCount === 0 ? null : $this->bcRoundScale(bcdiv($precSum, (string) $precCount, 8)),
            'recall' => $recCount === 0 ? null : $this->bcRoundScale(bcdiv($recSum, (string) $recCount, 8)),
            'row_coverage' => $covCount === 0 ? null : $this->bcRoundScale(bcdiv($covSum, (string) $covCount, 8)),
            'exact_kopek_total_accuracy' => $kopekSupport === 0
                ? null
                : $this->bcRoundScale(bcdiv((string) $kopekMatched, (string) $kopekSupport, 8)),
            'tax_regime_match' => $taxSupport === 0
                ? null
                : $this->bcRoundScale(bcdiv((string) $taxMatched, (string) $taxSupport, 8)),
            'resources_f1' => $resCount === 0 ? null : $this->bcRoundScale(bcdiv($resSum, (string) $resCount, 8)),
            'passport_f1' => $passCount === 0 ? null : $this->bcRoundScale(bcdiv($passSum, (string) $passCount, 8)),
            'regulatory_base_f1' => $regCount === 0 ? null : $this->bcRoundScale(bcdiv($regSum, (string) $regCount, 8)),
        ];
    }

    /**
     * @return 'supported'|'unsupported'|'failed'
     */
    private function resolveEvaluationOutcome(EvalResult $result): string
    {
        $details = $result->details?->all() ?? [];
        $explicit = $details['evaluation_outcome'] ?? null;
        if (in_array($explicit, ['supported', 'unsupported', 'failed'], true)) {
            return $explicit;
        }

        $error = $details['error'] ?? null;
        if (is_string($error) && $error !== '') {
            return 'failed';
        }

        if ($result->metric === 'f1' && array_key_exists('f1', $details)) {
            return $this->nullableNumericString($details['f1']) === null ? 'unsupported' : 'supported';
        }

        return $this->nullableNumericString($result->value) === null ? 'unsupported' : 'supported';
    }

    /**
     * @return numeric-string|null
     */
    private function resolvePrimaryMetricValue(EvalResult $result, string $outcome): ?string
    {
        if ($outcome !== 'supported') {
            return null;
        }

        $details = $result->details?->all() ?? [];
        if ($result->metric === 'f1' && array_key_exists('f1', $details)) {
            return $this->nullableNumericString($details['f1']);
        }

        return $this->nullableNumericString($result->value);
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     */
    private function sumDetailInt(Collection $results, string $key): int
    {
        $total = 0;
        foreach ($results as $result) {
            $total += $this->intFromMixed($result->details?->get($key));
        }

        return $total;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     */
    private function averageLatency(Collection $results): float
    {
        if ($results->isEmpty()) {
            return 0.0;
        }

        $sum = $this->sumDetailInt($results, 'latency_ms');

        return (float) bcround(bcdiv((string) $sum, (string) $results->count(), 4), 2, \RoundingMode::HalfAwayFromZero);
    }

    /**
     * @return list<string>
     */
    private function validateBaseline(EvalRun $baseline): array
    {
        $reasons = [];
        $metrics = $baseline->metrics?->all() ?? [];

        if ($baseline->provider === 'dry-run' || $baseline->model === 'dry-run' || ($metrics['is_dry_run'] ?? false) === true) {
            $reasons[] = "Baseline #{$baseline->id} является симуляцией (dry-run).";
        }
        if ($baseline->prompt_version_set === null || $baseline->prompt_version_set->isEmpty()) {
            $reasons[] = "Baseline #{$baseline->id} не имеет prompt_version_set.";
        }
        if ($metrics === []) {
            $reasons[] = "Baseline #{$baseline->id} не имеет метрик.";
        }

        return $reasons;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @return array<string, numeric-string>
     */
    private function holdoutFixtureScores(Collection $results, array $holdoutCodes): array
    {
        $scores = [];
        foreach ($results as $result) {
            $code = $result->datasetExample?->fixture?->code;
            if ($code === null || ! in_array($code, $holdoutCodes, true)) {
                continue;
            }
            $outcome = $this->resolveEvaluationOutcome($result);
            if ($outcome !== 'supported') {
                continue;
            }
            $val = $this->resolvePrimaryMetricValue($result, $outcome);
            if ($val !== null) {
                $scores[$code] = $this->bcRoundScale($val);
            }
        }

        return $scores;
    }

    /**
     * @param  array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }  $baseAgg
     * @param  array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }  $candAgg
     * @return array<string, mixed>
     */
    private function computeDeltas(array $baseAgg, array $candAgg): array
    {
        $deltas = [];
        foreach (['overall', 'tune', 'holdout'] as $split) {
            $baseSplit = $baseAgg[$split];
            $candSplit = $candAgg[$split];
            foreach (['f1', 'row_coverage', 'exact_kopek_total_accuracy', 'tax_regime_match', 'resources_f1', 'passport_f1', 'regulatory_base_f1'] as $metric) {
                $b = $baseSplit[$metric];
                $c = $candSplit[$metric];
                $deltas["{$split}_{$metric}_delta"] = ($b !== null && $c !== null)
                    ? bcsub($c, $b, self::METRIC_SCALE)
                    : null;
            }
        }

        $deltas['cost_micros_delta'] = $candAgg['cost_micros'] - $baseAgg['cost_micros'];
        $baseLat = $this->nullableNumericString($baseAgg['avg_latency_ms']) ?? '0';
        $candLat = $this->nullableNumericString($candAgg['avg_latency_ms']) ?? '0';
        $deltas['avg_latency_ms_delta'] = bcsub($candLat, $baseLat, 2);

        return $deltas;
    }

    /**
     * @param  array<string, array{precision: ?float, recall: ?float, f1: ?float}>  $fields
     * @return ?numeric-string
     */
    private function averageNonNullF1(array $fields): ?string
    {
        $sum = '0';
        $count = 0;
        foreach ($fields as $entry) {
            $f1 = $this->nullableNumericString($entry['f1'] ?? null);
            if ($f1 !== null) {
                $sum = bcadd($sum, $f1, 8);
                $count++;
            }
        }

        return $count === 0 ? null : $this->bcRoundScale(bcdiv($sum, (string) $count, 8));
    }

    /**
     * @return ?numeric-string
     */
    private function formatNullableMetric(mixed $value): ?string
    {
        $num = $this->nullableNumericString($value);

        return $num === null ? null : $this->bcRoundScale($num);
    }

    /**
     * @return numeric-string|null
     */
    private function nullableNumericString(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $str = (string) $value;

            return is_numeric($str) ? $str : null;
        }

        if (is_string($value) && trim($value) !== '') {
            return DecimalNormalizer::normalize($value);
        }

        return null;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private function bcRoundScale(string $value): string
    {
        return bcround($value, self::METRIC_SCALE, \RoundingMode::HalfAwayFromZero);
    }

    private function intFromMixed(mixed $value): int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param  array<string, mixed>  $estimate
     * @return numeric-string|null
     */
    private function extractGrandTotalKopeks(array $estimate): ?string
    {
        $totals = is_array($estimate['totals'] ?? null) ? $estimate['totals'] : [];
        $rawTotal = $estimate['total_amount'] ?? null;
        $explicit = is_string($rawTotal) || is_int($rawTotal) || is_float($rawTotal)
            ? (string) $rawTotal
            : null;

        return (new EstimateArithmeticVerifier)->resolveAuthoritativeGrandTotalFromRaw($totals, $explicit);
    }

    /**
     * @param  array<string, mixed>  $estimate
     */
    private function extractTaxRegime(array $estimate): ?string
    {
        $raw = is_array($estimate['passport'] ?? null)
            ? ($estimate['passport']['tax_regime'] ?? $estimate['tax_regime'] ?? null)
            : ($estimate['tax_regime'] ?? null);

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = mb_strtolower(trim($raw));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function formatMetricDecimal(string $value): string
    {
        $norm = DecimalNormalizer::normalize($value) ?? '0';

        return bcround($norm, self::METRIC_SCALE, \RoundingMode::HalfAwayFromZero);
    }

    private function formatDbDecimal(string $value): string
    {
        $norm = DecimalNormalizer::normalize($value) ?? '0';

        return bcround($norm, self::RESULT_DB_SCALE, \RoundingMode::HalfAwayFromZero);
    }
}
