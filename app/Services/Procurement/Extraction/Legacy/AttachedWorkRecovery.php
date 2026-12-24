<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Legacy;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\Execution\UploadEscalationMode;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentRead;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Provider\LegacyAttachmentTransport;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Extraction\Verification\SecondOpinionExtractionReconciler;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Json\StringKeyMap;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\OperationDenied;

/** Дочитывает DocumentExtractionInput, сохранённый до перехода на единый план. */
final readonly class AttachedWorkRecovery implements StageHandler
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AgentHubAsyncGeneration $async,
        private LegacyAttachmentTransport $transport,
        private AgentHubWireCodec $codec,
        private AttachedEstimateContract $contract,
        private AnalysisSendPolicy $sendPolicy,
        private AnalysisRequestRepository $requests,
        private VerificationContextBuilder $contextBuilder,
        private AnalysisInputRepository $inputs,
        private AnalysisAttemptJournal $journal,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DocumentExtractionInput) {
            throw new \InvalidArgumentException('Document extraction input required.');
        }
        $progress = new ExtractionProgress;
        $lease = $execution->lease();
        $run = null;
        $requests = null;
        $llmContext = null;
        $sourceHash = null;
        $saved = $lease->checkpoint?->stageProgress;
        $workScope = match (true) {
            $saved instanceof AttachedDocumentUpload && $saved->escalationMode === UploadEscalationMode::SecondOpinion->value => FailoverScope::ExtractionSecondOpinion->value,
            $saved instanceof AttachedDocumentUpload && $saved->escalationMode === UploadEscalationMode::RepairEscalated->value => FailoverScope::ExtractionRepair->value,
            default => null,
        };
        $purpose = match (true) {
            $workScope === FailoverScope::ExtractionSecondOpinion->value => EscalatedPurpose::ExtractionSecondOpinion->value,
            $input->repairKey !== null || ($saved instanceof AttachedDocumentUpload && $saved->reaskCount > 0) => TaskPurpose::Repair->value,
            default => TaskPurpose::AttachedFull->value,
        };
        $this->journal->clearAttemptFailureFlag($input->analysisRunId->value, $lease->attemptId->value);
        try {
            $run = $this->analyses->getRun($input->analysisRunId);
            $requests = $this->requests;
            $llmContext = $requests->effectiveContext($run, $lease->workId, $workScope);
            $effectiveMode = $requests->effectiveInputMode($run, $lease->workId);
            // Старый рецепт проверяем вместе с контекстом, чтобы блокировка попала в телеметрию.
            if (! $run->recipe->supportsLegacyAttachment()
                || $run->recipe->hash != $input->recipeHash || $effectiveMode !== AnalysisInputMode::AttachedDocumentDialogue
                || $llmContext->provider !== BuiltinProvider::AgentHub->value) {
                FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);
                if ($llmContext->provider === BuiltinProvider::AgentHub->value || $this->journal->hasSandbox($run->id->value)) {
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $purpose,
                        outcome: AnalysisAttemptOutcome::Blocked->value,
                        llmContext: $llmContext,
                        errorCode: BlockedReason::InvalidRecipeConfiguration->value,
                        errorSummary: 'Attached document extraction recipe/provider configuration invalid',
                        failoverHop: $requests->failoverState($lease->workId, $workScope)['hop_count'] ?? 0,
                        event: AnalysisAttemptEvent::StageBlocked->value,
                    );
                }

                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            $options = $llmContext->options;
            $schemaJson = $options['attached_schema'] ?? null;
            $system = $options['attached_system'] ?? null;
            $user = $options['attached_user'] ?? null;
            if (! is_string($schemaJson) || ! is_string($system) || ! is_string($user)) {
                FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);
                $this->recordHandlerEvent(
                    runId: $run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    stage: $lease->stage->value,
                    purpose: $purpose,
                    outcome: AnalysisAttemptOutcome::Blocked->value,
                    llmContext: $llmContext,
                    errorCode: BlockedReason::InvalidRecipeConfiguration->value,
                    errorSummary: 'Missing attached_schema/attached_system/attached_user in pinned context',
                    failoverHop: $requests->failoverState($lease->workId, $workScope)['hop_count'] ?? 0,
                    event: AnalysisAttemptEvent::StageBlocked->value,
                );

                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            if ($input->sliceIndex !== null) {
                $user .= $this->sliceOffsetPromptNote($input);
            }
            $schema = new CanonicalSchema(CanonicalJson::decodeObject($schemaJson));
            $blob = $this->source($run->documentVersionId);
            $sourceHash = new ContentHash($blob->string('blob_hash'));
            $repair = $input->repairKey === null ? null : (new AssembledRepairRepository)->payload($input);
            if ($saved instanceof AttachedDocumentUpload) {
                if ($saved->sourceHash != $sourceHash
                    || ($repair !== null && ($saved->reaskCount !== 1 || $saved->pendingRepairPayload != $repair))
                    || ($input->sliceIndex !== null && ($saved->sliceIndex !== $input->sliceIndex
                        || $saved->targetStartPage !== $input->targetStartPage
                        || $saved->targetEndPage !== $input->targetEndPage
                        || $saved->contextLeadPages !== $input->contextLeadPages
                        || $saved->sliceStartPage !== $input->sliceStartPage
                        || $saved->sliceEndPage !== $input->sliceEndPage
                        || $saved->estimateOrdinal !== $input->estimateOrdinal))) {
                    throw new \InvalidArgumentException('Attached document checkpoint source drift.');
                }
                $progress = $saved;
            }
            $receipt = $this->async->resume($run, $execution, $lease->inputHash, scope: $workScope);
            if ($receipt === null) {
                $hub = $this->async->connection($run, $lease->workId, $workScope);
                $this->async->requireBudget($hub);
                $this->async->assertAccountEligible($llmContext);
                $extension = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
                $filename = $input->sliceIndex === null
                    ? ($extension === '' ? 'document' : 'document.'.$extension)
                    : ('document_slice_'.$input->sliceIndex.($extension === '' ? '.pdf' : '.'.$extension));
                $fileId = $progress instanceof AttachedDocumentUpload ? $progress->fileId->value : $this->async->uploadedFile($execution);
                $uploadBytes = $progress instanceof AttachedDocumentUpload && $progress->sliceBytes !== null
                    ? $progress->sliceBytes : $blob->int('size_bytes');
                $uploadHashHex = $progress instanceof AttachedDocumentUpload && $progress->uploadedHash !== null
                    ? $progress->uploadedHash->hex : $blob->string('blob_hash');
                if ($fileId === null || ($repair !== null && ! $progress instanceof AttachedDocumentUpload)) {
                    if ($input->sliceIndex === null) {
                        $fileId = $this->transport->upload($blob, $hub, $execution, $run, $filename);
                        $progress = new AttachedDocumentUpload(
                            fileId: new ProcessUuid($fileId),
                            sourceHash: $sourceHash,
                            reaskCount: $repair === null ? 0 : 1,
                            pendingRepairPayload: $repair,
                        );
                    } else {
                        [$fileId, $uploadBytes, $uploadHashHex] = $this->transport->uploadSlice($input, $blob, $hub, $execution, $run, $filename);
                        $progress = new AttachedDocumentUpload(
                            fileId: new ProcessUuid($fileId),
                            sourceHash: $sourceHash,
                            sliceIndex: $input->sliceIndex,
                            targetStartPage: $input->targetStartPage,
                            targetEndPage: $input->targetEndPage,
                            sliceStartPage: $input->sliceStartPage,
                            sliceEndPage: $input->sliceEndPage,
                            contextLeadPages: $input->contextLeadPages,
                            sliceBytes: $uploadBytes,
                            uploadedHash: new ContentHash($uploadHashHex),
                            estimateOrdinal: $input->estimateOrdinal,
                            reaskCount: $repair === null ? 0 : 1,
                            pendingCanonicalJson: $repair === null ? null : app(AnalysisDocumentResultRepository::class)->originalSlice($input),
                            pendingRepairPayload: $repair,
                        );
                    }
                    $execution->checkpoint($progress);
                }
                $extraAttachments = [];
                $extraAttachmentDigests = [];
                $referenceAttachment = $this->transport->maybeUploadReferenceBundle($input, $blob, $hub, $execution, $run, $llmContext);
                if ($referenceAttachment !== null) {
                    [$refFileId, $refFilename, $refBytes, $refSha256] = $referenceAttachment;
                    $extraAttachments[] = ['file_id' => $refFileId, 'role' => 'reference'];
                    $extraAttachmentDigests[] = [$refFilename, $refBytes, $refSha256];
                }
                $this->transport->submit(
                    $run,
                    $execution,
                    $llmContext,
                    $schema,
                    $blob,
                    $filename,
                    $fileId,
                    $system,
                    $user,
                    $progress,
                    $uploadBytes,
                    $uploadHashHex,
                    $extraAttachments,
                    $extraAttachmentDigests,
                    $workScope,
                );
            }
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            $declined = AssembledRepairGuard::declineBeforeSend($input->repairKey, $execution->lease()->checkpoint, $failure);
            if ($declined !== null) {
                return new StageSucceeded($declined);
            }
            $isPendingSecondOpinion = $progress instanceof AttachedDocumentUpload && $progress->escalationMode === UploadEscalationMode::SecondOpinion->value;
            $isNonDeferredFailure = $failure instanceof OperationDenied
                && (in_array($failure->getMessage(), RepairDeclined::REASONS, true)
                    || ($isPendingSecondOpinion && ! ($this->sendPolicy->fromFailure($failure, $progress) instanceof StageDeferred)));
            if ($input->repairKey === null && $input->sliceIndex === null
                && $progress instanceof AttachedDocumentUpload
                && $progress->reaskCount > 0
                && $progress->pendingCanonicalJson !== null
                && $progress->previousJobId !== null
                && $isNonDeferredFailure
                && AssembledRepairGuard::hasNoUnresolvedSend($execution->lease()->checkpoint)) {
                $primaryCallId = $requests->completedCallIdForRemoteJob($run->id, $lease->workId, $progress->previousJobId);
                if ($primaryCallId !== null) {
                    $attempts = max(0, $progress->reaskCount - 1);
                    $reason = $failure->getMessage();
                    $requests->recordRunRepairState($run->id, $attempts, $reason);

                    return new StageSucceeded(new DocumentExtractionCompleted(
                        physicalCallId: new ProcessUuid($primaryCallId),
                        remoteJobId: new ProcessUuid($progress->previousJobId),
                        sourceHash: $sourceHash,
                        outputHash: new ContentHash(hash('sha256', $progress->pendingCanonicalJson)),
                        canonicalJson: $progress->pendingCanonicalJson,
                        reaskAttempts: $attempts,
                        reaskReason: $reason,
                        cumulativeReaskCostUsd: $progress->cumulativeReaskCostUsd,
                        needsReview: $isPendingSecondOpinion ? true : null,
                        branchReason: $isPendingSecondOpinion ? 'second_opinion_failed' : null,
                        secondOpinion: $isPendingSecondOpinion ? ['status' => 'failed', 'error' => $reason, 'second_model' => $llmContext->model] : null,
                    ));
                }
            }

            if (! $failure instanceof AgentHubPending && ! $failure instanceof DirectBatchPending) {
                $this->recordSubmissionFailure($run, $requests, $llmContext, $lease, $purpose, $failure);
            }

            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (\InvalidArgumentException|\JsonException $failure) {
            $classified = FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);
            ProcessLog::deliveryWarning('attached_extraction_recipe_invalid', [
                'stage' => 'extraction',
                'exception' => $failure::class,
                'failure_code' => $classified['failure_code'],
                'failure_recovery' => $classified['failure_recovery'],
            ]);
            $this->recordSubmissionFailure($run, $requests, $llmContext, $lease, $purpose, $failure);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $currentReaskCount = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
        $budget = RepairBudget::afterReceipt($requests, $run->documentVersionId, $progress, $receipt);

        $pendingCanonicalJson = $progress instanceof AttachedDocumentUpload && $currentReaskCount > 0
            ? $progress->pendingCanonicalJson
            : null;
        $pendingRepairPayload = $progress instanceof AttachedDocumentUpload && is_array($progress->pendingRepairPayload)
            ? StringKeyMap::from($progress->pendingRepairPayload)
            : null;

        $reconciledSecondOpinion = null;
        $isSecondOpinionRun = $progress instanceof AttachedDocumentUpload && $progress->escalationMode === UploadEscalationMode::SecondOpinion->value;
        $primaryCallId = $isSecondOpinionRun && $progress->previousJobId !== null
            ? $requests->completedCallIdForRemoteJob($run->id, $lease->workId, $progress->previousJobId)
            : null;
        $reconciler = new SecondOpinionExtractionReconciler;
        $contextBuilder = $this->contextBuilder;
        $analysisTrack = $this->inputs->analysisTrack($run->id->value);

        $jobId = null;
        try {
            $remote = $this->codec->remoteReceipt($receipt);
            $jobId = $remote['job_id'] ?? null;
            if (! is_string($jobId)) {
                throw new \JsonException('Missing AgentHub job ID.');
            }
            if (AgentHubDocumentRead::required($receipt->call->context)) {
                // Settlement is already durable. Reject before parsing or reusing a pending repair.
                $documentId = $this->async->documentIdForReceipt($receipt);
                $referenceFileId = $this->async->referenceFileIdForReceipt($receipt);
                $reason = $progress instanceof AttachedDocumentUpload && $documentId !== $progress->fileId->value
                    ? 'document_id_mismatch'
                    : AgentHubDocumentRead::rejectionFromReceipt($documentId, $remote, $referenceFileId);
                if ($reason !== null) {
                    $this->async->consumeSettledLinkage($execution, $receipt);
                    $classified = FailureClassifier::record(LlmFailure::AiResponseInvalid);
                    ProcessLog::deliveryWarning('attached_extraction_response_invalid', [
                        'stage' => 'extraction',
                        'physical_call_id' => $receipt->call->authorization->physicalCallId,
                        'reason' => $reason,
                        'evidence_failure' => $reason,
                        'document_id' => $documentId,
                        'reference_file_id' => $referenceFileId,
                        'second_opinion' => $isSecondOpinionRun,
                        'failure_code' => $classified['failure_code'],
                        'failure_recovery' => $classified['failure_recovery'],
                    ]);
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $purpose,
                        outcome: $isSecondOpinionRun ? AnalysisAttemptOutcome::Failed->value : AnalysisAttemptOutcome::Blocked->value,
                        llmContext: $receipt->call->context,
                        physicalCallId: $receipt->call->authorization->physicalCallId,
                        remoteJobId: $jobId,
                        errorCode: $reason,
                        errorSummary: 'AgentHubDocumentRead rejected output: '.$reason,
                        event: AnalysisAttemptEvent::ValidationBlocked->value,
                    );
                    if ($isSecondOpinionRun
                        && $pendingCanonicalJson !== null
                        && $progress->previousJobId !== null) {
                        if ($primaryCallId !== null) {
                            $requests->recordRunRepairState($run->id, $budget->attempts, $reason);

                            return new StageSucceeded(new DocumentExtractionCompleted(
                                physicalCallId: new ProcessUuid($primaryCallId),
                                remoteJobId: new ProcessUuid($progress->previousJobId),
                                sourceHash: $sourceHash,
                                outputHash: new ContentHash(hash('sha256', $pendingCanonicalJson)),
                                canonicalJson: $pendingCanonicalJson,
                                reaskAttempts: $budget->attempts,
                                reaskReason: $reason,
                                cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
                                needsReview: true,
                                branchReason: 'second_opinion_failed',
                                secondOpinion: [
                                    'status' => 'failed',
                                    'error' => $reason,
                                    'primary_physical_call_id' => $primaryCallId,
                                    'second_opinion_call_id' => $receipt->call->authorization->physicalCallId,
                                    'second_model' => $receipt->call->context->model,
                                ],
                            ));
                        }
                    }

                    return new StageBlocked(BlockedReason::AiResponseInvalid);
                }
            }
            $result = $this->codec->decodeGeneration($receipt)->modelJson;
            $didMergeRepair = false;
            try {
                if ($input->sliceIndex !== null && $input->repairKey === null) {
                    $canonical = $this->contract->validateStructure($result, $schema, allowEmpty: true);
                } else {
                    $decodedCanonical = $this->contract->validateStructure(
                        $result,
                        $schema,
                        requireNonEmptyRows: $purpose !== TaskPurpose::Repair->value,
                    );
                    if ($isSecondOpinionRun && $pendingCanonicalJson !== null) {
                        $typedBase = $this->contract->validateStructure($pendingCanonicalJson, $schema, requireNonEmptyRows: true);
                        $primaryContext = $requests->effectiveContext($run, $lease->workId);
                        $meta = $this->inputs->extractionMetadata($run->representationId);
                        $reconciledSecondOpinion = $reconciler->reconcile(
                            primary: AttachedEstimateContract::withSourceRowCounts($typedBase, $meta),
                            secondOpinion: AttachedEstimateContract::withSourceRowCounts($decodedCanonical, $meta),
                            contract: $this->contract,
                            contextBuilder: $contextBuilder,
                            documentVersionId: $run->documentVersionId,
                            arithmetic: $run->recipe->arithmetic,
                            analysisTrack: $analysisTrack,
                            primaryModel: $primaryContext->model,
                            secondModel: $receipt->call->context->model,
                        );
                        $canonical = $reconciledSecondOpinion['canonical'];
                        $didMergeRepair = true;
                    } elseif ($pendingCanonicalJson !== null && $pendingRepairPayload !== null) {
                        $baseCanonical = json_decode($pendingCanonicalJson, true, flags: JSON_THROW_ON_ERROR);
                        if (! is_array($baseCanonical)) {
                            throw new \InvalidArgumentException('Corrupted base canonical JSON before targeted merge.');
                        }
                        $mergedCanonical = $this->mergeAuthorizedRepairTargets(
                            StringKeyMap::from($baseCanonical),
                            $decodedCanonical,
                            $pendingRepairPayload,
                        );
                        $canonical = $this->contract->validateStructure(CanonicalJson::encode($mergedCanonical), $schema);
                        $didMergeRepair = true;
                    } else {
                        $canonical = $decodedCanonical;
                    }
                }
            } catch (\InvalidArgumentException|\JsonException $repairStructureFailure) {
                if ($pendingCanonicalJson !== null && (! $isSecondOpinionRun || $primaryCallId !== null)) {
                    $fallbackReason = $isSecondOpinionRun ? 'second_opinion_response_invalid' : 'repair_response_invalid';
                    $requests->recordRunRepairState($run->id, $budget->attempts, $fallbackReason);
                    $completedCallId = $primaryCallId ?? $receipt->call->authorization->physicalCallId;
                    $completedJobId = $primaryCallId !== null
                        ? $progress->previousJobId
                        : $jobId;

                    return new StageSucceeded(new DocumentExtractionCompleted(
                        physicalCallId: new ProcessUuid($completedCallId),
                        remoteJobId: new ProcessUuid($completedJobId),
                        sourceHash: $sourceHash,
                        outputHash: new ContentHash(hash('sha256', $pendingCanonicalJson)),
                        canonicalJson: $pendingCanonicalJson,
                        reaskAttempts: $budget->attempts,
                        reaskReason: $fallbackReason,
                        cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
                        needsReview: $isSecondOpinionRun ? true : null,
                        branchReason: $isSecondOpinionRun ? 'second_opinion_failed' : null,
                        secondOpinion: $isSecondOpinionRun ? [
                            'status' => 'invalid_response',
                            'primary_physical_call_id' => $primaryCallId,
                            'second_opinion_call_id' => $receipt->call->authorization->physicalCallId,
                            'second_model' => $receipt->call->context->model,
                        ] : null,
                    ));
                }

                throw $repairStructureFailure;
            }

            if (($reconciledSecondOpinion['adopted'] ?? null) === 'primary' && $primaryCallId === null) {
                throw new \InvalidArgumentException('Cannot attribute the selected estimate to a verified primary call.');
            }
        } catch (\InvalidArgumentException|\JsonException $failure) {
            $this->async->consumeSettledLinkage($execution, $receipt);
            $classified = FailureClassifier::record(LlmFailure::AiResponseInvalid);
            ProcessLog::deliveryWarning('attached_extraction_response_invalid', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
                'failure_code' => $classified['failure_code'],
                'failure_recovery' => $classified['failure_recovery'],
            ]);
            $this->recordHandlerEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                outcome: AnalysisAttemptOutcome::Blocked->value,
                llmContext: $receipt->call->context,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                remoteJobId: is_string($jobId) ? $jobId : null,
                errorCode: BlockedReason::AiResponseInvalid->value,
                errorSummary: $failure->getMessage(),
                event: AnalysisAttemptEvent::ValidationBlocked->value,
            );

            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }

        // Дочитываем уже закреплённое второе мнение или ремонт. После перехода
        // повторно отправлять весь файл нельзя, даже если его арифметика расходится.
        $terminalReason = null;
        $needsReview = null;
        $branchReason = null;
        $secondOpinionMeta = null;
        if ($reconciledSecondOpinion !== null) {
            $terminalReason = $reconciledSecondOpinion['reask_reason'];
            $needsReview = $reconciledSecondOpinion['needs_review'] ? true : null;
            $branchReason = $reconciledSecondOpinion['branch_reason'];
            $secondOpinionMeta = [
                ...$reconciledSecondOpinion['second_opinion'],
                'primary_physical_call_id' => $primaryCallId,
                'second_opinion_call_id' => $receipt->call->authorization->physicalCallId,
            ];
        } elseif ($input->sliceIndex === null) {
            $cache = [];
            $checked = AttachedEstimateContract::withSourceRowCounts($canonical, $this->inputs->extractionMetadata($run->representationId));
            foreach ($checked['estimates'] as $estimate) {
                $verification = $reconciler->verifyCanonicalEstimate($estimate, $this->contract, $contextBuilder,
                    $run->documentVersionId, $run->recipe->arithmetic, $analysisTrack, $cache);
                $discrepancy = $verification->status !== EstimateValidationStatus::Valid || $verification->hasMonetaryDiscrepancy();
                if ($discrepancy || $verification->diagnostics !== [] || $verification->repairTargets !== []) {
                    // Сохраняем причины отказа старого контракта. У нового полнофайлового вызова нет бюджета.
                    $terminalReason = (new ReaskPolicy)->decide($verification, $budget->context(null, $analysisTrack, $jobId))->reason;
                }
                if ($discrepancy) {
                    $needsReview = true;
                    $branchReason = $terminalReason;
                    break;
                }
            }
        }
        // Срез не проверяется отдельно, но успешный ремонт среза тоже фиксируем в результате
        // стадии, как до разделения обработчика.
        if ($reconciledSecondOpinion === null && $currentReaskCount > 0 && $terminalReason === null) {
            $terminalReason = 'repair_succeeded';
        }

        $encodedCanonical = CanonicalJson::encode($canonical);
        // Individual slices do not own a decision for the assembled document.
        if ($input->sliceIndex === null) {
            $requests->recordRunRepairState($run->id, $budget->attempts, $terminalReason);
        }

        $this->recordHandlerEvent(
            runId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            stage: $lease->stage->value,
            purpose: $purpose,
            outcome: AnalysisAttemptOutcome::Succeeded->value,
            llmContext: $receipt->call->context,
            physicalCallId: $receipt->call->authorization->physicalCallId,
            remoteJobId: $jobId,
            event: AnalysisAttemptEvent::StageSucceeded->value,
        );

        $adoptedPrimary = $reconciledSecondOpinion !== null
            && $reconciledSecondOpinion['adopted'] === 'primary'
            && $primaryCallId !== null;
        $completedCallId = $adoptedPrimary ? $primaryCallId : $receipt->call->authorization->physicalCallId;
        $completedJobId = $adoptedPrimary ? $progress->previousJobId : $jobId;

        return new StageSucceeded(new DocumentExtractionCompleted(
            new ProcessUuid($completedCallId),
            new ProcessUuid($completedJobId),
            $sourceHash,
            new ContentHash(hash('sha256', $didMergeRepair ? $encodedCanonical : $result)),
            $encodedCanonical,
            reaskAttempts: $budget->attempts,
            reaskReason: $terminalReason,
            cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
            needsReview: $needsReview,
            branchReason: $branchReason,
            secondOpinion: $secondOpinionMeta,
        ));
    }

    private function source(int $version): LedgerRow
    {
        $row = $this->inputs->sourceBlob($version);
        if ($row === null) {
            ProcessLog::deliveryWarning('attached_blob_missing', ['document_version_id' => $version]);

            throw new DependencyUnavailable(Dependency::Storage);
        }

        return $row;
    }

    private function sliceOffsetPromptNote(DocumentExtractionInput $input): string
    {
        $sliceStart = $input->sliceStartPage ?? 1;
        $sliceEnd = $input->sliceEndPage ?? $sliceStart;
        $targetStart = $input->targetStartPage ?? $sliceStart;
        $targetEnd = $input->targetEndPage ?? $sliceEnd;
        $lead = $input->contextLeadPages ?? 0;
        $estimateNote = $input->estimateOrdinal !== null ? ", смета #{$input->estimateOrdinal}" : '';
        $note = "\n\n[PDF SLICE {$input->sliceIndex}{$estimateNote}: файл содержит оригинальные страницы {$sliceStart}..{$sliceEnd}; "
            ."извлекай строки и итоги только с целевых страниц {$targetStart}..{$targetEnd}. Для каждой строки и итога укажи source_location в формате page:N:line:M (номера исходной страницы и строки с единицы). Перенос относится к странице начала позиции.]";
        if ($lead > 0 && $targetStart > $sliceStart) {
            $leadEnd = $targetStart - 1;
            $note .= " [Первые {$lead} стр. ({$sliceStart}..{$leadEnd}) — только read-only контекст шапки/переноса позиций, не дублируй их строки]";
        }

        return $note;
    }

    /**
     * Merges ONLY authorized targeted estimates/sections/rows from a repair response into `$baseCanonical`.
     * Untargeted estimates and untargeted sections/rows are preserved unchanged.
     *
     * @param  array<string, mixed>  $baseCanonical
     * @param  array<string, mixed>  $repairCanonical
     * @param  array<string, mixed>  $repairPayload
     * @return array<string, mixed>
     */
    private function mergeAuthorizedRepairTargets(array $baseCanonical, array $repairCanonical, array $repairPayload): array
    {
        return (new AuthorizedRepairMerger)->merge($baseCanonical, $repairCanonical, $repairPayload);
    }

    private function recordSubmissionFailure(
        ?AnalysisRunSnapshot $run,
        ?AnalysisRequestRepository $requests,
        ?PinnedLlmContext $llmContext,
        ExecutionLease $lease,
        string $purpose,
        AnalysisSendDenied|OutboundUnavailable|OperationDenied|\InvalidArgumentException|\JsonException $failure,
    ): void {
        if ($run === null) {
            return;
        }

        $invalidRecipe = $failure instanceof \InvalidArgumentException || $failure instanceof \JsonException;
        if ($invalidRecipe) {
            if ($llmContext?->provider !== BuiltinProvider::AgentHub->value && ! $this->journal->hasSandbox($run->id->value)) {
                return;
            }
        } elseif ($this->journal->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
            return;
        }

        $desc = $invalidRecipe ? [
            'outcome' => 'blocked',
            'error_code' => BlockedReason::InvalidRecipeConfiguration->value,
            'error_summary' => $failure->getMessage(),
        ] : AnalysisSendPolicy::describeFailure($failure);

        $this->recordHandlerEvent(
            runId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            stage: $lease->stage->value,
            purpose: $purpose,
            outcome: $desc['outcome'],
            llmContext: $llmContext,
            errorCode: $desc['error_code'],
            errorSummary: $desc['error_summary'],
            failoverHop: $requests?->failoverState($lease->workId)['hop_count'] ?? 0,
            event: $invalidRecipe ? AnalysisAttemptEvent::StageBlocked->value : AnalysisAttemptEvent::StageFailure->value,
        );
    }

    private function recordHandlerEvent(
        string $runId,
        string $workId,
        string $attemptId,
        string $stage,
        string $purpose,
        string $outcome,
        ?PinnedLlmContext $llmContext = null,
        ?string $physicalCallId = null,
        ?string $remoteJobId = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $effort = $llmContext !== null && is_string($llmContext->thinking['effort'] ?? null) && trim($llmContext->thinking['effort']) !== ''
            ? trim($llmContext->thinking['effort'])
            : null;
        $remoteProvider = $llmContext !== null && is_string($llmContext->options['remote_provider'] ?? null) && trim($llmContext->options['remote_provider']) !== ''
            ? trim($llmContext->options['remote_provider'])
            : null;
        $provider = $llmContext === null ? null : ($remoteProvider !== null && $remoteProvider !== $llmContext->provider
            ? $llmContext->provider.'/'.$remoteProvider
            : $llmContext->provider);

        $this->journal->recordSafely(
            analysisRunId: $runId,
            workId: $workId,
            attemptId: $attemptId,
            outcome: $outcome,
            stage: $stage,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            remoteJobId: $remoteJobId,
            model: $llmContext?->model,
            effort: $effort,
            provider: $provider,
            finishedAt: gmdate('c'),
            errorCode: $errorCode,
            errorSummary: $errorSummary,
            failoverHop: $failoverHop,
            event: $event,
        );
    }
}
