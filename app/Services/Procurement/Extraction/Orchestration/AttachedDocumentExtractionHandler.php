<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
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
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentRead;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Extraction\Verification\SecondOpinionExtractionReconciler;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

final readonly class AttachedDocumentExtractionHandler implements StageHandler
{
    private const int MAX_UPLOAD_ATTEMPTS = 3;

    public function __construct(
        private AnalysisRepository $analyses,
        private AgentHubAsyncGeneration $async,
        private AgeltoAgentHubClient $client,
        private AgentHubNetwork $network,
        private AnalysisProviderConnections $connections,
        private AgentHubWireCodec $codec,
        private AttachedEstimateContract $contract,
        private AnalysisSendPolicy $sendPolicy,
        private TransitionRepository $transitions,
        private ?AnalysisRequestRepository $requests = null,
        private ?PdfPageSlicer $pdfSlicer = null,
        private ?ReaskPolicy $reaskPolicy = null,
        private ?PromptComposer $prompts = null,
        private ?PromptReadRepository $promptRead = null,
        private ?PromptScopeRegistry $scopes = null,
        private ?VerificationContextBuilder $contextBuilder = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
        private ?AnalysisAttemptJournal $journal = null,
        private ?EscalationTargetSelector $escalationSelector = null,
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
            $saved instanceof AttachedDocumentUpload && $saved->escalationMode === 'second_opinion' => 'extraction_second_opinion',
            $saved instanceof AttachedDocumentUpload && $saved->escalationMode === 'repair_escalated' => 'extraction_repair',
            default => null,
        };
        $purpose = match (true) {
            $workScope === 'extraction_second_opinion' => 'extraction:second_opinion',
            $input->repairKey !== null || ($saved instanceof AttachedDocumentUpload && $saved->reaskCount > 0) => TaskPurpose::Repair->value,
            default => TaskPurpose::AttachedFull->value,
        };
        $this->journal()->clearAttemptFailureFlag($input->analysisRunId->value, $lease->attemptId->value);
        try {
            $run = $this->analyses->getRun($input->analysisRunId);
            $requests = $this->requests ?? app(AnalysisRequestRepository::class);
            $llmContext = $requests->effectiveContext($run, $lease->workId, $workScope);
            $effectiveMode = $requests->effectiveInputMode($run, $lease->workId);
            if ($run->recipe->hash != $input->recipeHash || $effectiveMode !== AnalysisInputMode::AttachedDocumentDialogue
                || $llmContext->provider !== 'agenthub') {
                FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);
                if ($llmContext->provider === 'agenthub' || $this->journal()->hasSandbox($run->id->value)) {
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $purpose,
                        outcome: 'blocked',
                        llmContext: $llmContext,
                        errorCode: BlockedReason::InvalidRecipeConfiguration->value,
                        errorSummary: 'Attached document extraction recipe/provider configuration invalid',
                        failoverHop: $requests->failoverState($lease->workId, $workScope)['hop_count'] ?? 0,
                        event: 'stage_blocked',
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
                    outcome: 'blocked',
                    llmContext: $llmContext,
                    errorCode: BlockedReason::InvalidRecipeConfiguration->value,
                    errorSummary: 'Missing attached_schema/attached_system/attached_user in pinned context',
                    failoverHop: $requests->failoverState($lease->workId, $workScope)['hop_count'] ?? 0,
                    event: 'stage_blocked',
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
                        $fileId = $this->upload($blob, $hub, $execution, $run, $filename);
                        $progress = new AttachedDocumentUpload(
                            fileId: new ProcessUuid($fileId),
                            sourceHash: $sourceHash,
                            reaskCount: $repair === null ? 0 : 1,
                            pendingRepairPayload: $repair,
                        );
                    } else {
                        [$fileId, $uploadBytes, $uploadHashHex] = $this->uploadSlice($input, $blob, $hub, $execution, $run, $filename);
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
                $referenceAttachment = $this->maybeUploadReferenceBundle($input, $blob, $hub, $execution, $run, $llmContext);
                if ($referenceAttachment !== null) {
                    [$refFileId, $refFilename, $refBytes, $refSha256] = $referenceAttachment;
                    $extraAttachments[] = ['file_id' => $refFileId, 'role' => 'reference'];
                    $extraAttachmentDigests[] = [$refFilename, $refBytes, $refSha256];
                }
                $this->submitAttachedOperation(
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
            $isPendingSecondOpinion = $progress instanceof AttachedDocumentUpload && $progress->escalationMode === 'second_opinion';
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

        $canFallbackToPending = $progress instanceof AttachedDocumentUpload
            && $currentReaskCount > 0
            && $progress->pendingCanonicalJson !== null;
        $pendingCanonicalJson = $canFallbackToPending ? $progress->pendingCanonicalJson : null;
        $pendingRepairPayload = $progress instanceof AttachedDocumentUpload && is_array($progress->pendingRepairPayload)
            ? $this->toStringKeyedArray($progress->pendingRepairPayload)
            : null;

        $reconciledSecondOpinion = null;
        $isSecondOpinionRun = $progress instanceof AttachedDocumentUpload && $progress->escalationMode === 'second_opinion';
        $primaryCallId = $isSecondOpinionRun && $progress->previousJobId !== null
            ? $requests->completedCallIdForRemoteJob($run->id, $lease->workId, $progress->previousJobId)
            : null;
        $reconciler = new SecondOpinionExtractionReconciler;
        $contextBuilder = $this->resolveContextBuilder();
        $analysisTrack = $this->analysisTrack($run);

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
                        outcome: $isSecondOpinionRun ? 'failed' : 'blocked',
                        llmContext: $receipt->call->context,
                        physicalCallId: $receipt->call->authorization->physicalCallId,
                        remoteJobId: $jobId,
                        errorCode: $reason,
                        errorSummary: 'AgentHubDocumentRead rejected output: '.$reason,
                        event: 'validation_blocked',
                    );
                    if ($isSecondOpinionRun
                        && $canFallbackToPending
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
                    if ($isSecondOpinionRun && $canFallbackToPending && $pendingCanonicalJson !== null) {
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
                    } elseif ($canFallbackToPending && $pendingCanonicalJson !== null && $pendingRepairPayload !== null) {
                        $baseCanonical = json_decode($pendingCanonicalJson, true, flags: JSON_THROW_ON_ERROR);
                        if (! is_array($baseCanonical)) {
                            throw new \InvalidArgumentException('Corrupted base canonical JSON before targeted merge.');
                        }
                        $mergedCanonical = $this->mergeAuthorizedRepairTargets(
                            $this->toStringKeyedArray($baseCanonical),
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
                if ($canFallbackToPending && $pendingCanonicalJson !== null && (! $isSecondOpinionRun || $primaryCallId !== null)) {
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
                outcome: 'blocked',
                llmContext: $receipt->call->context,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                remoteJobId: is_string($jobId) ? $jobId : null,
                errorCode: BlockedReason::AiResponseInvalid->value,
                errorSummary: $failure->getMessage(),
                event: 'validation_blocked',
            );

            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }

        $policy = $this->reaskPolicy ?? new ReaskPolicy;
        $terminalReason = null;
        $repairDecision = null;
        $repairTargetContext = $llmContext;
        $repairEscalationMode = null;
        $verifications = [];
        $firstNonValidVerification = null;
        $hasAnyDiscrepancy = false;
        $verificationContextCache = [];
        if ($input->sliceIndex === null && $reconciledSecondOpinion === null) {
            $checked = AttachedEstimateContract::withSourceRowCounts($canonical, $this->inputs->extractionMetadata($run->representationId));
            foreach ($checked['estimates'] as $estimate) {
                $verification = $reconciler->verifyCanonicalEstimate(
                    estimate: $estimate,
                    contract: $this->contract,
                    contextBuilder: $contextBuilder,
                    documentVersionId: $run->documentVersionId,
                    arithmetic: $run->recipe->arithmetic,
                    analysisTrack: $analysisTrack,
                    contextCache: $verificationContextCache,
                );
                $verifications[] = $verification;
                $hasNonValidStatus = $verification->status !== EstimateValidationStatus::Valid
                    || $verification->diagnostics !== []
                    || $verification->repairTargets !== []
                    || $verification->hasMonetaryDiscrepancy();
                if (! $hasNonValidStatus) {
                    continue;
                }
                if ($verification->status !== EstimateValidationStatus::Valid || $verification->hasMonetaryDiscrepancy()) {
                    $firstNonValidVerification ??= $verification;
                    if ($verification->hasMonetaryDiscrepancy()) {
                        $hasAnyDiscrepancy = true;
                    }
                }
                $proposedUpperBound = $this->prepareAttachedRepairUpperBound($run, $llmContext, $system, $user, $verification);
                $decision = $policy->decide($verification, $budget->context($proposedUpperBound, $analysisTrack, $jobId));
                if ($decision->shouldReask) {
                    $repairDecision = $decision;
                    $escalatedRepair = $this->resolveEscalationTarget($run, $llmContext, requireSubscriptionIfZeroBudget: false);
                    if ($escalatedRepair !== null) {
                        $escalatedUpper = $this->prepareAttachedRepairUpperBound($run, $escalatedRepair, $system, $user, $verification);
                        $escalatedDecision = $policy->decide($verification, $budget->context($escalatedUpper, $analysisTrack, $jobId));
                        if ($escalatedDecision->shouldReask) {
                            $repairDecision = $escalatedDecision;
                            $repairTargetContext = $escalatedRepair;
                            $repairEscalationMode = 'repair_escalated';
                        }
                    }
                    break;
                }
                $terminalReason ??= $decision->reason;
            }
        }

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
        } elseif ($currentReaskCount > 0 && $repairDecision === null) {
            if ($firstNonValidVerification !== null) {
                $needsReview = true;
                $branchReason = $terminalReason ?? 'reask_exhausted';
            } elseif ($terminalReason === null) {
                $terminalReason = 'repair_succeeded';
            }
        }

        $encodedCanonical = CanonicalJson::encode($canonical);
        $secondOpinionTarget = null;
        if ($repairDecision === null
            && $firstNonValidVerification !== null
            && $currentReaskCount === 0) {
            $candidate = $this->resolveEscalationTarget($run, $llmContext, requireSubscriptionIfZeroBudget: true);
            if ($candidate !== null && $requests->authorizeSecondOpinion($run->id, 'extraction', $lease->workId->value->value)) {
                $secondOpinionTarget = $candidate;
            } else {
                $needsReview = true;
                $branchReason = $hasAnyDiscrepancy ? ($terminalReason ?? 'arithmetic_discrepancy_flagged') : 'second_opinion_unavailable';
                $secondOpinionMeta = ['status' => 'unavailable', 'reason' => 'no_alternative_target'];
            }
        }

        if ($repairDecision !== null || $secondOpinionTarget !== null) {
            $isSecondOpinionSubmit = $repairDecision === null;
            $submitContext = $isSecondOpinionSubmit ? $secondOpinionTarget : $repairTargetContext;
            $submitMode = $isSecondOpinionSubmit ? 'second_opinion' : $repairEscalationMode;
            $submitPurpose = $isSecondOpinionSubmit ? 'extraction:second_opinion' : TaskPurpose::Repair->value;
            $matchScope = match ($submitMode) {
                'second_opinion' => 'extraction_second_opinion',
                'repair_escalated' => 'extraction_repair',
                default => null,
            };

            $fileId = $progress instanceof AttachedDocumentUpload ? $progress->fileId->value : $this->async->uploadedFile($execution);
            if ($fileId === null) {
                $missingReason = $isSecondOpinionSubmit ? 'second_opinion_file_missing' : 'repair_file_missing';
                $requests->recordRunRepairState($run->id, $budget->attempts, $missingReason);

                return new StageSucceeded(new DocumentExtractionCompleted(
                    new ProcessUuid($receipt->call->authorization->physicalCallId),
                    new ProcessUuid($jobId),
                    $sourceHash,
                    new ContentHash(hash('sha256', $result)),
                    $encodedCanonical,
                    reaskAttempts: $budget->attempts,
                    reaskReason: $missingReason,
                    cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
                    needsReview: $isSecondOpinionSubmit ? true : $needsReview,
                    branchReason: $isSecondOpinionSubmit ? 'second_opinion_unavailable' : $branchReason,
                    secondOpinion: $isSecondOpinionSubmit ? ['status' => 'unavailable', 'reason' => 'file_missing'] : $secondOpinionMeta,
                ));
            }
            if ($matchScope !== null) {
                $requests->storeWorkEscalatedContext($lease->workId, $matchScope, $submitContext);
            }
            $submitPayload = $repairDecision !== null
                ? $repairDecision->repairPayload
                : $this->buildSecondOpinionDiagnosticPayload($canonical, $verifications);
            $nextProgress = new AttachedDocumentUpload(
                fileId: new ProcessUuid($fileId),
                sourceHash: $sourceHash,
                sliceIndex: $progress instanceof AttachedDocumentUpload ? $progress->sliceIndex : null,
                targetStartPage: $progress instanceof AttachedDocumentUpload ? $progress->targetStartPage : null,
                targetEndPage: $progress instanceof AttachedDocumentUpload ? $progress->targetEndPage : null,
                sliceStartPage: $progress instanceof AttachedDocumentUpload ? $progress->sliceStartPage : null,
                sliceEndPage: $progress instanceof AttachedDocumentUpload ? $progress->sliceEndPage : null,
                contextLeadPages: $progress instanceof AttachedDocumentUpload ? $progress->contextLeadPages : null,
                sliceBytes: $progress instanceof AttachedDocumentUpload ? $progress->sliceBytes : null,
                uploadedHash: $progress instanceof AttachedDocumentUpload ? $progress->uploadedHash : null,
                estimateOrdinal: $progress instanceof AttachedDocumentUpload ? $progress->estimateOrdinal : null,
                reaskCount: $budget->attempts + 1,
                primaryCostUsd: $budget->primaryCostUsd ?? '0.00000000',
                cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
                previousJobId: $jobId,
                pendingCanonicalJson: $encodedCanonical,
                pendingRepairPayload: $submitPayload,
                escalationMode: $submitMode,
            );
            $execution->checkpoint($nextProgress);
            $this->async->consumeSettledLinkage($execution, $receipt);
            $extension = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
            $filename = $extension === '' ? 'document' : 'document.'.$extension;
            $uploadBytes = $progress instanceof AttachedDocumentUpload && $progress->sliceBytes !== null
                ? $progress->sliceBytes
                : $blob->int('size_bytes');
            $uploadHashHex = $progress instanceof AttachedDocumentUpload && $progress->uploadedHash !== null
                ? $progress->uploadedHash->hex
                : $blob->string('blob_hash');
            try {
                $submitHub = $this->async->connection($run, $lease->workId, $matchScope);
                $this->async->assertAccountEligible($submitContext);
                $extraAttachments = [];
                $extraAttachmentDigests = [];
                $referenceAttachment = $this->maybeUploadReferenceBundle($input, $blob, $submitHub, $execution, $run, $submitContext);
                if ($referenceAttachment !== null) {
                    [$refFileId, $refFilename, $refBytes, $refSha256] = $referenceAttachment;
                    $extraAttachments[] = ['file_id' => $refFileId, 'role' => 'reference'];
                    $extraAttachmentDigests[] = [$refFilename, $refBytes, $refSha256];
                }
                $this->submitAttachedOperation(
                    $run,
                    $execution,
                    $submitContext,
                    $schema,
                    $blob,
                    $filename,
                    $fileId,
                    $system,
                    $user,
                    $nextProgress,
                    $uploadBytes,
                    $uploadHashHex,
                    $extraAttachments,
                    $extraAttachmentDigests,
                    workScope: $matchScope,
                );
            } catch (AgentHubPending|DirectBatchPending $pending) {
                return $pending->outcome;
            } catch (AnalysisSendDenied $denied) {
                if (! $this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                    $desc = AnalysisSendPolicy::describeFailure($denied);
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $submitPurpose,
                        outcome: $desc['outcome'],
                        llmContext: $submitContext,
                        errorCode: $desc['error_code'],
                        errorSummary: $desc['error_summary'],
                        event: 'repair_send_denied',
                    );
                }

                return $this->sendPolicy->outcome($denied, $nextProgress);
            } catch (OutboundUnavailable $unavailable) {
                if (! $this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                    $desc = AnalysisSendPolicy::describeFailure($unavailable);
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $submitPurpose,
                        outcome: $desc['outcome'],
                        llmContext: $submitContext,
                        errorCode: $desc['error_code'],
                        errorSummary: $desc['error_summary'],
                        event: 'repair_outbound_unavailable',
                    );
                }

                return $this->sendPolicy->networkOutcome($unavailable->outcome);
            } catch (OperationDenied $denied) {
                if (in_array($denied->getMessage(), RepairDeclined::REASONS, true) || $isSecondOpinionSubmit) {
                    $outcomeFromDenied = $this->sendPolicy->deniedOutcome($denied, $nextProgress);
                    if (in_array($denied->getMessage(), RepairDeclined::REASONS, true)
                        || ! ($outcomeFromDenied instanceof StageDeferred)) {
                        $requests->recordRunRepairState($run->id, $budget->attempts, $denied->getMessage());

                        return new StageSucceeded(new DocumentExtractionCompleted(
                            new ProcessUuid($receipt->call->authorization->physicalCallId),
                            new ProcessUuid($jobId),
                            $sourceHash,
                            new ContentHash(hash('sha256', $result)),
                            $encodedCanonical,
                            reaskAttempts: $budget->attempts,
                            reaskReason: $denied->getMessage(),
                            cumulativeReaskCostUsd: $budget->cumulativeCostUsd,
                            needsReview: $isSecondOpinionSubmit ? true : $needsReview,
                            branchReason: $isSecondOpinionSubmit ? 'second_opinion_failed' : $branchReason,
                            secondOpinion: $isSecondOpinionSubmit ? [
                                'status' => 'failed',
                                'second_model' => $submitContext->model,
                                'error' => $denied->getMessage(),
                            ] : $secondOpinionMeta,
                        ));
                    }

                    return $outcomeFromDenied;
                }

                if (! $this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                    $desc = AnalysisSendPolicy::describeFailure($denied);
                    $this->recordHandlerEvent(
                        runId: $run->id->value,
                        workId: $lease->workId->value->value,
                        attemptId: $lease->attemptId->value,
                        stage: $lease->stage->value,
                        purpose: $submitPurpose,
                        outcome: $desc['outcome'],
                        llmContext: $submitContext,
                        errorCode: $desc['error_code'],
                        errorSummary: $desc['error_summary'],
                        event: 'repair_operation_denied',
                    );
                }

                return $this->sendPolicy->deniedOutcome($denied, $nextProgress);
            }
        }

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
            outcome: 'succeeded',
            llmContext: $receipt->call->context,
            physicalCallId: $receipt->call->authorization->physicalCallId,
            remoteJobId: $jobId,
            event: 'stage_succeeded',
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

    private function upload(LedgerRow $blob, AgeltoAgentHubConnection $hub, ExecutionContext $execution, AnalysisRunSnapshot $run, string $filename): string
    {
        TransactionGuard::forbidActive('Attached document object I/O');
        if ($blob->int('size_bytes') > $hub->maxUploadBytes) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }
        try {
            $stream = Storage::disk($blob->string('disk'))->readStream($blob->string('object_key'));
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }
        if (! is_resource($stream)) {
            throw $this->temporaryUploadFailure($execution);
        }
        try {
            return $this->client->uploadFileStream(
                $this->network->forExecution($hub, $execution, $run),
                $filename,
                $stream,
                $blob->int('size_bytes'),
                $blob->string('blob_hash'),
            );
        } catch (OutboundUnavailable $unavailable) {
            if ($unavailable->outcome->lastRequestId === null) {
                throw $unavailable;
            }

            throw $this->temporaryUploadFailure($execution);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === 'agenthub_upload_integrity_mismatch') {
                ProcessLog::deliveryWarning('attached_blob_integrity_mismatch', [
                    'disk' => $blob->string('disk'),
                    'expected_bytes' => $blob->int('size_bytes'),
                ]);

                throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
            }
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }

            throw $this->temporaryUploadFailure($execution);
        } finally {
            fclose($stream);
        }
    }

    /** @return array{string, int, string} */
    private function uploadSlice(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgeltoAgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        string $filename,
    ): array {
        TransactionGuard::forbidActive('Attached document slice I/O');
        $tmpSource = PipelineTemporaryFile::create('attached_src_', 'pdf');
        $createdSlicePaths = [];
        try {
            $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution);
            $sliceStart = $input->sliceStartPage ?? 1;
            $sliceEnd = $input->sliceEndPage ?? $sliceStart;
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $deadlineAt = microtime(true) + max(1.0, $execution->remainingSlice()->milliseconds / 1000.0);
            $slices = $slicer->splitLargePdf(
                inputPath: $tmpSource,
                maxPagesPerChunk: 120,
                overlapPages: 1,
                segmentRanges: [['page_start' => $sliceStart, 'page_end' => $sliceEnd]],
                deadlineAt: $deadlineAt,
                execution: $execution,
            );
            foreach ($slices as $entry) {
                if ($entry['path'] !== $tmpSource) {
                    $createdSlicePaths[] = $entry['path'];
                }
            }
            if (count($slices) !== 1) {
                throw new OperationDenied('agenthub_upload_input_rejected');
            }
            $slicePath = $slices[0]['path'];
            clearstatcache(true, $slicePath);
            $sliceBytes = filesize($slicePath);
            $sliceHashHex = hash_file('sha256', $slicePath);
            if (! is_int($sliceBytes) || $sliceBytes < 1 || ! is_string($sliceHashHex) || $sliceBytes > $hub->maxUploadBytes) {
                throw new OperationDenied('agenthub_upload_input_rejected');
            }
            $stream = fopen($slicePath, 'rb');
            if (! is_resource($stream)) {
                throw $this->temporaryUploadFailure($execution);
            }
            try {
                $fileId = $this->client->uploadFileStream(
                    $this->network->forExecution($hub, $execution, $run),
                    $filename,
                    $stream,
                    $sliceBytes,
                    $sliceHashHex,
                );
            } catch (OutboundUnavailable $unavailable) {
                if ($unavailable->outcome->lastRequestId === null) {
                    throw $unavailable;
                }

                throw $this->temporaryUploadFailure($execution);
            } catch (OperationDenied $denied) {
                if ($denied->getMessage() === 'agenthub_upload_integrity_mismatch') {
                    throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
                }
                if ($denied->getMessage() !== 'provider_unavailable') {
                    throw $denied;
                }

                throw $this->temporaryUploadFailure($execution);
            } finally {
                fclose($stream);
            }

            return [$fileId, $sliceBytes, $sliceHashHex];
        } finally {
            foreach ($createdSlicePaths as $slicePath) {
                @unlink($slicePath);
            }
            @unlink($tmpSource);
        }
    }

    private function streamSourcePdfToTempFile(LedgerRow $blob, string $targetPath, ExecutionContext $execution, bool $requirePdfHeader = true): void
    {
        try {
            $readStream = Storage::disk($blob->string('disk'))->readStream($blob->string('object_key'));
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }
        if (! is_resource($readStream)) {
            throw $this->temporaryUploadFailure($execution);
        }
        $writeStream = fopen($targetPath, 'wb');
        if (! is_resource($writeStream)) {
            fclose($readStream);
            throw new DependencyUnavailable(Dependency::Storage);
        }

        $hashCtx = hash_init('sha256');
        $firstChunk = true;
        $totalBytes = 0;
        try {
            while (! feof($readStream)) {
                $execution->tick();
                $chunk = fread($readStream, 65_536);
                if ($chunk === false) {
                    throw new DependencyUnavailable(Dependency::Storage);
                }
                if ($chunk === '') {
                    continue;
                }
                if ($firstChunk) {
                    $firstChunk = false;
                    if ($requirePdfHeader && ! str_starts_with($chunk, '%PDF-')) {
                        throw new OperationDenied('agenthub_upload_input_rejected');
                    }
                }
                $totalBytes += strlen($chunk);
                hash_update($hashCtx, $chunk);
                if (fwrite($writeStream, $chunk) === false) {
                    throw new DependencyUnavailable(Dependency::Storage);
                }
            }
        } finally {
            fclose($readStream);
            fclose($writeStream);
        }

        if ($firstChunk || $totalBytes < 1 || ! hash_equals($blob->string('blob_hash'), hash_final($hashCtx))) {
            throw new DependencyUnavailable(Dependency::Storage);
        }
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

    private function temporaryUploadFailure(ExecutionContext $execution): OperationDenied
    {
        $previous = $this->transitions->countWorkDeferrals($execution->lease()->workId, DeferralReason::ProviderUploadUnavailable);

        return new OperationDenied($previous + 1 >= self::MAX_UPLOAD_ATTEMPTS
            ? 'agenthub_upload_attempts_exhausted' : 'provider_upload_unavailable');
    }

    /**
     * @param  list<array{file_id: string, role?: string}>  $extraAttachments
     * @param  list<array{string, int, string}>  $extraAttachmentDigests
     */
    private function submitAttachedOperation(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        PinnedLlmContext $llmContext,
        CanonicalSchema $schema,
        LedgerRow $blob,
        string $filename,
        string $fileId,
        string $system,
        string $user,
        ExtractionProgress|AttachedDocumentUpload $progress,
        ?int $uploadBytes = null,
        ?string $uploadHashHex = null,
        array $extraAttachments = [],
        array $extraAttachmentDigests = [],
        ?string $workScope = null,
    ): never {
        $lease = $execution->lease();
        $connection = $this->connections->for($llmContext);
        $reaskOrdinal = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
        $effectiveSystem = $system;
        $effectiveUser = $user;
        $taskPurpose = null;
        $targetIdentity = null;
        if ($progress instanceof AttachedDocumentUpload && $progress->escalationMode === 'second_opinion') {
            $effectiveSystem = $this->composeSecondOpinionSystem($system);
            $effectiveUser = $this->composeSecondOpinionUser($user, $progress->pendingRepairPayload ?? []);
            $taskPurpose = 'extraction:second_opinion';
            $targetIdentity = 'second_opinion';
        } elseif ($progress instanceof AttachedDocumentUpload && $progress->pendingRepairPayload !== null) {
            $effectiveSystem = $this->composeRepairSystem($system);
            $effectiveUser = $this->composeRepairUser($user, $progress->pendingRepairPayload);
            $taskPurpose = TaskPurpose::Repair->value;
            $targetIdentity = SectionRepairTarget::payloadTargetIdentity($progress->pendingRepairPayload);
        }
        $replayScope = $workScope ?? match ($progress instanceof AttachedDocumentUpload ? $progress->escalationMode : null) {
            'second_opinion' => 'extraction_second_opinion',
            'repair_escalated' => 'extraction_repair',
            default => null,
        };
        $requests = $this->requests ?? app(AnalysisRequestRepository::class);
        $replayIntentId = $requests->effectiveReplayIntentId($run->id, $lease->workId, $replayScope);
        if ($taskPurpose === null) {
            $primaryIdentity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: TaskPurpose::AttachedFull->value,
                targetIdentity: $targetIdentity,
            );
            $legacyIdentity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: null,
                targetIdentity: $targetIdentity,
            );
            $identity = $requests->logicalRequestIdForKey($primaryIdentity->logicalKey) === null
                && $requests->logicalRequestIdForKey($legacyIdentity->logicalKey) !== null
                ? $legacyIdentity
                : $primaryIdentity;
        } else {
            $identity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: $taskPurpose,
                targetIdentity: $targetIdentity,
            );
        }
        $plan = new ProviderOperationPlan(
            identity: $identity,
            context: $llmContext,
            pricing: $connection->pricing,
            consumerCorrelationId: $lease->workId->value->value,
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );
        $wire = $this->codec->compile(
            $plan, $connection->origin, $effectiveSystem, $effectiveUser, $schema->object(), $fileId, $extraAttachments,
            isSlice: $progress instanceof AttachedDocumentUpload && $progress->sliceIndex !== null,
        );
        $this->async->submit(
            $run,
            $execution,
            $wire,
            $fileId,
            [
                [$filename, $uploadBytes ?? $blob->int('size_bytes'), $uploadHashHex ?? $blob->string('blob_hash')],
                ...$extraAttachmentDigests,
            ],
            $replayScope,
        );
    }

    /**
     * Generates and uploads a compact `agelto_reference.txt` bundle via `agelto-doc-kit`
     * when enabled, giving CLI agents pre-extracted coordinates without burning tokens.
     *
     * @return array{string, string, int, string}|null
     */
    private function maybeUploadReferenceBundle(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgeltoAgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
    ): ?array {
        $enabled = filter_var(
            $llmContext->options['attach_reference_bundle'] ?? config('llm.agenthub.attach_reference_bundle', false),
            FILTER_VALIDATE_BOOLEAN,
        );
        if (! $enabled) {
            return null;
        }

        $ext = strtolower(pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
        $docKitExts = ['pdf', 'xlsx', 'xlsm', 'xls', 'xlsb', 'ods'];

        $tmpSource = null;
        try {
            $bundle = null;
            $maxBytes = min(DocKitRunner::DEFAULT_REFERENCE_BYTES, $hub->maxUploadBytes);
            $startPage = $ext === 'pdf' ? $input->sliceStartPage : null;
            $endPage = $startPage === null ? null : ($input->sliceEndPage ?? $startPage);
            if (in_array($ext, $docKitExts, true)) {
                $runner = new DocKitRunner;
                if ($runner->isAvailable()) {
                    $tmpSource = PipelineTemporaryFile::create('dockit_src_', $ext);
                    $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution, $ext === 'pdf');
                    $pageRange = $startPage === null ? null : sprintf('%d..%d', $startPage, $endPage);
                    $rawBundle = $runner->prepareReferenceBundle($tmpSource, $pageRange, $maxBytes, $execution);
                    if ($rawBundle instanceof DocKitFailure) {
                        $classifiedBundle = FailureClassifier::describe($rawBundle);
                        ProcessLog::deliveryWarning('reference_bundle_skipped', [
                            'analysis_run_id' => $input->analysisRunId->value,
                            'reason' => FailureNode::code($rawBundle),
                            'recovery' => $rawBundle->recovery()->value,
                            'failure_code' => $classifiedBundle['failure_code'],
                            'failure_recovery' => $classifiedBundle['failure_recovery'],
                        ]);
                    } else {
                        $bundle = $rawBundle;
                    }
                }
            }
            $ocr = null;
            if (ReferenceBundle::needsOcr($bundle)) {
                try {
                    // OCR_PAGES uses absolute page numbers, including for sliced PDFs.
                    $ocr = self::loadPreparedReferenceText(
                        $run->documentVersionId,
                        representationId: $run->representationId,
                        expectedHash: $run->representationHash->hex,
                    );
                    if ($ocr === null) {
                        ProcessLog::deliveryWarning('reference_bundle_ocr_skipped', [
                            'analysis_run_id' => $input->analysisRunId->value,
                            'reason' => 'pinned_representation_unavailable',
                        ]);
                    }
                } catch (ExecutionInterrupted|ToolCleanupUnconfirmed $failure) {
                    throw $failure;
                } catch (\Throwable $failure) {
                    ProcessLog::deliveryWarning('reference_bundle_ocr_skipped', [
                        'analysis_run_id' => $input->analysisRunId->value,
                        'reason' => 'exception',
                        'exception' => $failure::class,
                    ]);
                }
            }
            $reference = ReferenceBundle::assemble($bundle, $ocr, $maxBytes, $startPage, $endPage);
            if ($reference->ocrTruncated) {
                ProcessLog::deliveryWarning('reference_bundle_ocr_truncated', [
                    'analysis_run_id' => $input->analysisRunId->value,
                    'reason' => 'TRUNCATED_AT_BYTE_LIMIT',
                    'max_bytes' => $maxBytes,
                ]);
            }
            $bundle = $reference->content;
            if ($bundle === null || strlen($bundle) > $maxBytes) {
                return null;
            }
            $refFilename = 'agelto_reference.txt';
            $refSha256 = hash('sha256', $bundle);
            $refBytes = strlen($bundle);
            $refFileId = $this->client->uploadFile(
                $this->network->forExecution($hub, $execution, $run),
                $refFilename,
                $bundle,
            );

            return [$refFileId, $refFilename, $refBytes, $refSha256];
        } catch (ExecutionInterrupted|ToolCleanupUnconfirmed $failure) {
            throw $failure;
        } catch (\Throwable $failure) {
            // Reference bundle is strictly a best-effort accelerator; never block primary extraction,
            // but keep the failure visible: a silent skip hides a broken doc-kit or AgentHub upload.
            ProcessLog::deliveryWarning('reference_bundle_skipped', [
                'analysis_run_id' => $input->analysisRunId->value,
                'reason' => 'exception',
                'exception' => $failure::class,
            ]);

            return null;
        } finally {
            if ($tmpSource !== null) {
                @unlink($tmpSource);
            }
        }
    }

    public static function loadPreparedReferenceText(
        int $documentVersionId,
        ?int $startPage = null,
        ?int $endPage = null,
        ?int $representationId = null,
        ?string $expectedHash = null,
    ): ?string {
        if (($representationId === null) !== ($expectedHash === null)) {
            throw new \InvalidArgumentException('Reference identity and hash must be supplied together.');
        }
        $row = AnalysisInputRepository::preparedReference($documentVersionId, $representationId);
        if ($row === null) {
            return null;
        }
        $disk = $row->nullableString('disk') ?? 'local';
        $path = $row->nullableString('storage_path');
        if ($path === null || $path === '') {
            return null;
        }
        $content = Storage::disk($disk)->get($path);
        if (! is_string($content) || trim($content) === '') {
            return null;
        }

        if ($expectedHash !== null && ($row->nullableString('hash') !== $expectedHash
            || $row->nullableInt('size_bytes') !== strlen($content)
            || ! hash_equals($expectedHash, hash('sha256', $content)))) {
            return null;
        }
        $kind = $row->nullableString('kind');
        if ($kind === 'structured_xml') {
            return self::compactStructuredXmlReference($content);
        }

        if ($kind === 'text' && $startPage !== null && $endPage !== null) {
            return self::sliceOcrTextByPageRange($content, $startPage, $endPage);
        }

        return $content;
    }

    /**
     * Extracts 1-based inclusive page range `[$startPage..$endPage]` from anchored OCR/text representations.
     * Supports canonical `[page:N]` headers, `--- Page N ---` / `=== Страница N ===` markers, and form-feed `\f`.
     * Falls back to the full text when no page markers are present or the range matches nothing.
     */
    public static function sliceOcrTextByPageRange(string $text, int $startPage, int $endPage): string
    {
        return ReferenceBundle::sliceOcrTextByPageRange($text, $startPage, $endPage);
    }

    /**
     * Converts a verbose `structured_xml` representation JSON (GSFX / GGE / ARPS or generic JSON)
     * into a compact, lossless TSV/flat text digest for `agelto_reference.txt`.
     * Falls back to minified stripped JSON or trimmed plain text for unknown shapes.
     */
    public static function compactStructuredXmlReference(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        try {
            $decoded = json_decode($trimmed, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $trimmed;
        }

        if (! is_array($decoded)) {
            return $trimmed;
        }

        if (is_array($decoded['chapters'] ?? null)) {
            return self::formatGsfxDigest($decoded);
        }

        if (is_array($decoded['items'] ?? null)) {
            return self::formatTabularXmlDigest($decoded);
        }

        $stripped = self::stripEmptyJsonValues($decoded);

        return json_encode($stripped, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $trimmed;
    }

    /** @param array<mixed, mixed> $doc */
    private static function formatGsfxDigest(array $doc): string
    {
        $lines = ['# STRUCTURED_XML_DIGEST format=gsfx'];

        if (is_array($doc['passport'] ?? null)) {
            $kv = self::compactScalarKv($doc['passport']);
            if ($kv !== '') {
                $lines[] = '# PASSPORT '.$kv;
            }
        }

        /** @var array<string, true> $usedWorkTypes */
        $usedWorkTypes = [];
        /** @var array<string, true> $usedIndices */
        $usedIndices = [];
        $posLines = [];

        $walk = static function (array $chapters, string $prefix) use (&$walk, &$posLines, &$usedWorkTypes, &$usedIndices): void {
            foreach ($chapters as $chIdx => $chapter) {
                if (! is_array($chapter)) {
                    continue;
                }
                $chPath = $prefix === '' ? (string) ($chIdx + 1) : $prefix.'.'.($chIdx + 1);
                $caption = self::tsvCell($chapter['caption'] ?? '');
                $posLines[] = '## SECTION '.$chPath.($caption !== '' ? ' '.$caption : '');

                $positions = is_array($chapter['positions'] ?? null) ? $chapter['positions'] : [];
                foreach ($positions as $pIdx => $pos) {
                    if (! is_array($pos)) {
                        continue;
                    }
                    $wtId = self::tsvCell($pos['work_type_id'] ?? '');
                    if ($wtId !== '') {
                        $usedWorkTypes[$wtId] = true;
                    }
                    $idxCode = self::tsvCell($pos['index_code'] ?? '');
                    if ($idxCode !== '' && $idxCode !== '_') {
                        $usedIndices[$idxCode] = true;
                    }
                    if (is_array($pos['indices'] ?? null)) {
                        foreach ($pos['indices'] as $ic) {
                            $s = self::tsvCell($ic);
                            if ($s !== '') {
                                $usedIndices[$s] = true;
                            }
                        }
                    }

                    $extra = [];
                    if ($wtId !== '') {
                        $extra[] = 'wt='.$wtId;
                    }
                    if ($idxCode !== '' && $idxCode !== '_') {
                        $extra[] = 'idx='.$idxCode;
                    }
                    if (is_array($pos['price_base_parts'] ?? null)) {
                        $pbp = self::compactScalarKv($pos['price_base_parts']);
                        if ($pbp !== '') {
                            $extra[] = 'pb_parts={'.$pbp.'}';
                        }
                    }
                    if (is_array($pos['price_curr_parts'] ?? null)) {
                        $pcp = self::compactScalarKv($pos['price_curr_parts']);
                        if ($pcp !== '') {
                            $extra[] = 'pc_parts={'.$pcp.'}';
                        }
                    }
                    if (is_array($pos['coefficients'] ?? null) && $pos['coefficients'] !== []) {
                        $extra[] = 'coeff='.self::compactInlineJson($pos['coefficients']);
                    }

                    $loc = 'xml:gsfx:ch:'.$chPath.':p:'.($pIdx + 1);
                    $posLines[] = rtrim(implode("\t", [
                        $loc,
                        self::tsvCell($pos['number'] ?? ''),
                        self::tsvCell($pos['code'] ?? ''),
                        self::tsvCell($pos['name'] ?? ''),
                        self::tsvCell($pos['unit'] ?? ''),
                        self::tsvCell($pos['quantity'] ?? ''),
                        self::tsvCell($pos['price_base'] ?? ''),
                        self::tsvCell($pos['price_curr'] ?? ''),
                        implode(' ', $extra),
                    ]), "\t");

                    $resources = is_array($pos['resources'] ?? null) ? $pos['resources'] : [];
                    foreach ($resources as $res) {
                        if (! is_array($res)) {
                            continue;
                        }
                        $rIdx = self::tsvCell($res['index_code'] ?? '');
                        if ($rIdx !== '') {
                            $usedIndices[$rIdx] = true;
                        }
                        $rExtra = [];
                        if ($rIdx !== '') {
                            $rExtra[] = 'idx='.$rIdx;
                        }
                        if (is_array($res['tzm2022'] ?? null)) {
                            $tzm = self::compactScalarKv($res['tzm2022']);
                            if ($tzm !== '') {
                                $rExtra[] = 'tzm={'.$tzm.'}';
                            }
                        }
                        $posLines[] = rtrim(implode("\t", [
                            '  R',
                            self::tsvCell($res['resource_type'] ?? ''),
                            self::tsvCell($res['code'] ?? ''),
                            self::tsvCell($res['name'] ?? ''),
                            self::tsvCell($res['unit'] ?? ''),
                            self::tsvCell($res['quantity'] ?? ''),
                            self::tsvCell($res['price_base'] ?? ''),
                            self::tsvCell($res['price_curr'] ?? ''),
                            implode(' ', $rExtra),
                        ]), "\t");
                    }
                }

                if (is_array($chapter['chapters'] ?? null) && $chapter['chapters'] !== []) {
                    $walk($chapter['chapters'], $chPath);
                }
            }
        };

        $walk(is_array($doc['chapters'] ?? null) ? $doc['chapters'] : [], '');

        if ($usedWorkTypes !== [] && is_array($doc['work_type_groups'] ?? null)) {
            $wtLines = [];
            foreach ($doc['work_type_groups'] as $group) {
                if (! is_array($group) || ! is_array($group['work_types'] ?? null)) {
                    continue;
                }
                foreach ($group['work_types'] as $wt) {
                    if (! is_array($wt)) {
                        continue;
                    }
                    $id = self::tsvCell($wt['id'] ?? '');
                    if ($id === '' || ! isset($usedWorkTypes[$id])) {
                        continue;
                    }
                    $wtLines[] = implode("\t", [
                        $id,
                        self::tsvCell($wt['caption'] ?? ''),
                        'nr='.self::tsvCell($wt['nacl_curr'] ?? $wt['nacl'] ?? ''),
                        'sp='.self::tsvCell($wt['plan_curr'] ?? $wt['plan'] ?? ''),
                    ]);
                }
            }
            if ($wtLines !== []) {
                $lines[] = "# WORK_TYPES id\tcaption\tnr\tsp";
                array_push($lines, ...$wtLines);
            }
        }

        if ($usedIndices !== [] && is_array($doc['index_catalog'] ?? null)) {
            $idxLines = [];
            foreach (['positions', 'resources'] as $bucket) {
                if (! is_array($doc['index_catalog'][$bucket] ?? null)) {
                    continue;
                }
                foreach ($doc['index_catalog'][$bucket] as $code => $entry) {
                    $codeStr = (string) $code;
                    if (! isset($usedIndices[$codeStr]) || ! is_array($entry)) {
                        continue;
                    }
                    $kv = self::compactScalarKv($entry, ['code', 'caption']);
                    if ($kv !== '') {
                        $idxLines[] = $codeStr."\t".$kv;
                    }
                }
            }
            if ($idxLines !== []) {
                $lines[] = "# INDICES code\tvalues";
                array_push($lines, ...array_values(array_unique($idxLines)));
            }
        }

        if (is_array($doc['coefficients'] ?? null) && $doc['coefficients'] !== []) {
            $lines[] = '# COEFFICIENTS '.self::compactInlineJson($doc['coefficients']);
        }

        $lines[] = "# POSITIONS loc\tpos\tcode\tname\tunit\tqty\tprice_base\tprice_curr\textra";
        array_push($lines, ...$posLines);

        if (is_array($doc['add_zatr_glavas'] ?? null)) {
            $azLines = [];
            foreach ($doc['add_zatr_glavas'] as $az) {
                if (! is_array($az) || ! is_array($az['items'] ?? null) || $az['items'] === []) {
                    continue;
                }
                $azLines[] = 'glava='.self::tsvCell($az['glava'] ?? '')."\t".self::compactInlineJson($az['items']);
            }
            if ($azLines !== []) {
                $lines[] = '# ADD_ZATR';
                array_push($lines, ...$azLines);
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<mixed, mixed> $doc */
    private static function formatTabularXmlDigest(array $doc): string
    {
        $family = is_string($doc['schema_family'] ?? null) ? $doc['schema_family'] : 'structured_xml';
        $prefix = str_starts_with($family, 'gge') ? 'xml:gge' : 'xml:arps';

        $headerParts = ['format='.$family];
        foreach (['schema_version', 'guid'] as $k) {
            $v = self::tsvCell($doc[$k] ?? '');
            if ($v !== '') {
                $headerParts[] = $k.'='.$v;
            }
        }
        $lines = ['# STRUCTURED_XML_DIGEST '.implode(' ', $headerParts)];

        if (is_array($doc['passport'] ?? null)) {
            $kv = self::compactScalarKv($doc['passport']);
            if ($kv !== '') {
                $lines[] = '# PASSPORT '.$kv;
            }
        }

        $rawSections = is_array($doc['sections'] ?? null) ? $doc['sections'] : [];
        if ($rawSections !== []) {
            $lines[] = "# SECTIONS idx\tnum\tname\tprices";
            foreach ($rawSections as $sIdx => $sec) {
                if (! is_array($sec)) {
                    continue;
                }
                $prices = is_array($sec['section_price'] ?? null) ? self::compactScalarKv($sec['section_price']) : '';
                $lines[] = rtrim(implode("\t", [
                    (string) $sIdx,
                    self::tsvCell($sec['num'] ?? ''),
                    self::tsvCell($sec['name'] ?? ''),
                    $prices,
                ]), "\t");
            }
        }

        $lines[] = "# ITEMS loc\tkind\tpos\tcode\tname\tunit\tqty\tprice_base\tprice_curr\toverhead\tprofit\textra";
        $lastSectionKey = null;
        $rawItems = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        foreach ($rawItems as $iIdx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $secIdx = is_int($item['section_index'] ?? null) ? (string) $item['section_index'] : '';
            $secNum = self::tsvCell($item['section_num'] ?? '');
            $secName = self::tsvCell($item['section_name'] ?? '');
            $secKey = $secIdx.'|'.$secNum.'|'.$secName;
            if ($secKey !== '||' && $secKey !== $lastSectionKey) {
                $label = trim(($secNum !== '' ? $secNum.'. ' : '').$secName);
                $lines[] = '## SECTION '.($secIdx !== '' ? $secIdx : '-').($label !== '' ? ' '.$label : '');
                $lastSectionKey = $secKey;
            }

            $itemPrefix = self::tsvCell($item['prefix'] ?? '');
            $itemCode = self::tsvCell($item['code'] ?? '');
            $fullCode = ($itemPrefix !== '' && $itemCode !== '' && ! str_starts_with($itemCode, $itemPrefix))
                ? $itemPrefix.' '.$itemCode
                : ($itemCode !== '' ? $itemCode : $itemPrefix);

            $qty = self::tsvCell($item['quantity_total'] ?? $item['quantity'] ?? '');
            $priceBase = self::tsvCell($item['price_base'] ?? '');
            $priceCurr = self::tsvCell($item['price_cur'] ?? $item['price_curr'] ?? $item['total_direct_cost'] ?? '');
            $overhead = self::tsvCell($item['overheads_price_cur'] ?? $item['overhead'] ?? '');
            $profit = self::tsvCell($item['profits_price_cur'] ?? $item['profit'] ?? '');

            $extra = [];
            if (($item['is_deductible'] ?? false) === true) {
                $extra[] = 'ded=1';
            }
            foreach ([
                'quantity_formula' => 'qf',
                'direct_cost' => 'dc',
                'labor_costs' => 'lc',
                'machinist_labor_costs' => 'mlc',
                'labor_workers' => 'lw',
                'labor_machinists' => 'lm',
                'node_seq' => 'seq',
                'parent_seq' => 'pseq',
                'depth' => 'depth',
            ] as $field => $short) {
                $val = self::tsvCell($item[$field] ?? '');
                if ($val !== '') {
                    $extra[] = $short.'='.$val;
                }
            }

            $loc = $prefix.':sec:'.($secIdx !== '' ? $secIdx : '0').':item:'.($iIdx + 1);
            $lines[] = rtrim(implode("\t", [
                $loc,
                self::tsvCell($item['kind'] ?? 'item'),
                self::tsvCell($item['num'] ?? ''),
                $fullCode,
                self::tsvCell($item['name'] ?? ''),
                self::tsvCell($item['unit'] ?? ''),
                $qty,
                $priceBase,
                $priceCurr,
                $overhead,
                $profit,
                implode(' ', $extra),
            ]), "\t");

            $resources = is_array($item['resources'] ?? null) ? $item['resources'] : [];
            foreach ($resources as $res) {
                if (! is_array($res)) {
                    continue;
                }
                $rExtra = [];
                if (($res['is_deductible'] ?? false) === true) {
                    $rExtra[] = 'ded=1';
                }
                foreach ([
                    'price_per_unit_base' => 'ppub',
                    'price_per_unit_cur' => 'ppuc',
                    'transport_cost' => 'tc',
                    'zsr_cost' => 'zc',
                    'quantity_formula' => 'qf',
                ] as $rField => $rShort) {
                    $rVal = self::tsvCell($res[$rField] ?? '');
                    if ($rVal !== '') {
                        $rExtra[] = $rShort.'='.$rVal;
                    }
                }
                $lines[] = rtrim(implode("\t", [
                    '  R',
                    self::tsvCell($res['resource_type'] ?? ''),
                    self::tsvCell($res['num'] ?? ''),
                    self::tsvCell($res['code'] ?? ''),
                    self::tsvCell($res['name'] ?? ''),
                    self::tsvCell($res['unit'] ?? ''),
                    self::tsvCell($res['quantity_total'] ?? $res['quantity'] ?? ''),
                    self::tsvCell($res['price_base'] ?? ''),
                    self::tsvCell($res['price_cur'] ?? $res['price_curr'] ?? ''),
                    implode(' ', $rExtra),
                ]), "\t");
            }
        }

        foreach (['totals', 'summary'] as $tailKey) {
            if (is_array($doc[$tailKey] ?? null) && $doc[$tailKey] !== []) {
                $lines[] = '# '.strtoupper($tailKey).' '.self::compactInlineJson($doc[$tailKey]);
            }
        }

        return implode("\n", $lines);
    }

    private static function tsvCell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return '';
        }
        $str = trim((string) $value);
        if ($str === '') {
            return '';
        }

        return preg_replace('/[\t\r\n]+/', ' ', $str) ?? $str;
    }

    /**
     * @param  array<mixed, mixed>  $map
     * @param  list<string>  $skipKeys
     */
    private static function compactScalarKv(array $map, array $skipKeys = []): string
    {
        $parts = [];
        foreach ($map as $k => $v) {
            if (! is_string($k) || in_array($k, $skipKeys, true)) {
                continue;
            }
            $cell = self::tsvCell($v);
            if ($cell !== '') {
                $parts[] = $k.'='.$cell;
            }
        }

        return implode(' ', $parts);
    }

    private static function compactInlineJson(mixed $value): string
    {
        $encoded = json_encode(self::stripEmptyJsonValues($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? (preg_replace('/[\t\r\n]+/', ' ', $encoded) ?? $encoded) : '';
    }

    private static function stripEmptyJsonValues(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $cleaned = self::stripEmptyJsonValues($item);
                if ($cleaned !== null && $cleaned !== '' && $cleaned !== []) {
                    $out[] = $cleaned;
                }
            }

            return $out;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if ($k === 'unmapped') {
                continue;
            }
            $cleaned = self::stripEmptyJsonValues($v);
            if ($cleaned !== null && $cleaned !== '' && $cleaned !== []) {
                $out[$k] = $cleaned;
            }
        }

        return $out;
    }

    private function composeRepairSystem(string $baseSystem): string
    {
        try {
            $container = Container::getInstance();
            $prompts = $this->prompts ?? ($container->bound(PromptComposer::class) ? $container->make(PromptComposer::class) : null);
            $promptRead = $this->promptRead ?? ($container->bound(PromptReadRepository::class) ? $container->make(PromptReadRepository::class) : null);
            $scopes = $this->scopes ?? ($container->bound(PromptScopeRegistry::class) ? $container->make(PromptScopeRegistry::class) : null);
            if ($prompts !== null && $promptRead !== null && $scopes !== null) {
                $step = $scopes->promptStepFor(AiDocumentType::Estimate, ReaskPolicy::REPAIR_PROMPT_STEP);
                $resolved = $promptRead->activeForSteps($step->compositionChain(), $step->documentTypeScope());
                $composed = $prompts->compose($step, resolvedPrompts: $resolved);
                if ($composed->systemPart !== '') {
                    return $baseSystem."\n\n".$composed->systemPart;
                }
            }
        } catch (\Throwable) {
            // Fall through to compact inline repair instruction if optional DB prompts are unavailable.
        }

        return $baseSystem."\n\nВыполни точечный ремонт (`extraction:repair`) только проблемного раздела по JSON-diff, без подгонки чисел.";
    }

    /** @param array<string, mixed> $repairPayload */
    private function composeRepairUser(string $baseUser, array $repairPayload): string
    {
        return $baseUser."\n\nРЕЖИМ ТОЧЕЧНОГО РЕМОНТА (extraction:repair):\n".CanonicalJson::encode($repairPayload);
    }

    private function composeSecondOpinionSystem(string $baseSystem): string
    {
        return $baseSystem."\n\nВыполни независимую полную проверку и извлечение смет (`extraction:second_opinion`) напрямую по прикреплённому документу без подгонки чисел.";
    }

    /** @param array<string, mixed> $diagnosticPayload */
    private function composeSecondOpinionUser(string $baseUser, array $diagnosticPayload): string
    {
        return $baseUser."\n\nРЕЖИМ НЕЗАВИСИМОЙ ВТОРОЙ ПРОВЕРКИ (extraction:second_opinion): "
            ."прочитай прикреплённый файл заново и верни полный канонический JSON без пропусков. Диагностика первичного прогона для сверки:\n"
            .CanonicalJson::encode($diagnosticPayload);
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  list<VerificationResult>  $verifications
     * @return array<string, mixed>
     */
    private function buildSecondOpinionDiagnosticPayload(array $canonical, array $verifications): array
    {
        $issues = [];
        foreach ($verifications as $idx => $verification) {
            if ($verification->status === EstimateValidationStatus::Valid && ! $verification->hasMonetaryDiscrepancy()) {
                continue;
            }
            $estimates = is_array($canonical['estimates'] ?? null) ? $canonical['estimates'] : [];
            $estimateEntry = is_array($estimates[$idx] ?? null) ? $estimates[$idx] : [];
            $issues[] = [
                'estimate_ordinal' => $estimateEntry['ordinal'] ?? ($idx + 1),
                'status' => $verification->status->value,
                'grand_total_delta' => $verification->grandTotalDelta,
                'anomalous_row_indexes' => array_slice($verification->anomalousRowIndexes, 0, 25),
                'diagnostic_codes' => array_values(array_unique(array_map(
                    static fn ($d): string => $d->code,
                    $verification->diagnostics,
                ))),
            ];
        }

        return ['issues' => $issues];
    }

    private function resolveEscalationTarget(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $primary,
        bool $requireSubscriptionIfZeroBudget,
    ): ?PinnedLlmContext {
        $requests = $this->requests ?? app(AnalysisRequestRepository::class);
        $stored = $requests->readDocumentRoutingInputs($run->documentVersionId);

        return ($this->escalationSelector ?? new EscalationTargetSelector)->resolveExtractionEscalation(
            primary: $primary,
            docType: $stored['doc_type'] ?? 'estimate',
            attachedMode: true,
            requiresRawPdfVision: $stored['requires_raw_pdf_vision'] ?? false,
            estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
            pageCount: $stored['page_count'] ?? 1,
            documentVersionId: $run->documentVersionId,
            requireSubscriptionIfZeroBudget: $requireSubscriptionIfZeroBudget,
        );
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
        $rawTargets = is_array($repairPayload['targets'] ?? null) ? $repairPayload['targets'] : [];
        if ($rawTargets === []) {
            return $baseCanonical;
        }

        /** @var array<int, list<array<string, mixed>>> $targetsByOrdinal */
        $targetsByOrdinal = [];
        foreach ($rawTargets as $t) {
            if (! is_array($t)) {
                continue;
            }
            $ordinal = is_int($t['estimate_ordinal'] ?? null) && $t['estimate_ordinal'] >= 1 ? $t['estimate_ordinal'] : 1;
            $targetsByOrdinal[$ordinal][] = $this->toStringKeyedArray($t);
        }

        $baseEstimates = array_values((array) ($baseCanonical['estimates'] ?? []));
        $repairEstimates = array_values((array) ($repairCanonical['estimates'] ?? []));
        $repairsByOrdinal = [];
        foreach ($repairEstimates as $estimate) {
            if (is_array($estimate) && is_int($estimate['ordinal'] ?? null)) {
                $repairsByOrdinal[$estimate['ordinal']] = $estimate;
            }
        }
        $mergedEstimates = [];

        foreach ($baseEstimates as $baseEstimate) {
            if (! is_array($baseEstimate)) {
                continue;
            }
            $ordinal = $baseEstimate['ordinal'] ?? null;
            if (! is_int($ordinal)) {
                $mergedEstimates[] = $baseEstimate;

                continue;
            }
            $ordinalTargets = $targetsByOrdinal[$ordinal] ?? [];
            if ($ordinalTargets === []) {
                // Keep untargeted estimates untouched.
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $repairEstimate = $repairsByOrdinal[$ordinal] ?? null;
            if ($repairEstimate === null) {
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $baseRows = array_values(array_filter((array) ($baseEstimate['rows'] ?? []), 'is_array'));
            $repairRows = array_values(array_filter((array) ($repairEstimate['rows'] ?? []), 'is_array'));

            $authorizedRowIndexes = [];
            $authorizedSectionNorms = [];
            $indexedSections = [];
            $includeRootTotals = false;

            foreach ($ordinalTargets as $target) {
                $sectionId = is_string($target['section_id'] ?? null) ? trim($target['section_id']) : '';
                $sectionIdentity = is_string($target['section_identity'] ?? null) ? trim($target['section_identity']) : '';
                $identity = null;
                if (preg_match('/^estimate:(\d+):(.+)$/sD', $sectionIdentity, $m) === 1) {
                    if ((int) $m[1] !== $ordinal) {
                        continue;
                    }
                    $identity = $this->normalizeSectionKey($m[2]);
                }
                if ($identity !== null && preg_match('/^ks3:(\d+)$/D', $identity, $ks3) === 1) {
                    $index = (int) $ks3[1];
                    if (in_array($index, (array) ($target['anomalous_row_indexes'] ?? []), true)) {
                        $authorizedRowIndexes[$index] = true;
                    }

                    continue;
                }
                $rowIndexes = array_filter((array) ($target['anomalous_row_indexes'] ?? []), 'is_int');
                if ($identity !== null && preg_match('/^section:\d+:/', $identity) === 1) {
                    $indexedSections[$identity] = $rowIndexes === [] ? 0 : max($rowIndexes);
                    $authorizedSectionNorms[$identity] = true;

                    continue;
                }

                // В одной смете могут быть одновременно позиции до первого заголовка и именованные разделы.
                // Разрешение на замену целого раздела не даёт права менять строку по одному лишь номеру.
                $root = $sectionId === 'root' || $identity === 'root';
                if ($root || $identity === 'ks3:footer' || ($identity !== null && str_starts_with($identity, 'section:root:'))
                    || ($identity === null && $sectionId === '')) {
                    $includeRootTotals = $includeRootTotals || $root;
                    foreach ($rowIndexes as $rowIdx) {
                        $authorizedRowIndexes[$rowIdx] = true;
                    }
                } elseif ($identity !== null) {
                    $authorizedSectionNorms[$identity] = true;
                } elseif ($sectionId !== '') {
                    $authorizedSectionNorms[$this->normalizeSectionKey($sectionId)] = true;
                }
            }

            // Build section-matched or index-matched replacements from `$repairRows`.
            // When rows carry explicit `section_title`/`section_id`, match strictly on those fields;
            // otherwise (standard v2 schema without `section_title`), track sections via `row_type === 'section_header'` (`name`).
            $hasExplicitSectionField = $this->rowsCarryExplicitSectionTitle($baseRows) || $this->rowsCarryExplicitSectionTitle($repairRows);
            $repairSectionKeys = $this->indexedSectionKeys($repairRows, $indexedSections);
            $baseSectionKeys = $this->indexedSectionKeys($baseRows, $indexedSections);
            $repairByRowIndex = [];
            $repairBySection = [];
            $activeRepairSection = '';
            foreach ($repairRows as $offset => $rRow) {
                if (is_int($rRow['row_index'] ?? null)) {
                    $repairByRowIndex[(int) $rRow['row_index']] = $rRow;
                }
                $rSection = $repairSectionKeys[$offset] ?? $this->resolveRowSectionNorm($rRow, $activeRepairSection, useHeaderFallback: ! $hasExplicitSectionField);
                if ($rSection !== '') {
                    $repairBySection[$rSection][] = $rRow;
                }
            }

            $mergedRows = [];
            $replacedSections = [];
            $activeBaseSection = '';

            foreach ($baseRows as $offset => $bRow) {
                $bIdx = is_int($bRow['row_index'] ?? null) ? (int) $bRow['row_index'] : null;
                $bSectionNorm = $baseSectionKeys[$offset] ?? $this->resolveRowSectionNorm($bRow, $activeBaseSection, useHeaderFallback: ! $hasExplicitSectionField);
                $inTargetedSection = $bSectionNorm !== '' && isset($authorizedSectionNorms[$bSectionNorm]);

                if ($inTargetedSection) {
                    if (! isset($replacedSections[$bSectionNorm])) {
                        $replacementSlice = $repairBySection[$bSectionNorm] ?? [];
                        if ($indexedSections === [] && $replacementSlice === [] && $repairBySection === [] && count($authorizedSectionNorms) === 1 && count($repairEstimates) === 1 && $repairRows !== []) {
                            // Repair returned a sub-slice containing only the targeted section without section_title repetition.
                            $replacementSlice = $repairRows;
                        }
                        if ($replacementSlice !== [] && (! isset($indexedSections[$bSectionNorm]) || count($replacementSlice) > 1)) {
                            $replacedSections[$bSectionNorm] = true;
                            foreach ($replacementSlice as $repRow) {
                                $mergedRows[] = $repRow;
                            }

                            continue;
                        }
                    } else {
                        // Already spliced the replacement slice for this section.
                        continue;
                    }
                    $mergedRows[] = $bRow;

                    continue;
                }

                if ($bIdx !== null && isset($authorizedRowIndexes[$bIdx]) && isset($repairByRowIndex[$bIdx])) {
                    $mergedRows[] = $repairByRowIndex[$bIdx];

                    continue;
                }

                $mergedRows[] = $bRow;
            }

            // Append any newly restored section rows if the targeted section had 0 rows in baseCanonical.
            foreach ($authorizedSectionNorms as $secNorm => $_) {
                if (! isset($indexedSections[$secNorm]) && ! isset($replacedSections[$secNorm]) && isset($repairBySection[$secNorm])) {
                    foreach ($repairBySection[$secNorm] as $repRow) {
                        $mergedRows[] = $repRow;
                    }
                }
            }

            $updatedEstimate = $baseEstimate;
            $updatedEstimate['rows'] = $mergedRows;
            if ($includeRootTotals && is_array($repairEstimate['totals'] ?? null) && $repairEstimate['totals'] !== []) {
                $updatedEstimate['totals'] = $repairEstimate['totals'];
            }
            $mergedEstimates[] = $updatedEstimate;
        }

        $baseCanonical['estimates'] = $mergedEstimates;

        return $baseCanonical;
    }

    /**
     * Заголовки с одинаковым текстом различает row_index, закреплённый в EstimateArithmeticVerifier.
     * Подраздел заканчивается на его subtotal, последующие строки относятся к родительскому разделу.
     *
     * @param  list<array<mixed, mixed>>  $rows
     * @param  array<string, int>  $targets
     * @return array<int, string>
     */
    private function indexedSectionKeys(array $rows, array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $keys = [];
        $key = null;
        $subsectionEnd = null;
        foreach ($rows as $offset => $row) {
            $index = $row['row_index'] ?? null;
            if (! is_int($index)) {
                continue;
            }
            if ($subsectionEnd !== null && $index > $subsectionEnd) {
                $key = null;
                $subsectionEnd = null;
            }
            $type = $row['row_type'] ?? null;
            if ($type === 'section_header' || ($type === 'subsection_header' && ($key === null || $subsectionEnd !== null))) {
                $name = is_string($row['name'] ?? null) ? $this->normalizeSectionKey($row['name']) : '';
                $candidate = "section:{$index}:{$name}";
                if (isset($targets[$candidate])) {
                    $key = $candidate;
                    $subsectionEnd = $type === 'subsection_header' ? $targets[$candidate] : null;
                } else {
                    $key = null;
                    $subsectionEnd = null;
                }
            }
            if ($key !== null) {
                $keys[$offset] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @return array<string, mixed>
     */
    private function toStringKeyedArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<mixed, mixed>>  $rows
     */
    private function rowsCarryExplicitSectionTitle(array $rows): bool
    {
        foreach ($rows as $row) {
            if (is_string($row['section_title'] ?? null) && trim($row['section_title']) !== '') {
                return true;
            }
            if (is_string($row['section_id'] ?? null) && trim($row['section_id']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the normalized section key for a row, supporting both explicit `section_title`/`section_id`
     * and the canonical v2/v3 layout where sections begin at `row_type === 'section_header'` (`name`).
     *
     * @param  array<mixed, mixed>  $row
     */
    private function resolveRowSectionNorm(array $row, string &$activeSectionNorm, bool $useHeaderFallback = true): string
    {
        foreach (['section_title', 'section_id'] as $explicitKey) {
            if (is_string($row[$explicitKey] ?? null) && trim($row[$explicitKey]) !== '') {
                $norm = $this->normalizeSectionKey($row[$explicitKey]);
                if ($norm !== '') {
                    $activeSectionNorm = $norm;

                    return $norm;
                }
            }
        }

        if (! $useHeaderFallback) {
            return '';
        }

        $rowType = is_string($row['row_type'] ?? null) ? $row['row_type'] : null;
        if ($rowType === 'section_header') {
            $headerTitle = is_string($row['name'] ?? null) ? $row['name'] : '';
            $norm = $this->normalizeSectionKey($headerTitle);
            if ($norm !== '') {
                $activeSectionNorm = $norm;
            }
        }

        return $activeSectionNorm;
    }

    private function normalizeSectionKey(string $title): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }

    private function prepareAttachedRepairUpperBound(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        string $system,
        string $user,
        VerificationResult $verification,
    ): ?string {
        try {
            $connection = $this->connections->for($llmContext);
            $upperBound = EstimateBcMath::parse($connection->pricing->upperBound);
            if ($upperBound === null) {
                return null;
            }
            if ($verification->repairTargets === [] && ! $verification->hasMonetaryDiscrepancy()) {
                return '0.00000000';
            }

            return bcadd($upperBound, '0', 8);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveContextBuilder(): VerificationContextBuilder
    {
        if ($this->contextBuilder !== null) {
            return $this->contextBuilder;
        }
        try {
            return Container::getInstance()->make(VerificationContextBuilder::class);
        } catch (\Throwable) {
            return new VerificationContextBuilder;
        }
    }

    private function analysisTrack(AnalysisRunSnapshot $run): ?string
    {
        return $this->inputs->analysisTrack($run->id->value);
    }

    private function journal(): AnalysisAttemptJournal
    {
        return $this->journal ?? app(AnalysisAttemptJournal::class);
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
            if ($llmContext?->provider !== 'agenthub' && ! $this->journal()->hasSandbox($run->id->value)) {
                return;
            }
        } elseif ($this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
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
            event: $invalidRecipe ? 'stage_blocked' : 'stage_failure',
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

        $this->journal()->recordSafely(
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
