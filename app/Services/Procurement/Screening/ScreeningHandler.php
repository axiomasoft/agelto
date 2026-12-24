<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningCompleted;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionEstimateBatch;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\EscalationTargetSelector;
use App\Services\Procurement\Extraction\Pipeline\DiscoveryStep;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;

/** One bounded operation; acceptance and every state change belong to WorkFinalizer. */
final readonly class ScreeningHandler implements StageHandler
{
    public function __construct(private AnalysisRepository $analyses, private AnalysisGeneration $generation,
        private ScreeningContract $contract, private StructuredTaskValidator $validator, private ProcessClock $clock,
        private StructuredCallExecutor $executor, private AnalysisAssetRecovery $assetRecovery, private AnalysisSendPolicy $sendPolicy, private DiscoveryStep $discovery, private ScreeningPolicy $policy, private AnalysisRepresentation $representation,
        private ?NativeEstimateTrack $nativeTrack = null,
        private ?HybridExcelTrack $hybridTrack = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
        private ?AnalysisAttemptJournal $journal = null,
        private ?EscalationTargetSelector $escalationSelector = null,
        private DocumentActionRepository $documentActions = new DocumentActionRepository,
        private AnalysisCatalogRepository $catalog = new AnalysisCatalogRepository,
    ) {}

    /**
     * Единая оценка допуска, идентичная вердикту `ScreeningFinalizer` (включая все 9 границ ТЗ).
     *
     * @return array{decision: ScreeningDecision, reason_code: ?string, note_suffix: ?string}
     */
    public function evaluateDecision(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        ?bool $routeAvailableOverride = null,
    ): array {
        $metricsRow = $this->inputs->routingMetrics($run->representationId);
        $metrics = PrepareRoutingMetrics::fromRepresentationRow($metricsRow);
        $version = $this->documentActions->versionWithDocument($run->documentVersionId);
        $document = $version?->document;

        $evaluated = $this->policy->evaluateForRun(
            run: $run,
            result: $result,
            procurementId: $document?->procurement_id !== null ? (int) $document->procurement_id : null,
            documentId: $document !== null ? (int) $document->id : null,
            metrics: $metrics,
            representationSizeBytes: $metricsRow?->nullableInt('size_bytes'),
            catalog: $this->catalog,
            routeAvailableOverride: $routeAvailableOverride,
        );

        return [
            'decision' => $evaluated['decision'],
            'reason_code' => $evaluated['reason_code'],
            'note_suffix' => $evaluated['note_suffix'],
        ];
    }

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof ScreeningInput) {
            throw new \InvalidArgumentException('Screening input required.');
        }
        try {
            $run = $this->analyses->forScreening($input);
            $snapshot = $run->recipe->tasks->task(TaskPurpose::Screening);
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        if ($run->source === null && in_array($run->recipe->analyzerVersion, ['estimate-pages/1', AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER, AnalysisRecipe::POSITION_ANALYZER], true)) {
            try {
                $execution->tick();
                $row = $this->inputs->textCoverage($run->representationId);
                if ($row === null || $row->int('version') !== 1) {
                    FailureClassifier::record(EstimatePipelineFailure::ExtractionIncomplete);

                    return new StageBlocked(BlockedReason::ExtractionIncomplete);
                }
                $source = $this->representation->source($this->representation->text($run, $execution), $run->representationHash, $row->string('coverage'),
                    $run->usesPositionPlan() ? $this->inputs->extractionMetadata($run->representationId) : null);

                return new StagePartial(new ScreeningProgress(preparedSource: $source), new MissingParts(['source_manifest_committed']));
            } catch (DependencyUnavailable) {
                return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
            } catch (\InvalidArgumentException|OperationDenied|PublicationBlocked) {
                FailureClassifier::record(EstimatePipelineFailure::ExtractionIncomplete);

                return new StageBlocked(BlockedReason::ExtractionIncomplete);
            }
        }
        $progress = $execution->lease()->checkpoint->stageProgress ?? new ScreeningProgress;
        if (! $progress instanceof ScreeningProgress) {
            throw new \InvalidArgumentException('Unknown screening progress codec.');
        }
        if ($progress->blocked !== null) {
            if (($classified = FailureClassifier::fromUnambiguousProcessReason($progress->blocked->value)) !== null) {
                FailureClassifier::record($classified);
            }

            return new StageBlocked($progress->blocked);
        }
        if ($progress->result !== null) {
            if (! $progress->deterministicNative
                && ! $progress->secondOpinionAttempted
                && ! $progress->hybridExcelCompleted
                && $this->policy->requiresSecondOpinion($progress->result, $run->recipe->screening)) {
                $secondOpinionOutcome = $this->tryExecuteSecondOpinion($run, $snapshot, $progress, $execution);
                if ($secondOpinionOutcome !== null) {
                    return $secondOpinionOutcome;
                }
            }
            if ($progress->hybridExcelCompleted) {
                return new StageSucceeded(new ScreeningCompleted(
                    runId: $run->id,
                    sourceWorkId: $execution->lease()->workId,
                    result: $progress->result,
                    deterministicNative: false,
                    hybridExcel: true,
                ));
            }
            $evaluatedDecision = $this->evaluateDecision($run, $progress->result)['decision'];
            if (! $progress->deterministicNative
                && $this->policy->pipeline($progress->result->document_type)?->usesWindowPlan()
                && $evaluatedDecision->disposition === ScreeningDisposition::Extract) {
                if ($progress->result->document_type === AiDocumentType::Estimate && $run->runRole === AnalysisRunRole::Default
                    && config()->boolean('intel.ir.enabled') && config()->boolean('intel.ir.region_dispatch')
                    && app(RegionEstimateBatch::class)->available($run) !== null) {
                    return new StageSucceeded(new ScreeningCompleted($run->id, $execution->lease()->workId, $progress->result, false));
                }
                if (! $progress->hybridExcelEscalated) {
                    $hybridTrack = $this->hybridTrack ?? new HybridExcelTrack(
                        representation: $this->representation,
                        generation: $this->generation,
                        executor: $this->executor,
                        validator: $this->validator,
                        assetRecovery: $this->assetRecovery,
                        sendPolicy: $this->sendPolicy,
                        requests: app(AnalysisRequestRepository::class),
                    );
                    if ($hybridTrack->isEligibleForRun($run, $progress->result)) {
                        return $hybridTrack->executeColumnMapperStep($run, $progress, $execution);
                    }
                }
                // Для принятой раскладки ColumnMapper границы листов уже известны.
                // Discovery по техническим страницам не должен склеить соседние сметы.
                $mappedSheets = $progress->hybridExcelEscalated && $run->source?->positions?->confidence === 'exact'
                    && str_starts_with($run->source->positions->entries[0]->containerKey ?? '', 'sheet:');
                if (! $mappedSheets && $run->source !== null && ($progress->discovery === null || $progress->discovery->pending !== [])) {
                    return $this->discovery->execute($run, $progress, $execution);
                }
            }

            return new StageSucceeded(new ScreeningCompleted($run->id, $execution->lease()->workId, $progress->result, $progress->deterministicNative));
        }
        $task = $this->contract->taskForSnapshot($snapshot);
        if ($task === null) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $hasPendingProviderOp = $execution->lease()->checkpoint?->providerRecoveryPlan instanceof ProviderRecoveryPlan
            || $this->hasActiveProviderRequest($execution->lease()->workId);
        $supportsNativeResultType = in_array($task->responseType, [ScreeningOutputV2::class, ScreeningResult::class], true);
        $nativeTrack = $this->nativeTrack ?? new NativeEstimateTrack($this->representation);
        if (! $hasPendingProviderOp && $supportsNativeResultType && $nativeTrack->supports($run)) {
            try {
                $syntheticV2 = $nativeTrack->buildSyntheticScreening($run, $execution);
                $synthetic = match ($task->responseType) {
                    ScreeningOutputV2::class => $syntheticV2,
                    ScreeningResult::class => $syntheticV2->toScreeningResult(),
                };

                return new StagePartial(
                    new ScreeningProgress(result: $synthetic, deterministicNative: true),
                    new MissingParts(['screening_finalization']),
                );
            } catch (NativeParseException $exception) {
                $nativeFailure = FailureClassifier::describe($exception->failure());
                ProcessLog::deliveryWarning('native_parser_fallback', [
                    'stage' => 'screening',
                    'analysis_run_id' => $run->id->value,
                    'document_version_id' => $run->documentVersionId,
                    'reason_code' => $exception->reasonCode,
                    'message' => $exception->getMessage(),
                    'failure_code' => $nativeFailure['failure_code'],
                    'failure_recovery' => $nativeFailure['failure_recovery'],
                ]);
            } catch (DependencyUnavailable) {
                return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
            }
        }
        $lease = $execution->lease();
        try {
            if (($asset = $this->assetRecovery->inspect($run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['next_declared_provider_operation']));
            }
            $receipt = $this->generation->screeningReceipt($run, $progress->reaskOrdinal, $task, $execution);
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if (! $failure instanceof AgentHubPending && ! $failure instanceof DirectBatchPending) {
                $llmContext = $this->safeEffectiveContext($run, $lease->workId);
                if (($this->journal()->hasSandbox($run->id->value) || $llmContext?->provider === BuiltinProvider::AgentHub->value)
                    && ! $this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                    $desc = AnalysisSendPolicy::describeFailure($failure);
                    $this->journal()->recordSafely(
                        analysisRunId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        outcome: $desc['outcome'],
                        stage: $lease->stage->value,
                        purpose: TaskPurpose::Screening->value,
                        model: $llmContext?->model,
                        effort: is_string($llmContext?->thinking['effort'] ?? null) ? $llmContext->thinking['effort'] : null,
                        provider: $llmContext?->provider,
                        finishedAt: gmdate('c'),
                        errorCode: $desc['error_code'],
                        errorSummary: $desc['error_summary'],
                        event: AnalysisAttemptEvent::StageFailure->value,
                    );
                }
            }

            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (DependencyUnavailable) {
            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $finishReason = 'unknown';
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $finishReason = $response->finishReason;
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException $failure) {
            $decodeFailure = FailureClassifier::describe(LlmFailure::UnsupportedProviderOutcome);
            ProcessLog::deliveryWarning('llm_response_decode_failed', [
                'stage' => 'screening',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
                'failure_code' => $decodeFailure['failure_code'],
                'failure_recovery' => $decodeFailure['failure_recovery'],
            ]);
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        $ordinal = $progress->reaskOrdinal;
        $reask = in_array($result->disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true) && $ordinal === 0;
        if ($result->disposition !== StructuredDisposition::Accepted) {
            $dispositionFailure = LlmFailure::fromStructuredDisposition($result->disposition, $reask);
            $dispositionMeta = $dispositionFailure !== null ? FailureClassifier::record($dispositionFailure) : null;
            $warningContext = [
                'stage' => 'screening',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'disposition' => $result->disposition->value,
                'finish_reason' => $finishReason,
                'reask_ordinal' => $ordinal,
                'error_count' => count($result->errors),
            ];
            if ($dispositionMeta !== null) {
                $warningContext['failure_code'] = $dispositionMeta['failure_code'];
                $warningContext['failure_recovery'] = $dispositionMeta['failure_recovery'];
            }
            ProcessLog::deliveryWarning('llm_validation_rejected', $warningContext);
        }
        $blocked = match ($result->disposition) {
            StructuredDisposition::Accepted => null,
            StructuredDisposition::InvalidSchema => $ordinal === 0 ? null : BlockedReason::AiResponseInvalid,
            StructuredDisposition::InvalidSemantics => $ordinal === 0 ? null : BlockedReason::SemanticReviewRequired,
            StructuredDisposition::Refusal => BlockedReason::ModelRefusal,
            StructuredDisposition::Incomplete => BlockedReason::ModelResponseIncomplete,
            StructuredDisposition::Unsupported => BlockedReason::UnsupportedProviderOutcome,
            StructuredDisposition::SplitRequired => BlockedReason::ModelResponseIncomplete,
        };
        if ($blocked !== null && ($this->journal()->hasSandbox($run->id->value) || $receipt->call->context->provider === BuiltinProvider::AgentHub->value)) {
            $effort = is_string($receipt->call->context->thinking['effort'] ?? null)
                ? $receipt->call->context->thinking['effort']
                : null;
            $remoteProvider = is_string($receipt->call->context->options['remote_provider'] ?? null)
                ? $receipt->call->context->options['remote_provider']
                : null;
            $provider = $remoteProvider !== null && $remoteProvider !== $receipt->call->context->provider
                ? $receipt->call->context->provider.'/'.$remoteProvider
                : $receipt->call->context->provider;
            $this->journal()->recordSafely(
                analysisRunId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                outcome: AnalysisAttemptOutcome::Blocked->value,
                stage: $lease->stage->value,
                purpose: TaskPurpose::Screening->value,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                model: $receipt->call->context->model,
                effort: $effort,
                provider: $provider,
                finishedAt: gmdate('c'),
                errorCode: $blocked->value,
                errorSummary: 'Screening response rejected: disposition='.$result->disposition->value.', errors='.count($result->errors),
                event: AnalysisAttemptEvent::ValidationBlocked->value,
            );
        }
        $screening = ($result->data instanceof ScreeningOutputV2
            || $result->data instanceof ScreeningResult
            || $result->data instanceof LegacyScreeningResult
            || $result->data instanceof LegacyOptionalFieldsScreeningResult)
            ? $result->data
            : null;

        return new StagePartial(new ScreeningProgress($reask ? 1 : $ordinal, $screening, $blocked,
            new ProcessUuid($receipt->call->authorization->physicalCallId), $receipt), new MissingParts(['screening_finalization']));
    }

    private function hasActiveProviderRequest(WorkId $workId): bool
    {
        return $this->inputs->hasActiveRequest($workId->value->value);
    }

    private function journal(): AnalysisAttemptJournal
    {
        return $this->journal ?? app(AnalysisAttemptJournal::class);
    }

    private function safeEffectiveContext(AnalysisRunSnapshot $run, WorkId $workId): ?PinnedLlmContext
    {
        try {
            return app(AnalysisRequestRepository::class)->effectiveContext($run, $workId, TaskPurpose::Screening);
        } catch (\Throwable) {
            return null;
        }
    }

    private function tryExecuteSecondOpinion(
        AnalysisRunSnapshot $run,
        TaskSnapshot $snapshot,
        ScreeningProgress $progress,
        ExecutionContext $execution,
    ): ?StageOutcome {
        $primary = $progress->result;
        if ($primary === null) {
            return null;
        }

        $task = $this->contract->taskForSnapshot($snapshot);
        if ($task === null) {
            return null;
        }

        $lease = $execution->lease();
        $requests = app(AnalysisRequestRepository::class);
        $secondContext = $requests->workEscalatedContext($lease->workId, FailoverScope::ScreeningSecondOpinion->value);
        if ($secondContext === null) {
            $primaryContext = $this->safeEffectiveContext($run, $lease->workId) ?? $run->recipe->llm;
            $secondContext = ($this->escalationSelector ?? new EscalationTargetSelector)->resolveScreeningSecondOpinion(
                primary: $primaryContext,
                screening: $primary,
                metrics: null,
                documentVersionId: $run->documentVersionId,
            );
            if ($secondContext === null) {
                return null;
            }
            if (! $requests->authorizeSecondOpinion($run->id, 'screening', $lease->workId->value->value)) {
                return null;
            }
            $requests->storeWorkEscalatedContext($lease->workId, FailoverScope::ScreeningSecondOpinion->value, $secondContext);
        }

        $primarySummary = [
            'document_type' => $primary->document_type->value,
            'confidence' => $primary->confidence,
            'estimate_cardinality' => $primary->estimate_cardinality->value,
            'summary' => $primary->summary,
        ];

        try {
            $secondReceipt = $this->generation->screeningSecondOpinionReceipt($run, $task, $execution, $primarySummary);
        } catch (AgentHubPending|DirectBatchPending $pending) {
            return $this->sendPolicy->fromFailure($pending, $progress);
        } catch (AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            $fallback = $this->sendPolicy->fromFailure($failure, $progress);
            if (! $fallback instanceof StageBlocked || $requests->active($lease->workId) !== null) {
                return $fallback;
            }

            return new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: $progress->reaskOrdinal,
                    result: $primary,
                    discovery: $progress->discovery,
                    consumedPurpose: TaskPurpose::Screening,
                    secondOpinionAttempted: true,
                    secondOpinionAvailable: false,
                    secondOpinionSummary: [
                        'status' => 'failed',
                        'second_model' => $secondContext->model,
                        'error' => $failure->getMessage(),
                    ],
                    escalationBranchReason: 'second_opinion_failed',
                ),
                new MissingParts(['screening_finalization']),
            );
        } catch (DependencyUnavailable) {
            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (\InvalidArgumentException) {
            return new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: $progress->reaskOrdinal,
                    result: $primary,
                    discovery: $progress->discovery,
                    consumedPurpose: TaskPurpose::Screening,
                    secondOpinionAttempted: true,
                    secondOpinionAvailable: false,
                    secondOpinionSummary: [
                        'status' => 'failed',
                        'second_model' => $secondContext->model,
                        'error' => 'invalid_recipe_configuration',
                    ],
                    escalationBranchReason: 'second_opinion_failed',
                ),
                new MissingParts(['screening_finalization']),
            );
        }

        $primaryModel = ($this->safeEffectiveContext($run, $lease->workId) ?? $run->recipe->llm)->model;
        $secondModel = $secondReceipt->call->context->model;

        try {
            $decoded = $this->executor->decodeGeneration($secondReceipt);
            $validated = $this->validator->validate($task, $decoded->modelJson, $decoded->finishReason, unexpectedContent: $decoded->unexpectedContent);
        } catch (\JsonException) {
            $validated = new StructuredResult(StructuredDisposition::Unsupported);
        }

        if ($validated->disposition !== StructuredDisposition::Accepted
            || ! ($validated->data instanceof ScreeningOutputV2
                || $validated->data instanceof ScreeningResult
                || $validated->data instanceof LegacyScreeningResult
                || $validated->data instanceof LegacyOptionalFieldsScreeningResult)) {
            return new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: $progress->reaskOrdinal,
                    result: $primary,
                    physicalCallId: new ProcessUuid($secondReceipt->call->authorization->physicalCallId),
                    receipt: $secondReceipt,
                    discovery: $progress->discovery,
                    consumedPurpose: TaskPurpose::Screening,
                    secondOpinionAttempted: true,
                    secondOpinionCall: true,
                    secondOpinionAvailable: true,
                    secondOpinionSummary: [
                        'status' => 'invalid_response',
                        'primary_model' => $primaryModel,
                        'second_model' => $secondModel,
                        'disposition' => $validated->disposition->value,
                    ],
                    escalationBranchReason: 'second_opinion_failed',
                ),
                new MissingParts(['screening_finalization']),
            );
        }

        $reconciled = (new ScreeningSecondOpinionReconciler)->reconcile(
            primary: $primary,
            secondOpinion: $validated->data,
            policySnapshot: $run->recipe->screening,
            policy: $this->policy,
        );

        return new StagePartial(
            new ScreeningProgress(
                reaskOrdinal: $progress->reaskOrdinal,
                result: $reconciled['result'],
                physicalCallId: new ProcessUuid($secondReceipt->call->authorization->physicalCallId),
                receipt: $secondReceipt,
                discovery: $progress->discovery,
                consumedPurpose: TaskPurpose::Screening,
                secondOpinionAttempted: true,
                secondOpinionCall: true,
                secondOpinionAvailable: true,
                secondOpinionSummary: [
                    'status' => $reconciled['outcome'],
                    'primary_model' => $primaryModel,
                    'second_model' => $secondModel,
                    'primary_type' => $primary->document_type->value,
                    'primary_confidence' => $primary->confidence,
                    'second_type' => $validated->data->document_type->value,
                    'second_confidence' => $validated->data->confidence,
                    'agreed' => $reconciled['agreed'],
                ],
                escalationBranchReason: $reconciled['branch_reason'],
            ),
            new MissingParts(['screening_finalization']),
        );
    }
}
