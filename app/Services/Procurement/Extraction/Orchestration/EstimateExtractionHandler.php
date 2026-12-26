<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Services\Procurement\Extraction\Legacy\AttachedWorkRecovery;
use App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget;
use App\Services\Procurement\Extraction\Orchestration\Repair\WindowRepairPlanner;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ValidatedOutputStore;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Tracks\HybridPositionRows;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;

/** One bounded subrange per delivery; only WorkFinalizer accepts chunks or changes state. */
final readonly class EstimateExtractionHandler implements StageHandler
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisGeneration $generation,
        private StructuredTaskValidator $validator,
        private ValidatedOutputStore $outputs,
        private StructuredCallExecutor $executor,
        private AnalysisAssetRecovery $assetRecovery,
        private AnalysisSendPolicy $sendPolicy,
        private AttachedWorkRecovery $legacy,
        private ChunkRepository $chunks,
        private AnalysisRequestRepository $requests,
        private AssembledRepairRepository $repairs,
        private WindowRepairPlanner $planner,
        private ?AnalysisAttemptJournal $journal = null,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if ($input instanceof DocumentExtractionInput) {
            return $this->legacy->execute($input, $execution);
        }
        if (! $input instanceof ExtractionWindowInput) {
            throw new \InvalidArgumentException('Extraction window input required.');
        }
        $progress = $execution->lease()->checkpoint->stageProgress ?? new ExtractionProgress;
        if (! $progress instanceof ExtractionProgress) {
            throw new \InvalidArgumentException('Unknown extraction progress codec.');
        }
        if ($progress->blocked !== null) {
            if (($classified = FailureClassifier::fromUnambiguousProcessReason($progress->blocked->value)) !== null) {
                FailureClassifier::record($classified);
            }

            return new StageBlocked($progress->blocked);
        }
        $isRepair = $progress->repairPayload !== null;
        if ($isRepair && $progress->pendingFallbackChunkJson === null) {
            FailureClassifier::record(EstimatePipelineFailure::ChunkConflict);

            return new StageBlocked(BlockedReason::ChunkConflict);
        }
        try {
            $window = $this->analyses->windowFor($input);
            $snapshot = $window->run->recipe->tasks->task($isRepair ? TaskPurpose::Repair : TaskPurpose::Rows);
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $checkpoint = $progress->checkpoint ?? new ExtractionCheckpoint([$window->range], []);
        if ($checkpoint->pending === []) {
            return new StageSucceeded(new ExtractionCompleted($checkpoint));
        }

        if ($progress->calls >= $window->run->recipe->coverage->maxCallsPerWindow) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }
        $revisionOf = null;
        if ($input->repairKey !== null) {
            $base = $this->chunks->forWindow($window);
            if (count($base) !== 1 || $base[0]->range != $window->range) {
                FailureClassifier::record(EstimatePipelineFailure::ChunkConflict);

                return new StageBlocked(BlockedReason::ChunkConflict);
            }
            $revisionOf = $base[0];
            $payload = $this->repairs->payload($input);
            if ($progress->checkpoint === null && ! $isRepair) {
                return new StagePartial(new ExtractionProgress(
                    repairAttempts: 1,
                    repairPayload: $payload,
                    pendingFallbackChunkJson: $revisionOf->canonicalRows,
                ), new MissingParts(['remaining_window_work']));
            }
            if ($progress->repairAttempts !== 1 || $progress->repairPayload != $payload
                || $progress->pendingFallbackChunkJson !== $revisionOf->canonicalRows
                || $checkpoint->pending != [$window->range]) {
                FailureClassifier::record(EstimatePipelineFailure::ChunkConflict);

                return new StageBlocked(BlockedReason::ChunkConflict);
            }
        }
        $range = $checkpoint->pending[0];
        $key = $window->subrangeKey($range)->hex;
        $ordinal = $isRepair ? $progress->repairAttempts : ($progress->reasks[$key] ?? 0);
        $task = $isRepair ? WindowExtractionTask::forRepair($window, $range) : WindowExtractionTask::for($window, $range);
        if ($task->schema->hash !== $snapshot->schema->hash) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        if (! $isRepair && $progress->checkpoint === null && $range instanceof PositionRange
            && $window->run->source?->positions?->confidence === 'exact'
            && str_starts_with($window->run->source->positions->entry($range->start)->containerKey, 'sheet:')) {
            $local = HybridPositionRows::output($window, $this->requests->hybridEscalation($window->run->id));
            if ($local !== null) {
                $bytes = CanonicalJson::encode($local->toArray());
                if ($this->validator->validate($task, $bytes, 'STOP')->disposition === StructuredDisposition::Accepted) {
                    $batch = ExtractionSemanticValidator::positions($window->run->source->positions, $range, $local->rows);
                    [$next,$accepted] = $batch->project($window, $checkpoint, $local, $this->outputs->put($bytes, $execution));

                    return new StagePartial(new ExtractionProgress(checkpoint: $next, chunks: $accepted, local: true), new MissingParts(['remaining_window_work']));
                }
            }
        }
        $lease = $execution->lease();
        $purpose = TaskPurpose::fromPurpose($task->purpose);
        try {
            if (($asset = $this->assetRecovery->inspect($window->run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['next_declared_provider_operation']));
            }
            $receipt = $isRepair
                ? $this->generation->repairReceipt($window, $range, $ordinal, $task, $execution, $progress->repairPayload ?? [])
                : $this->generation->receipt($window, $range, $ordinal, $task, $execution);
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            $declined = AssembledRepairGuard::declineBeforeSend($input->repairKey, $execution->lease()->checkpoint, $failure);
            if ($declined !== null) {
                return new StageSucceeded($declined);
            }
            if ($isRepair && $input->repairKey === null
                && $failure instanceof OperationDenied
                && in_array($failure->getMessage(), RepairDeclined::REASONS, true)
                && AssembledRepairGuard::hasNoUnresolvedSend($execution->lease()->checkpoint)) {
                $fallbackData = $this->restoreFallbackOutput($progress->pendingFallbackChunkJson);
                $fallbackChunk = $this->proposeChunk($window, $range, 0,
                    new StructuredResult(StructuredDisposition::Accepted, $fallbackData), $execution);
                $acceptedCheckpoint = $this->accept($checkpoint, $fallbackChunk);

                return new StagePartial(
                    new ExtractionProgress(
                        checkpoint: $acceptedCheckpoint,
                        depths: $progress->depths,
                        reasks: $progress->reasks,
                        chunks: [$fallbackChunk],
                        calls: $progress->calls,
                        geminiContinuation: $progress->geminiContinuation,
                        repairAttempts: max(0, $progress->repairAttempts - 1),
                        primaryCostUsd: $progress->primaryCostUsd,
                        cumulativeRepairCostUsd: $progress->cumulativeRepairCostUsd,
                        repairReason: $failure->getMessage(),
                    ),
                    new MissingParts(['remaining_window_work']),
                );
            }
            if ($failure instanceof OperationDenied && ! $isRepair
                && in_array($failure->getMessage(), [OperationDenialCode::ContextLengthExceeded->value, OperationDenialCode::InlinePdfMemoryLimit->value], true)) {
                $split = ExtractionWindowSplitter::split($window, $progress, inlinePdf: $failure->getMessage() === OperationDenialCode::InlinePdfMemoryLimit->value);
                if ($split instanceof BlockedReason) {
                    $classifiedFailure = $failure->getMessage() === OperationDenialCode::InlinePdfMemoryLimit->value
                        ? LlmFailure::InlinePdfMemoryLimit
                        : LlmFailure::ContextLengthExceeded;
                    FailureClassifier::record($classifiedFailure);
                    $this->recordFailureIfAgentHub(
                        runId: $window->run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $purpose->value,
                        failure: $failure,
                        llmContext: $this->safeEffectiveContext($window->run, $lease->workId, $purpose),
                        overrideOutcome: AnalysisAttemptOutcome::Blocked->value,
                        overrideCode: $split->value,
                    );

                    return new StageBlocked($split);
                }

                return new StagePartial($split, new MissingParts(['remaining_window_work']));
            }

            if (! $failure instanceof AgentHubPending && ! $failure instanceof DirectBatchPending) {
                $this->recordFailureIfAgentHub(
                    runId: $window->run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    stage: $lease->stage->value,
                    purpose: $purpose->value,
                    failure: $failure,
                    llmContext: $this->safeEffectiveContext($window->run, $lease->workId, $purpose),
                );
            }

            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);
            $llmContext = $this->safeEffectiveContext($window->run, $lease->workId, $purpose);
            if ($this->shouldRecordSandbox($window->run->id->value, $llmContext)) {
                $this->journal()->recordSafely(
                    analysisRunId: $window->run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    outcome: AnalysisAttemptOutcome::Blocked->value,
                    stage: $lease->stage->value,
                    purpose: $purpose->value,
                    model: $llmContext?->model,
                    effort: is_string($llmContext?->thinking['effort'] ?? null) ? $llmContext->thinking['effort'] : null,
                    provider: $llmContext?->provider,
                    finishedAt: gmdate('c'),
                    errorCode: BlockedReason::InvalidRecipeConfiguration->value,
                    errorSummary: 'Window extraction recipe configuration invalid',
                    event: AnalysisAttemptEvent::StageBlocked->value,
                );
            }

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $result = $this->validatedResponse($task, $receipt, $ordinal);
        $budget = RepairBudget::afterReceipt($this->requests, $window->run->documentVersionId, $progress, $receipt);
        $repairAttempts = $budget->attempts;
        $repairReason = $progress->repairReason;
        $nextRepairPayload = null;
        $nextFallbackJson = null;
        $reasks = $progress->reasks;
        $depths = $progress->depths;
        $blocked = null;
        $chunk = null;
        $chunks = [];
        $partial = null;
        $manifest = $window->run->source?->positions;
        if ($range instanceof PositionRange && $manifest?->confidence === 'exact'
            && $result->disposition === StructuredDisposition::Accepted
            && ($result->data instanceof PageExtractionOutput || $result->data instanceof PageExtractionOutputV2)) {
            $batch = ExtractionSemanticValidator::positions($manifest, $range, $result->data->rows);
            if ($batch->missing !== []) {
                if ($isRepair) {
                    // Неполное исправление не должно вытеснить принятую базовую версию.
                    $result = new StructuredResult(StructuredDisposition::InvalidSemantics);
                } else {
                    $partial = $batch;
                }
            }
        }

        if ($revisionOf !== null && $result->disposition === StructuredDisposition::Accepted
            && ! $this->planner->validRevision($window, $revisionOf->canonicalRows, $result, $progress->repairPayload ?? [], $execution)) {
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        if ($partial !== null && ($result->data instanceof PageExtractionOutput || $result->data instanceof PageExtractionOutputV2)) {
            // Одна квитанция закрывает все принятые отрезки. В pending остаются
            // только пропуски, чтобы добор не повторял оплаченные позиции.
            $artifact = $this->outputs->put(CanonicalJson::encode($result->data->toArray()), $execution);
            [$checkpoint, $chunks] = $partial->project($window, $checkpoint, $result->data, $artifact);
            foreach ($partial->missing as $gap) {
                $depths[$window->subrangeKey($gap)->hex] = $depths[$key] ?? 0;
            }
        } elseif ($result->disposition === StructuredDisposition::Accepted) {
            $data = $result->data ?? throw new \LogicException('Missing accepted extraction output.');
            $decision = $revisionOf === null && count($checkpoint->pending) === 1
                ? $this->planner->evaluate($window, $range, $data, $budget, $execution)
                : null;
            if ($decision !== null && $decision->shouldReask) {
                $repairAttempts++;
                $repairReason = $decision->reason;
                $nextRepairPayload = $decision->repairPayload;
                $nextFallbackJson = CanonicalJson::encode($data->toArray());
            } else {
                $repairReason = $revisionOf !== null || ($isRepair && $decision === null)
                    ? 'repair_succeeded'
                    : ($decision->reason ?? $repairReason);
                $chunk = $this->proposeChunk($window, $range, $revisionOf === null ? 0 : 1, $result, $execution);
            }
        } elseif ($revisionOf !== null) {
            // Отдельный ремонт не заменяет исходный фрагмент при невалидном ответе.
            $checkpoint = $this->accept($checkpoint, $revisionOf);
            $repairReason = 'repair_response_invalid';
        } elseif ($isRepair) {
            $fallbackData = $this->restoreFallbackOutput($progress->pendingFallbackChunkJson);
            $chunk = $this->proposeChunk($window, $range, 0,
                new StructuredResult(StructuredDisposition::Accepted, $fallbackData), $execution);
            $repairReason = 'repair_response_invalid';
        } elseif ($result->disposition === StructuredDisposition::SplitRequired
            || ($window->run->usesPositionPlan() && in_array($result->disposition, [StructuredDisposition::InvalidSchema,
                StructuredDisposition::InvalidSemantics, StructuredDisposition::Incomplete, StructuredDisposition::Unsupported], true))) {
            $split = ExtractionWindowSplitter::split($window, $progress, rejection: $result->disposition);
            if ($split instanceof BlockedReason) {
                $blocked = $split;
            } else {
                $checkpoint = $split->checkpoint ?? throw new \LogicException('Missing split checkpoint.');
                $depths = $split->depths;
                $reasks = $split->reasks;
            }
        } elseif ($ordinal === 0 && in_array($result->disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true)) {
            $reasks[$key] = 1;
        } else {
            $blocked = match ($result->disposition) {
                StructuredDisposition::InvalidSchema => BlockedReason::AiResponseInvalid,
                StructuredDisposition::InvalidSemantics => BlockedReason::SemanticReviewRequired,
                StructuredDisposition::Refusal => BlockedReason::ModelRefusal,
                StructuredDisposition::Incomplete => BlockedReason::ModelResponseIncomplete,
                StructuredDisposition::Unsupported => BlockedReason::UnsupportedProviderOutcome,
            };
        }
        if ($blocked !== null && $this->shouldRecordSandbox($window->run->id->value, $receipt->call->context)) {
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
                analysisRunId: $window->run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                outcome: AnalysisAttemptOutcome::Blocked->value,
                stage: $lease->stage->value,
                purpose: $purpose->value,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                model: $receipt->call->context->model,
                effort: $effort,
                provider: $provider,
                finishedAt: gmdate('c'),
                errorCode: $blocked->value,
                errorSummary: 'Extraction response rejected: disposition='.$result->disposition->value.', errors='.count($result->errors),
                event: AnalysisAttemptEvent::ValidationBlocked->value,
            );
        }
        if ($chunk !== null) {
            $checkpoint = $this->accept($checkpoint, $chunk);
            $chunks[] = $chunk;
        }

        $continuation = $result->disposition === StructuredDisposition::Accepted
            ? $this->generation->continuationForReceipt($window->run, $receipt, $execution->lease()->workId, TaskPurpose::fromPurpose($task->purpose))
            : $progress->geminiContinuation;

        return new StagePartial(
            new ExtractionProgress(
                checkpoint: $checkpoint,
                depths: $depths,
                reasks: $reasks,
                blocked: $blocked,
                chunks: $chunks,
                calls: $window->run->usesPositionPlan() ? $progress->calls + 1 : 0,
                physicalCallId: new ProcessUuid($receipt->call->authorization->physicalCallId),
                receipt: $receipt,
                consumedRange: $range,
                geminiContinuation: $continuation,
                repairAttempts: $repairAttempts,
                primaryCostUsd: $budget->primaryCostUsd ?? '0.00000000',
                cumulativeRepairCostUsd: $budget->cumulativeCostUsd,
                repairReason: $repairReason,
                repairPayload: $nextRepairPayload,
                pendingFallbackChunkJson: $nextFallbackJson,
                consumedRepairTargetIdentity: $progress->repairPayload === null ? null : SectionRepairTarget::payloadTargetIdentity($progress->repairPayload),
            ),
            new MissingParts(['remaining_window_work']),
        );
    }

    /**
     * @param  StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $task
     * @return StructuredResult<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>
     */
    private function validatedResponse(StructuredTask $task, VerifiedReceipt $receipt, int $ordinal): StructuredResult
    {
        $finishReason = 'unknown';
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $finishReason = $response->finishReason;
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException $failure) {
            $decodeFailure = FailureClassifier::describe(LlmFailure::UnsupportedProviderOutcome);
            ProcessLog::deliveryWarning('llm_response_decode_failed', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
                'failure_code' => $decodeFailure['failure_code'],
                'failure_recovery' => $decodeFailure['failure_recovery'],
            ]);
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        if ($result->disposition !== StructuredDisposition::Accepted) {
            $willReask = $ordinal === 0 && in_array($result->disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true);
            $dispositionFailure = LlmFailure::fromStructuredDisposition($result->disposition, $willReask);
            $dispositionMeta = $dispositionFailure !== null ? FailureClassifier::record($dispositionFailure) : null;
            $warningContext = [
                'stage' => 'extraction',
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

        return $result;
    }

    /** @param StructuredResult<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> $result */
    private function proposeChunk(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
        int $revision,
        StructuredResult $result,
        ExecutionContext $execution,
    ): ValidatedChunk {
        $key = $window->subrangeKey($range)->hex;
        $id = ProcessUuid::derived('analysis-chunk:'.$window->run->id->value.':'.$window->windowKey.':'.$window->run->recipe->hash->hex.':'.$key.':'.$revision);
        $data = $result->data ?? throw new \LogicException('Missing accepted extraction output.');
        $artifact = $this->outputs->put(CanonicalJson::encode($data->toArray()), $execution);

        return new ValidatedChunk($id, $window, $range, $revision, $artifact, $result);
    }

    private function accept(ExtractionCheckpoint $checkpoint, ValidatedChunk $chunk): ExtractionCheckpoint
    {
        if (($checkpoint->pending[0] ?? null) != $chunk->range) {
            throw new \LogicException('Accepted chunk is not the first pending range.');
        }

        return new ExtractionCheckpoint(
            array_slice($checkpoint->pending, 1),
            [...$checkpoint->acceptedChunks, new ChunkReference($chunk->id, $chunk->outputHash)],
            $checkpoint->splitCount,
        );
    }

    private function restoreFallbackOutput(string $json): PageExtractionOutput|PageExtractionOutputV2|ExtractionOutput|ExtractionOutputV2
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid fallback chunk payload.');
        }
        $isV2 = array_key_exists('estimate_number', $decoded) || array_key_exists('passport', $decoded);

        return match (true) {
            isset($decoded['covered_pages']) && $isV2 => PageExtractionOutputV2::from($decoded),
            isset($decoded['covered_pages']) => PageExtractionOutput::from($decoded),
            $isV2 => ExtractionOutputV2::from($decoded),
            default => ExtractionOutput::from($decoded),
        };
    }

    private function journal(): AnalysisAttemptJournal
    {
        return $this->journal ?? app(AnalysisAttemptJournal::class);
    }

    private function safeEffectiveContext(
        AnalysisRunSnapshot $run,
        WorkId $workId,
        TaskPurpose $purpose,
    ): ?PinnedLlmContext {
        try {
            return $this->requests->effectiveContext($run, $workId, $purpose);
        } catch (\Throwable) {
            return null;
        }
    }

    private function shouldRecordSandbox(string $runId, ?PinnedLlmContext $context): bool
    {
        return $this->journal()->hasSandbox($runId) || $context?->provider === BuiltinProvider::AgentHub->value;
    }

    private function recordFailureIfAgentHub(
        string $runId,
        string $workId,
        string $attemptId,
        string $stage,
        string $purpose,
        AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure,
        ?PinnedLlmContext $llmContext,
        ?string $overrideOutcome = null,
        ?string $overrideCode = null,
    ): void {
        if (! $this->shouldRecordSandbox($runId, $llmContext) || $this->journal()->hasRecordedFailure($runId, $attemptId)) {
            return;
        }
        $desc = AnalysisSendPolicy::describeFailure($failure);
        $effort = $llmContext !== null && is_string($llmContext->thinking['effort'] ?? null)
            ? $llmContext->thinking['effort']
            : null;
        $remoteProvider = $llmContext !== null && is_string($llmContext->options['remote_provider'] ?? null)
            ? $llmContext->options['remote_provider']
            : null;
        $provider = $llmContext === null ? null : ($remoteProvider !== null && $remoteProvider !== $llmContext->provider
            ? $llmContext->provider.'/'.$remoteProvider
            : $llmContext->provider);

        $this->journal()->recordSafely(
            analysisRunId: $runId,
            workId: $workId,
            attemptId: $attemptId,
            outcome: $overrideOutcome ?? $desc['outcome'],
            stage: $stage,
            purpose: $purpose,
            model: $llmContext?->model,
            effort: $effort,
            provider: $provider,
            finishedAt: gmdate('c'),
            errorCode: $overrideCode ?? $desc['error_code'],
            errorSummary: $desc['error_summary'],
            event: AnalysisAttemptEvent::StageFailure->value,
        );
    }
}
