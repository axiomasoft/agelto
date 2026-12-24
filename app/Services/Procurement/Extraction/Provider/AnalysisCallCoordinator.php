<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\ProviderCheckpointSync;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\FileAssetState;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\Execution\UploadEscalationMode;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Analysis\Recovery\LogicalRetry;
use App\Services\Procurement\Analysis\Recovery\ProviderEvidenceRetention;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Str;

/** Cross-domain transaction owner. Financial authorization grants no HTTP capability. */
final readonly class AnalysisCallCoordinator
{
    public function __construct(
        private AuthorityRepository $authority,
        private SubjectLockResolver $subjects,
        private AnalysisRepository $analyses,
        private AnalysisRequestRepository $mapping,
        private RequestLedger $ledger,
        private ProcessTransaction $transactions,
        private RequestRepository $requests,
        private WorkStoreRepository $works,
        private AnalysisPlanRepository $plans,
    ) {}

    /** Save a proved safe retry directive without changing business state or granting another send. */
    public function pinKnownRetry(ExecutionLease $lease, AuthorizedProviderOperation $operation, ?ExecutionContext $execution = null): ?string
    {
        $snapshot = $this->authority->readAuthoritySnapshot($lease->workId);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw LeaseLost::forWork($lease->workId->value->value);
        }

        $synced = null;
        $hold = $this->transactions->run(function () use ($lease, $operation, $snapshot, &$synced): ?string {
            $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
            if (! $prefix instanceof LockedPrefix || $prefix->work->string('state') !== WorkState::Running->value
                || $prefix->work->int('generation') !== $lease->generation || $prefix->work->nullableString('owner_token') !== $lease->token->value
                || $prefix->work->bool('lease_expired') || $snapshot->inputHash != $lease->inputHash
                || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
                || $prefix->group?->nullableString('attempt_id') !== $lease->attemptId->value) {
                throw LeaseLost::forWork($lease->workId->value->value);
            }
            if ($this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                throw LeaseLost::forWork($lease->workId->value->value);
            }
            $call = $this->requests->lock($this->requests->get($operation->physicalCallId));
            $plan = $this->works->lockedCheckpoint($prefix->work)?->providerRecoveryPlan;
            $mapping = $this->mapping->active($lease->workId);
            if ($call->authorization != $operation || ! $plan instanceof ProviderRecoveryPlan
                || $mapping?->physicalCallId !== $operation->physicalCallId
                || $plan->physicalCallId->value !== $operation->physicalCallId) {
                throw new OperationDenied(OperationDenialCode::UnsafeProviderRetry->value);
            }
            // После обрыва между authorize и claim закрываем резерв под теми же блокировками, что и при отправке.
            if (! $call->claimed && $call->outcome === null) {
                $this->requests->interruptLocked($call);
                $call = $this->requests->get($operation->physicalCallId);
            }
            if (ProviderCallOutcome::parse($call->outcome)?->notSentOrNonBillable() !== true) {
                throw new OperationDenied(OperationDenialCode::UnsafeProviderRetry->value);
            }
            $synced = $this->works->pinProviderOperationLocked($lease, new ProviderRecoveryPlan(ProviderRecoveryMode::KnownRetryEligible,
                $plan->logicalRequestId, $plan->physicalCallId, $plan->purpose, null, $plan->expectedInputHash, $plan->recipeHash, $plan->requestEpoch));

            return ! $prefix->controlsEnabled ? OperationDenialCode::Paused->value : (! $prefix->handlerHealthy ? OperationDenialCode::HandlerHold->value : null);
        });
        $this->applyCheckpointSync($execution, $synced);

        return $hold;
    }

    /** @param (\Closure(AuthorizedProviderOperation): void)|null $afterAuthorize */
    public function authorize(ExecutionLease $lease, ProcessUuid $runId, ProviderOperationPlan $plan, string $periodId, ?ProviderWireRequest $wire = null, ?\Closure $afterAuthorize = null, ?ExecutionContext $execution = null): AuthorizedProviderOperation
    {
        $snapshot = $this->authority->readAuthoritySnapshot($lease->workId);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw LeaseLost::forWork($lease->workId->value->value);
        }

        if ($wire !== null) {
            app(ProxyPool::class)->acquire($lease);
        }
        $ids = ProviderOperationIds::allocate();
        $linkId = new ProcessUuid((string) Str::uuid());

        $synced = null;
        $operation = $this->transactions->run(function () use ($lease, $runId, $plan, $periodId, $snapshot, $ids, $linkId, $wire, $afterAuthorize, &$synced): AuthorizedProviderOperation {
            $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
            if (! $prefix instanceof LockedPrefix || ! $prefix->intentActive
                || $prefix->work->string('state') !== WorkState::Running->value || $prefix->work->int('generation') !== $lease->generation
                || $prefix->work->nullableString('owner_token') !== $lease->token->value || $prefix->work->bool('lease_expired')
                || $snapshot->inputHash != $lease->inputHash || $snapshot->handler->handlerVersion !== $lease->handlerVersion
                || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value) || $prefix->group?->nullableString('attempt_id') !== $lease->attemptId->value
                || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                throw LeaseLost::forWork($lease->workId->value->value);
            }
            if (! $prefix->controlsEnabled) {
                throw new OperationDenied(OperationDenialCode::Paused->value);
            }
            if (! $prefix->handlerHealthy) {
                throw new OperationDenied(OperationDenialCode::HandlerHold->value);
            }
            $run = $this->analyses->getRun($runId);
            $generationPurpose = $plan->generation !== null ? TaskPurpose::fromPurpose($plan->generation->purpose) : null;
            try {
                if ($snapshot->input instanceof DocumentExtractionInput) {
                    $progress = $this->works->lockedCheckpoint($prefix->work)?->stageProgress;
                    if ($generationPurpose === TaskPurpose::ExtractTechSpecProposal || $progress instanceof DocumentExtractionProgress) {
                        $validProgress = $progress === null
                            || $progress instanceof DocumentExtractionProgress
                            || ($progress instanceof ExtractionProgress && $progress == new ExtractionProgress);
                        $expectedOrdinal = $progress instanceof DocumentExtractionProgress ? $progress->reaskOrdinal : 0;
                        $blockedReason = $progress instanceof DocumentExtractionProgress ? $progress->blockedReason : null;
                        if (! $validProgress
                            || $snapshot->input->analysisRunId != $runId
                            || $snapshot->input->recipeHash != $run->recipe->hash
                            || $plan->identity->purpose !== OperationPurpose::Generate
                            || $generationPurpose !== TaskPurpose::ExtractTechSpecProposal
                            || $blockedReason !== null
                            || $expectedOrdinal < 0
                            || $expectedOrdinal > DocumentExtractionProgress::MAX_REASK_ORDINAL
                            || $plan->identity->inputHash !== $run->techSpecProposalInputHash()->hex
                            || $plan->identity->semanticReaskOrdinal !== $expectedOrdinal
                            || $plan->identity->taskPurpose !== TaskPurpose::ExtractTechSpecProposal->value
                            || $plan->identity->targetIdentity !== null) {
                            throw new \InvalidArgumentException('Document extraction binding drift.');
                        }
                    } else {
                        $effectiveMode = $this->mapping->effectiveInputMode($run, $lease->workId);
                        $expectedOrdinal = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
                        $isAttachedSecondOpinion = $progress instanceof AttachedDocumentUpload && $progress->escalationMode === UploadEscalationMode::SecondOpinion->value;
                        $isAttachedRepair = $progress instanceof AttachedDocumentUpload && $progress->reaskCount > 0 && ! $isAttachedSecondOpinion;
                        $expectedTaskPurposes = match (true) {
                            $isAttachedSecondOpinion => [EscalatedPurpose::ExtractionSecondOpinion->value],
                            $isAttachedRepair => [TaskPurpose::Repair->value],
                            default => [TaskPurpose::AttachedFull->value, null],
                        };
                        $repairPayload = [];
                        if ($progress instanceof AttachedDocumentUpload && $progress->pendingRepairPayload !== null) {
                            foreach ($progress->pendingRepairPayload as $k => $v) {
                                $repairPayload[(string) $k] = $v;
                            }
                        }
                        $expectedTargetIdentity = match (true) {
                            $isAttachedSecondOpinion => 'second_opinion',
                            $isAttachedRepair && $repairPayload !== [] => SectionRepairTarget::payloadTargetIdentity($repairPayload),
                            default => null,
                        };
                        if ($snapshot->input->analysisRunId != $runId || $effectiveMode !== AnalysisInputMode::AttachedDocumentDialogue
                            || $plan->identity->inputHash !== $lease->inputHash->hex
                            || $expectedOrdinal < 0 || $expectedOrdinal > 1
                            || ($isAttachedRepair && $expectedTargetIdentity === null)
                            || ($isAttachedSecondOpinion && $expectedOrdinal !== 1)
                            || $plan->identity->semanticReaskOrdinal !== $expectedOrdinal
                            || ! in_array($plan->identity->taskPurpose, $expectedTaskPurposes, true)
                            || $plan->identity->targetIdentity !== $expectedTargetIdentity) {
                            throw new \InvalidArgumentException('Document extraction binding drift.');
                        }
                    }
                } elseif ($run->source === null || ! $snapshot->input instanceof ScreeningInput) {
                    $this->plans->plans($run);
                } elseif ($run->source->representationHash != $run->representationHash) {
                    throw new \InvalidArgumentException('Source hash drift.');
                }
            } catch (PublicationBlocked|\InvalidArgumentException $invalid) {
                throw new OperationDenied('analysis_source_plan_invalid', previous: $invalid);
            }
            $isScreeningSecondOpinion = $snapshot->input instanceof ScreeningInput && $plan->identity->taskPurpose === EscalatedPurpose::ScreeningSecondOpinion->value;
            if ($snapshot->input instanceof ScreeningInput) {
                $screeningRun = $this->analyses->forScreening($snapshot->input);
                $progress = $this->works->lockedCheckpoint($prefix->work)?->stageProgress;
                $progress = $progress instanceof ScreeningProgress ? $progress : null;
                $discovery = $generationPurpose === TaskPurpose::Discovery;
                $columnMapper = $generationPurpose === TaskPurpose::ColumnMapper;
                $range = $progress?->discovery?->pending[0] ?? ($run->source === null ? null : $run->initialDiscoveryRanges()[0]);
                $expectedHash = match (true) {
                    $columnMapper => $run->columnMapperInputHash()->hex,
                    $discovery && $range !== null => $run->discoveryInputHash($range)->hex,
                    $isScreeningSecondOpinion => $run->screeningSecondOpinionInputHash()->hex,
                    default => $run->screeningInputHash()->hex,
                };
                $expectedOrdinal = match (true) {
                    $columnMapper => $progress->columnMapperReaskOrdinal ?? 0,
                    $discovery => $progress?->discovery?->reasks[$expectedHash] ?? 0,
                    $isScreeningSecondOpinion => 0,
                    default => $progress->reaskOrdinal ?? 0,
                };
                $invalidColumnMapper = $columnMapper && ($progress?->result === null
                    || $progress->hybridExcelCompleted
                    || $progress->hybridExcelEscalated
                    || (new ScreeningPolicy)->decide($progress->result, $run->recipe->screening)->disposition !== ScreeningDisposition::Extract);
                $invalidSecondOpinion = $isScreeningSecondOpinion && ($progress?->result === null || $progress->secondOpinionAttempted);
                if ($screeningRun != $run
                    || $invalidColumnMapper
                    || $invalidSecondOpinion
                    || ($discovery && ($run->source === null || $progress?->result === null
                        || $progress->discovery?->pending === [] || (new ScreeningPolicy)->decide($progress->result, $run->recipe->screening)->disposition !== ScreeningDisposition::Extract))
                    || ($plan->identity->purpose === OperationPurpose::Generate && ($plan->identity->inputHash !== $expectedHash
                        || $plan->identity->semanticReaskOrdinal !== $expectedOrdinal
                        || (! $discovery && ! $columnMapper && ! $isScreeningSecondOpinion && $progress?->result !== null) || $progress?->blocked !== null))) {
                    throw new OperationDenied('analysis_screening_drift');
                }
            }
            if ($generationPurpose !== null && $snapshot->input instanceof ScreeningInput
                && ! in_array($generationPurpose, [TaskPurpose::Screening, TaskPurpose::Discovery, TaskPurpose::ColumnMapper], true)) {
                throw new OperationDenied('analysis_task_stage_mismatch');
            }
            if ($snapshot->input instanceof ExtractionWindowInput
                && $plan->identity->purpose === OperationPurpose::Generate) {
                $window = $this->analyses->windowFor($snapshot->input);
                $progress = $this->works->lockedCheckpoint($prefix->work)?->stageProgress;
                if ($progress !== null && ! $progress instanceof ExtractionProgress) {
                    throw new OperationDenied('analysis_progress_codec_drift');
                }
                $range = $progress?->checkpoint?->pending[0] ?? $window->range;
                $isRepair = $generationPurpose === TaskPurpose::Repair;
                $targetIdentity = $isRepair && is_array($progress?->repairPayload)
                    ? SectionRepairTarget::payloadTargetIdentity($progress->repairPayload)
                    : null;
                $expectedInputHash = $isRepair
                    ? $window->subrangeInputHash($range, TaskPurpose::Repair, $targetIdentity)->hex
                    : $window->subrangeInputHash($range)->hex;
                $ordinal = $isRepair
                    ? ($progress !== null ? $progress->repairAttempts : 0)
                    : ($progress?->reasks[$window->subrangeKey($range)->hex] ?? 0);
                // Повторно проверяем лимит под блокировкой до резервирования.
                if (($progress->calls ?? 0) >= $run->recipe->coverage->maxCallsPerWindow
                    || $plan->identity->inputHash !== $expectedInputHash
                    || $plan->identity->semanticReaskOrdinal !== $ordinal || $progress?->blocked !== null
                    || $progress?->checkpoint?->pending === []
                    || ($isRepair && ($progress?->repairPayload === null || $ordinal < 1 || $ordinal > 1
                        || $plan->identity->taskPurpose !== TaskPurpose::Repair->value
                        || $plan->identity->targetIdentity !== $targetIdentity))) {
                    throw new OperationDenied('analysis_subrange_drift');
                }
            }
            $contextScope = match (true) {
                $plan->identity->taskPurpose === EscalatedPurpose::ScreeningSecondOpinion->value => FailoverScope::ScreeningSecondOpinion->value,
                $plan->identity->taskPurpose === EscalatedPurpose::ExtractionSecondOpinion->value => FailoverScope::ExtractionSecondOpinion->value,
                $plan->identity->taskPurpose === TaskPurpose::Repair->value
                    && $snapshot->input instanceof DocumentExtractionInput
                    && $this->works->lockedCheckpoint($prefix->work)?->stageProgress instanceof AttachedDocumentUpload
                    && $this->works->lockedCheckpoint($prefix->work)->stageProgress->escalationMode === UploadEscalationMode::RepairEscalated->value => FailoverScope::ExtractionRepair->value,
                default => $generationPurpose,
            };
            $expectedLlm = $this->mapping->effectiveContext($run, $lease->workId, $contextScope);
            if ($run->recipe->hash->hex !== $plan->identity->recipeHash || $expectedLlm != $plan->context
                || ($plan->generation !== null && ! $run->recipe->tasks->matches($plan->generation))) {
                throw new OperationDenied('analysis_recipe_drift');
            }
            if ($plan->identity->replayIntentId !== $runId->value
                && $plan->identity->replayIntentId !== $this->mapping->effectiveReplayIntentId($runId, $lease->workId, $contextScope)
                && ! $this->mapping->isAuthorizedFilePollReplayIntent($runId, $lease->workId, $plan->identity)
                && ! LogicalRetry::approved($lease->workId, $plan->identity)
                && ! $this->requests->approvedReplay($plan->identity)) {
                throw new OperationDenied('replay_intent_not_authorized');
            }
            if (($snapshot->input instanceof DocumentExtractionInput || $snapshot->input instanceof ExtractionWindowInput)
                && $snapshot->input->repairKey !== null && $plan->identity->purpose === OperationPurpose::Generate) {
                $sealed = (new AssembledRepairRepository)->payload($snapshot->input);
                $saved = $this->works->lockedCheckpoint($prefix->work)?->stageProgress;
                $payload = $saved instanceof AttachedDocumentUpload ? $saved->pendingRepairPayload
                    : ($saved instanceof ExtractionProgress ? $saved->repairPayload : null);
                if ($plan->identity->taskPurpose !== TaskPurpose::Repair->value || $plan->identity->semanticReaskOrdinal !== 1
                    || $plan->identity->targetIdentity !== SectionRepairTarget::payloadTargetIdentity($sealed)
                    || $payload === null || CanonicalJson::hash($payload) !== CanonicalJson::hash($sealed)) {
                    throw new OperationDenied('analysis_subrange_drift');
                }
            }
            $settings = new SafeLlmSettings;
            $settings->assertSpendEnabled($plan->pricing->upperBound);
            if ($plan->identity->taskPurpose === TaskPurpose::Repair->value) {
                $limits = $settings->repairLimits();
                $reservation = $this->mapping->authorizeAndReserveRepair(
                    documentVersionId: $run->documentVersionId,
                    repairKey: $plan->identity->logicalKey,
                    primaryCostUsd: null,
                    repairUpperBoundUsd: $plan->pricing->upperBound,
                    maxReasks: $limits['attempts'],
                    budgetFraction: $limits['fraction'],
                    resolvePrimaryCost: true,
                );
                if (! $reservation['allowed']) {
                    throw new OperationDenied($reservation['reason']);
                }
            } elseif ($plan->identity->taskPurpose === EscalatedPurpose::ScreeningSecondOpinion->value || $plan->identity->taskPurpose === EscalatedPurpose::ExtractionSecondOpinion->value) {
                $opinionStage = $plan->identity->taskPurpose === EscalatedPurpose::ScreeningSecondOpinion->value ? 'screening' : 'extraction';
                if ($opinionStage === 'extraction' && ! AgentHubAsyncGeneration::isSubscriptionCliContext($plan->context)) {
                    throw new OperationDenied('second_opinion_subscription_required');
                }
                if (! $this->mapping->authorizeSecondOpinion($runId, $opinionStage, $lease->workId->value->value)) {
                    throw new OperationDenied('second_opinion_exhausted');
                }
            }
            $operation = $this->ledger->authorize($plan, $lease->attemptId->value, $lease->generation, $periodId, $ids, $wire, DocumentSpendScope::forVersion($run->documentVersionId)->value);
            if ($plan->identity->taskPurpose === TaskPurpose::Repair->value) {
                $this->mapping->recordRepairPhysicalCall($run->documentVersionId, $operation->physicalCallId);
            }
            $prior = $this->mapping->active($lease->workId);
            if ($prior !== null && $prior->physicalCallId !== $operation->physicalCallId) {
                $old = $this->requests->get($prior->physicalCallId);
                if ($old->authorization->logicalRequestId !== $operation->logicalRequestId
                    || ProviderCallOutcome::parse($old->outcome)?->notSentOrNonBillable() !== true) {
                    throw new OperationDenied('prior_operation_not_consumed');
                }
                $this->mapping->consumeLocked($lease->workId, $old->authorization->physicalCallId);
                $this->works->consumeProviderRetryLocked($lease->workId, $prefix->work, new ProcessUuid($old->authorization->physicalCallId));
            }
            $this->mapping->linkLocked($lease, $runId, $operation, $linkId);
            $synced = $this->works->pinProviderOperationLocked($lease, new ProviderRecoveryPlan(
                ProviderRecoveryMode::BlockedUnknown,
                new ProcessUuid($operation->logicalRequestId), new ProcessUuid($operation->physicalCallId),
                match ($plan->identity->purpose) {
                    OperationPurpose::Generate => ProviderOperationPurpose::Generation,
                    OperationPurpose::FileUpload => ProviderOperationPurpose::File,
                    OperationPurpose::Lookup, OperationPurpose::Delete, OperationPurpose::InputTokenCount => ProviderOperationPurpose::Lookup,
                    default => ProviderOperationPurpose::Cache,
                }, null, $lease->inputHash, $run->recipe->hash, $operation->requestEpoch));

            $afterAuthorize?->__invoke($operation);

            return $operation;
        });
        $this->applyCheckpointSync($execution, $synced);

        return $operation;
    }

    public function acceptAgentHubReceipt(ExecutionLease $lease, VerifiedReceipt $receipt, bool $consumeLinkage = false, ?ExecutionContext $execution = null): void
    {
        $synced = null;
        $this->withAgentHubSettlementAuthority($lease, $receipt->call, function (LockedPrefix $prefix) use ($lease, $receipt, $consumeLinkage, &$synced): void {
            $this->requests->acceptReceiptLocked($receipt);
            if ($consumeLinkage) {
                $physical = $receipt->call->authorization->physicalCallId;
                $this->mapping->consumeLocked($lease->workId, $physical);
                $synced = $this->works->clearSettledProviderOperationLocked($lease->workId, $prefix->work, new ProcessUuid($physical));
                ProviderEvidenceRetention::resumeExpiryLocked($physical);
            }
        });
        $this->applyCheckpointSync($execution, $synced);
    }

    public function consumeAgentHubLinkage(ExecutionLease $lease, VerifiedReceipt $receipt, ?ExecutionContext $execution = null): void
    {
        $synced = null;
        $this->withAgentHubSettlementAuthority($lease, $receipt->call, function (LockedPrefix $prefix) use ($lease, $receipt, &$synced): void {
            $physical = $receipt->call->authorization->physicalCallId;
            $this->mapping->consumeLocked($lease->workId, $physical);
            $synced = $this->works->clearSettledProviderOperationLocked($lease->workId, $prefix->work, new ProcessUuid($physical));
            ProviderEvidenceRetention::resumeExpiryLocked($physical);
        });
        $this->applyCheckpointSync($execution, $synced);
    }

    public function markAgentHubUnknown(ExecutionLease $lease, ProviderCall $call): void
    {
        $this->withAgentHubSettlementAuthority($lease, $call,
            fn (LockedPrefix $prefix) => $this->requests->interruptLocked($call));
    }

    /** Retire the last safe attempt and rotate its replay identity in the same transaction. */
    public function rotateCapacityRetry(ExecutionContext $execution, ProviderCall $call, TaskPurpose|string|null $scope): void
    {
        $lease = $execution->lease();
        $synced = null;
        $this->withAgentHubSettlementAuthority($lease, $call, function (LockedPrefix $prefix) use ($lease, $call, $scope, &$synced): void {
            $locked = $this->requests->lock($call);
            $physical = $locked->authorization->physicalCallId;
            if ($locked->outcome === ProviderCallOutcome::NOT_SENT) {
                // A proven pre-send failure has no receipt. Require its exact known-safe checkpoint.
                $synced = $this->works->consumeProviderRetryLocked($lease->workId, $prefix->work, new ProcessUuid($physical));
            } elseif ($locked->receiptHash !== null && ProviderCallOutcome::parse($locked->outcome)?->nonBillableReceipt() === true) {
                $synced = $this->works->clearSettledProviderOperationLocked($lease->workId, $prefix->work, new ProcessUuid($physical));
            } else {
                throw new OperationDenied(OperationDenialCode::UnsafeProviderRetry->value);
            }
            $this->mapping->consumeLocked($lease->workId, $physical);
            ProviderEvidenceRetention::resumeExpiryLocked($physical);
            $this->mapping->advanceCapacityRetryEpoch($lease->workId, $scope);
        });
        $this->applyCheckpointSync($execution, $synced);
    }

    public function consumeSettledOperation(ExecutionLease $lease, string $physicalCallId, ?ExecutionContext $execution = null): void
    {
        $call = $this->requests->get($physicalCallId);
        if ($call->receiptHash === null || $call->outcome === ReceiptOutcome::Unknown->value) {
            throw new \LogicException('Settled operation consumption requires finalized receipt.');
        }
        $synced = null;
        $this->withAgentHubSettlementAuthority($lease, $call, function (LockedPrefix $prefix) use ($lease, $physicalCallId, &$synced): void {
            $this->mapping->consumeLocked($lease->workId, $physicalCallId);
            $synced = $this->works->clearSettledProviderOperationLocked($lease->workId, $prefix->work, new ProcessUuid($physicalCallId));
            ProviderEvidenceRetention::resumeExpiryLocked($physicalCallId);
        });
        $this->applyCheckpointSync($execution, $synced);
    }

    public function settleFileAssetOperation(
        ExecutionLease $lease,
        ProviderCall $call,
        VerifiedReceipt $receipt,
        ProviderAssetManager $assetManager,
        ?ProcessUuid $runId = null,
        ?string $pollFileKeyHash = null,
        ?int $completedPollOrdinal = null,
        ?ExecutionContext $execution = null,
    ): ProviderFileAsset|ContextCacheAsset {
        $asset = $assetManager->prepareRecovery($receipt);
        $synced = null;
        $this->withAgentHubSettlementAuthority($lease, $call, function (LockedPrefix $prefix) use (
            $lease,
            $call,
            $receipt,
            $assetManager,
            $asset,
            $runId,
            $pollFileKeyHash,
            $completedPollOrdinal,
            &$synced,
        ): void {
            $assetManager->restoreLocked($asset, $receipt);
            if ($runId !== null && $pollFileKeyHash !== null && $asset instanceof ProviderFileAsset) {
                if ($asset->usable()) {
                    $this->mapping->clearFilePollOrdinal($runId, $lease->workId, $pollFileKeyHash);
                } elseif ($asset->state === FileAssetState::Processing->value && $completedPollOrdinal !== null) {
                    $this->mapping->advanceFilePollOrdinal($runId, $lease->workId, $pollFileKeyHash, $completedPollOrdinal);
                }
            }
            $physical = $call->authorization->physicalCallId;
            $this->mapping->consumeLocked($lease->workId, $physical);
            $synced = $this->works->clearSettledProviderOperationLocked($lease->workId, $prefix->work, new ProcessUuid($physical));
            ProviderEvidenceRetention::resumeExpiryLocked($physical);
        });
        $this->applyCheckpointSync($execution, $synced);

        return $asset;
    }

    private function applyCheckpointSync(?ExecutionContext $execution, ?ProviderCheckpointSync $synced): void
    {
        if ($execution !== null && $synced !== null) {
            $execution->syncCheckpoint($synced->checkpointSeq, $synced->checkpoint);
        }
    }

    /** @param \Closure(LockedPrefix): void $settle */
    private function withAgentHubSettlementAuthority(ExecutionLease $lease, ProviderCall $call, \Closure $settle): void
    {
        $snapshot = $this->authority->readAuthoritySnapshot($lease->workId);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw LeaseLost::forWork($lease->workId->value->value);
        }
        $this->transactions->run(function () use ($snapshot, $lease, $call, $settle): void {
            $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
            if (! $prefix instanceof LockedPrefix || $prefix->work->string('state') !== WorkState::Running->value || $prefix->work->bool('lease_expired')
                || $prefix->work->int('generation') !== $lease->generation || $prefix->work->nullableString('owner_token') !== $lease->token->value
                || $snapshot->inputHash != $lease->inputHash || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
                || $prefix->group?->nullableString('attempt_id') !== $lease->attemptId->value) {
                throw LeaseLost::forWork($lease->workId->value->value);
            }
            $link = $this->mapping->active($lease->workId);
            if ($link?->physicalCallId !== $call->authorization->physicalCallId || $link->expectedWorkInputHash != $lease->inputHash) {
                throw new OperationDenied(OperationDenialCode::ProviderReceiptIdentityDrift->value);
            }
            $settle($prefix);
        });
    }
}
