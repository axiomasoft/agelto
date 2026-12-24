<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Batch\DirectBatchDenial;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\RequestProfileCode;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Exceptions\Procurement\Network\OutboundOwnershipLost;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Transport\ProviderNetwork;
use App\Services\Procurement\Proxyma\Transport\RuntimePhysicalTransport;
use App\Support\Database\TransactionGuard;
use App\Support\Time\Monotonic;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use ControLlm\ProxymaBridge\Transport\ProxymaPreparedTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Application\Admission\AuthorityLocker;
use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\AuthorityLockTier;
use Proxyma\Domain\Admission\ReservationDeferred;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use SensitiveParameter;
use Throwable;

/**
 * Атомарный multi-work joint-send gate для оплачиваемого submit партии DirectBatch.
 */
final readonly class DirectBatchSendGate
{
    private const string PROFILE_CODE = RequestProfileCode::ProviderBatch->value;

    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchProcessWake $wake,
        private AuthorityRepository $authorities,
        private SubjectLockResolver $subjects,
        private AnalysisProviderConnections $connections,
        private SourceCatalogRepository $targets,
        private OutboundOperationRepository $operations,
        private ProcessTransaction $transactions,
        private RequestRepository $requests,
        private OutboundPolicy $outboundPolicy,
        private ControLlmOptions $llmOptions = new ControLlmOptions,
        private ?UrlPolicy $urls = null,
    ) {}

    public function submit(
        string $batchId,
        ?string $submitAttemptId = null,
        #[SensitiveParameter] ?string $apiKey = null,
        ?UrlPolicy $urlPolicy = null,
    ): ProviderTransportOutcome {
        TransactionGuard::forbidActive('DirectBatch send gate');

        $submitAttemptId ??= (string) Str::uuid();
        $batchRow = $this->batches->findBatch($batchId);
        if ($batchRow === null) {
            throw new OperationDenied(DirectBatchDenial::NotFound->value);
        }

        $allowedInitialState = $batchRow->provider === DirectBatchProvider::OpenAi->value
            ? DirectBatchState::Uploaded
            : DirectBatchState::Sealed;
        if ($batchRow->state !== $allowedInitialState) {
            throw new OperationDenied(DirectBatchDenial::InvalidState->value);
        }
        if ($batchRow->provider === DirectBatchProvider::OpenAi->value && ($batchRow->remoteInputFileId === null || $batchRow->remoteInputFileId === '')) {
            throw new OperationDenied(DirectBatchDenial::InputFileMissing->value);
        }

        $items = $this->batches->itemsForBatch($batchId);
        if ($items === [] || count($items) !== $batchRow->itemCount) {
            throw new OperationDenied(DirectBatchDenial::ItemCountMismatch->value);
        }

        /** @var list<DirectBatchItemRecord> $itemsSorted */
        $itemsSorted = $items;
        usort(
            $itemsSorted,
            static fn (DirectBatchItemRecord $left, DirectBatchItemRecord $right): int => strcmp($left->physicalCallId, $right->physicalCallId),
        );

        /** @var list<ProviderWireRequest> $wires */
        $wires = [];
        /** @var array<string, AuthoritySnapshot> $snapshotsByWorkId */
        $snapshotsByWorkId = [];
        $preCheckFailureReason = null;

        foreach ($itemsSorted as $item) {
            $wire = $this->wires->restore($item);
            if ($wire->fingerprint !== $item->wireFingerprint) {
                $preCheckFailureReason = DirectBatchDenial::WireFingerprintMismatch->value;
                break;
            }
            $wires[] = $wire;

            if ($item->financialState !== DirectBatchItemFinancialState::Queued
                || $item->consumerState !== DirectBatchItemConsumerState::Waiting) {
                $preCheckFailureReason = DirectBatchDenial::ItemNotWaiting->value;
                break;
            }

            $snapshot = $this->authorities->readRecoverySnapshot(new WorkId(new ProcessUuid($item->workId)), executing: true);
            if ($snapshot instanceof AuthorityGap) {
                $preCheckFailureReason = DirectBatchError::authorityGap($snapshot->value)->value;
                break;
            }

            if (isset($snapshotsByWorkId[$item->workId])) {
                $preCheckFailureReason = DirectBatchDenial::DuplicateWork->value;
                break;
            }
            $snapshotsByWorkId[$item->workId] = $snapshot;
        }

        if ($preCheckFailureReason !== null) {
            $this->cancelBeforeSubmit($batchId, $itemsSorted, $preCheckFailureReason);
        }

        $batch = new DirectBatch($wires);
        if ($batch->hash !== $batchRow->manifestHash) {
            $this->cancelBeforeSubmit($batchId, $itemsSorted, DirectBatchDenial::ManifestDrift->value);
        }

        $firstWire = $wires[0] ?? throw new OperationDenied(DirectBatchDenial::ItemCountMismatch->value);
        $submitPlan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $firstWire->operation->identity->recipeHash,
                inputHash: $batch->inputHash(OperationPurpose::Generate, $batchRow->remoteInputFileId),
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $batchRow->id,
            ),
            context: $firstWire->operation->context,
            pricing: $firstWire->operation->pricing,
            consumerCorrelationId: $batchRow->id,
            maxPhysicalAttempts: 1,
        );
        $submitWire = $batch->submit($submitPlan, $batchRow->remoteInputFileId);

        $connection = ($apiKey === null || ($urlPolicy === null && $this->urls === null))
            ? $this->connections->for($firstWire->operation->context)
            : null;
        $resolvedApiKey = $apiKey ?? $connection->credential();
        $resolvedUrlPolicy = $urlPolicy ?? $this->urls ?? ($connection !== null ? $connection->urlPolicy : null) ?? throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);

        $canonicalOrigin = CanonicalOrigin::fromUrl($submitWire->allowedOrigin);
        $url = new SafeUrl($submitWire->endpoint);
        if (! $url->origin->equals($canonicalOrigin) || ! $resolvedUrlPolicy->allows($url)) {
            throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
        }

        $target = $this->targets->targetForCall(
            platformId: null,
            providerKey: $batchRow->provider,
            capability: SourceCapability::Provider->value,
            origin: $canonicalOrigin->value(),
        ) ?? throw new OperationDenied(OperationDenialCode::ProviderTargetMissing->value);

        $profile = $this->batchProfile($target->string('endpoint_policy'));
        $plan = new OutboundRequestPlan(
            physicalRequestId: new ProcessUuid($submitAttemptId),
            targetId: new ProcessUuid($target->string('id')),
            method: $submitWire->method,
            url: $url,
            profile: $profile,
            trafficClass: TrafficClass::Provider,
            idempotency: IdempotencyClass::AmbiguousWrite,
            bodyHash: new ContentHash($submitWire->bodyHash),
            sendLimit: 1,
        );

        $extraScopes = [ScopeKind::System->value, ControlScopeKey::provider($batchRow->provider)->value];
        $deadline = min(420, $profile->totalSeconds + 35);
        $handle = $this->transactions->run(fn () => $this->operations->open(
            id: ProcessUuid::random(),
            ownerToken: ProcessUuid::random(),
            kind: OutboundOperationKind::Standalone,
            platformId: null,
            callerCode: OutboundCallerCode::LlmDirectBatchSubmit->value,
            policyHash: ContentHash::of(json_encode($profile->toArray(), JSON_THROW_ON_ERROR)),
            controlScopeKeys: $extraScopes,
            leaseSeconds: $deadline,
            deadlineSeconds: $deadline,
            providerKey: new ProviderKey($batchRow->provider),
        ));

        try {
            $context = new OutboundExecutionContext(
                handle: $handle,
                renew: fn (OutboundOperationHandle $lease): ?OutboundOperationHandle => $this->transactions->run(
                    fn () => $this->operations->renew($lease, $deadline),
                ),
                checkpoint: null,
                deadlineSeconds: $deadline,
                renewIntervalSeconds: 15,
            );

            $preparedTransport = $this->prepareAndClaimTransport(
                batchRow: $batchRow,
                allowedInitialState: $allowedInitialState,
                manifestHash: $batch->hash,
                itemsSorted: $itemsSorted,
                snapshotsByWorkId: $snapshotsByWorkId,
                extraScopes: $extraScopes,
                submitAttemptId: $submitAttemptId,
                submitWire: $submitWire,
                plan: $plan,
                context: $context,
                apiKey: $resolvedApiKey,
            );

            return $preparedTransport->sendOnce($submitWire);
        } finally {
            try {
                $this->transactions->run(fn () => $this->operations->close($handle));
            } catch (Throwable $failure) {
                report($failure);
            }
        }
    }

    /**
     * @param  list<DirectBatchItemRecord>  $itemsSorted
     * @param  array<string, AuthoritySnapshot>  $snapshotsByWorkId
     * @param  list<string>  $extraScopes
     */
    private function prepareAndClaimTransport(
        DirectBatchRecord $batchRow,
        DirectBatchState $allowedInitialState,
        string $manifestHash,
        array $itemsSorted,
        array $snapshotsByWorkId,
        array $extraScopes,
        string $submitAttemptId,
        ProviderWireRequest $submitWire,
        OutboundRequestPlan $plan,
        OutboundExecutionContext $context,
        #[SensitiveParameter] string $apiKey,
    ): ProxymaPreparedTransport {
        $waitDeadlineNs = Monotonic::nanoseconds() + $this->outboundPolicy->maxInlineWaitSeconds * 1_000_000_000;

        try {
            return app(RuntimeCaller::class)->run(
                $plan,
                $context,
                fn (): ProxymaPreparedTransport => $this->claimAuthorizedTransport(
                    batchRow: $batchRow,
                    allowedInitialState: $allowedInitialState,
                    manifestHash: $manifestHash,
                    itemsSorted: $itemsSorted,
                    snapshotsByWorkId: $snapshotsByWorkId,
                    extraScopes: $extraScopes,
                    submitAttemptId: $submitAttemptId,
                    submitWire: $submitWire,
                    plan: $plan,
                    context: $context,
                    apiKey: $apiKey,
                    waitDeadlineNs: $waitDeadlineNs,
                ),
            );
        } catch (ReservationDeferred) {
            throw new OperationDenied(OperationDenialCode::ProviderUnavailable->value);
        } catch (AdmissionRejected $denied) {
            if (in_array($denied->reason, [AdmissionReason::NetworkWaitExhausted->value, AdmissionReason::FullTimeoutDoesNotFit->value, AdmissionReason::SliceExhausted->value], true)) {
                throw new OperationDenied(OperationDenialCode::ProviderUnavailable->value);
            }

            $this->cancelBeforeSubmit($batchRow->id, $itemsSorted, DirectBatchError::rejected($denied->reason)->value);
        }
    }

    /**
     * @param  list<DirectBatchItemRecord>  $itemsSorted
     * @param  array<string, AuthoritySnapshot>  $snapshotsByWorkId
     * @param  list<string>  $extraScopes
     */
    private function claimAuthorizedTransport(
        DirectBatchRecord $batchRow,
        DirectBatchState $allowedInitialState,
        string $manifestHash,
        array $itemsSorted,
        array $snapshotsByWorkId,
        array $extraScopes,
        string $submitAttemptId,
        ProviderWireRequest $submitWire,
        OutboundRequestPlan $plan,
        OutboundExecutionContext $context,
        #[SensitiveParameter] string $apiKey,
        int $waitDeadlineNs,
    ): ProxymaPreparedTransport {
        // Resolve the scoped coordinator before BEGIN so its monotonic clock observes the outer transaction.
        $coordinator = app(TransactionCoordinator::class);
        $scope = app(ConnectionScope::class);
        $scope->assertSame(DB::connection());
        $locks = app(AuthorityLocker::class);
        $owners = app(ProcessOwnerAuthority::class);
        $network = app(ProviderNetwork::class);
        $claims = app(ClaimSend::class);

        $prepared = null;
        $authorized = false;
        $shouldCancelBeforeSubmit = false;
        $cancelReason = DirectBatchDenial::ClaimRejected->value;

        try {
            $prepared = $network->prepare(
                plan: $plan,
                provider: $submitWire,
                context: $context,
                apiKey: $apiKey,
                waitDeadlineNs: $waitDeadlineNs,
                revalidate: fn () => $this->revalidateOutsideTx($batchRow, $allowedInitialState),
            );
            $requiredDuration = new Duration(
                $prepared->input->request->timeouts->totalTimeoutMs + $prepared->input->request->timeouts->cleanupMarginMs,
            );

            do {
                $context->tick();
                if (! $context->canStart($requiredDuration)) {
                    throw new AdmissionRejected(AdmissionReason::SliceExhausted->value);
                }
                $claims->prepare($prepared->permit, $prepared->input, $prepared->wire);

                try {
                    $candidate = $this->transactions->run(function () use (
                        $coordinator,
                        $locks,
                        $owners,
                        $claims,
                        $prepared,
                        $batchRow,
                        $allowedInitialState,
                        $manifestHash,
                        $itemsSorted,
                        $snapshotsByWorkId,
                        $extraScopes,
                        $submitAttemptId,
                    ) {
                        return $coordinator->locked(DB::connection(), function ($tx) use (
                            $locks,
                            $owners,
                            $claims,
                            $prepared,
                            $batchRow,
                            $allowedInitialState,
                            $manifestHash,
                            $itemsSorted,
                            $snapshotsByWorkId,
                            $extraScopes,
                            $submitAttemptId,
                        ) {
                            // 1) Multi-work Process Core prefix lock.
                            $prefixes = $this->authorities->lockMultiWorkPrefix(
                                snapshots: array_values($snapshotsByWorkId),
                                extraControlScopeKeys: $extraScopes,
                            );
                            if ($prefixes instanceof PrefixFailure) {
                                throw new OperationDenied(DirectBatchError::prefixFailure($prefixes->value)->value);
                            }

                            // 2) Проверка каждой строки в детерминированном порядке physical_call_id.
                            foreach ($itemsSorted as $item) {
                                $snapshot = $snapshotsByWorkId[$item->workId] ?? throw new OperationDenied(DirectBatchDenial::SnapshotMissing->value);
                                $prefix = $prefixes[$item->workId] ?? throw new OperationDenied(DirectBatchDenial::PrefixMissing->value);

                                if (! $prefix->intentActive || ! $prefix->controlsEnabled || ! $prefix->handlerHealthy) {
                                    throw new OperationDenied(DirectBatchDenial::WorkNotActive->value);
                                }
                                if (array_diff($extraScopes, $prefix->enabledScopeKeys) !== []) {
                                    throw new OperationDenied(DirectBatchDenial::ScopeDisabled->value);
                                }
                                if ($prefix->work->string('state') !== WorkState::Deferred->value
                                    || $prefix->work->nullableString('reason_code') !== DeferralReason::WaitingRemoteJob->value) {
                                    throw new OperationDenied(DirectBatchDenial::WorkNotDeferred->value);
                                }
                                if ($prefix->work->string('input_hash') !== $snapshot->inputHash->hex
                                    || $prefix->work->string('input_hash') !== $item->expectedInputHash
                                    || $prefix->work->int('input_revision') !== $snapshot->inputRevision
                                    || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                                    throw new OperationDenied(DirectBatchDenial::InputDrift->value);
                                }

                                $linkRow = $this->batches->activeRequestLinkForItem($item->physicalCallId);
                                if ($linkRow === null
                                    || ! $linkRow->bool('recovery_active')
                                    || $linkRow->string('work_id') !== $item->workId
                                    || $linkRow->string('analysis_run_id') !== $item->analysisRunId
                                    || $linkRow->string('attempt_id') !== $item->ownerAttemptId
                                    || $linkRow->string('logical_request_id') !== $item->logicalRequestId
                                    || $linkRow->string('expected_input_hash') !== $item->expectedInputHash
                                    || $linkRow->string('recipe_hash') !== $item->recipeHash) {
                                    throw new OperationDenied(DirectBatchDenial::RequestLinkDrift->value);
                                }

                                $lockedItem = $this->batches->lockItemByPhysicalCall($item->physicalCallId);
                                if ($lockedItem === null
                                    || $lockedItem->batchId !== $batchRow->id
                                    || $lockedItem->consumerState !== DirectBatchItemConsumerState::Waiting
                                    || $lockedItem->financialState !== DirectBatchItemFinancialState::Queued) {
                                    throw new OperationDenied(DirectBatchDenial::ItemStateDrift->value);
                                }
                            }

                            // 3) Финансовые блокировки ControLlm (global_budget + ORDER BY physical_call_id).
                            $this->batches->lockGlobalBudgetAdvisory($this->llmOptions->locks->prefix);
                            foreach ($itemsSorted as $item) {
                                $call = $this->requests->lock($this->requests->get($item->physicalCallId));
                                if ($call->authorization->requestEpoch !== $item->requestEpoch
                                    || $call->authorization->logicalRequestId !== $item->logicalRequestId
                                    || $call->recipeHash !== $item->recipeHash
                                    || $call->wireFingerprint !== $item->wireFingerprint
                                    || $call->claimed
                                    || $call->outcome !== null) {
                                    throw new OperationDenied(DirectBatchDenial::FinancialIdentityDrift->value);
                                }

                                if (! $this->requests->claimFinancialLocked($call->authorization, $item->wireFingerprint)) {
                                    throw new OperationDenied(DirectBatchDenial::FinancialClaimDenied->value);
                                }
                            }

                            // 4) Блокировка строки партии DirectBatch.
                            $lockedBatch = $this->batches->lockBatch($batchRow->id);
                            if ($lockedBatch === null
                                || $lockedBatch->revision !== $batchRow->revision
                                || $lockedBatch->state !== $allowedInitialState
                                || $lockedBatch->itemCount !== count($itemsSorted)
                                || $lockedBatch->manifestHash !== $manifestHash
                                || $lockedBatch->remoteInputFileId !== $batchRow->remoteInputFileId) {
                                throw new OperationDenied(DirectBatchDenial::RevisionConflict->value);
                            }

                            // 5) Proxyma owner + SendClaim.
                            $input = $prepared->input;
                            $ownerState = $locks->owner($owners, $input->operation->owner, $input->ownerSnapshot, $tx);
                            $locks->enter(AuthorityLockTier::Finance, $batchRow->id, $tx);
                            $claimCandidate = $claims->claimSendLocked($prepared->permit, $input, $prepared->wire, $tx, $ownerState);

                            // 6) Атомарный перевод партии и строк в submitting/claimed.
                            $this->batches->markSubmittingLocked($batchRow->id, $submitAttemptId, $lockedBatch->revision);
                            foreach ($itemsSorted as $item) {
                                $this->batches->updateItemFinancialStateLocked(
                                    $item->id,
                                    DirectBatchItemFinancialState::Claimed,
                                );
                            }

                            return $claimCandidate;
                        });
                    });

                    break;
                } catch (AdmissionRejected $denied) {
                    if ($denied->reason !== AdmissionReason::SendBudgetUnavailable->value
                        || Monotonic::nanoseconds() + 100_000_000 >= $prepared->claimDeadlineNs) {
                        throw $denied;
                    }

                    usleep(100_000);
                    $this->revalidateOutsideTx($batchRow, $allowedInitialState);
                    if (Monotonic::nanoseconds() >= $prepared->claimDeadlineNs) {
                        throw $denied;
                    }
                }
            } while (true);

            $authorized = true;
            $capability = $claims->activate($candidate);

            return new ProxymaPreparedTransport(
                request: $capability,
                expected: $submitWire,
                physicalCallId: $submitAttemptId,
                latestStartNs: $capability->latestStartMonotonicNs,
                sink: new RuntimePhysicalTransport(
                    transport: app()->makeWith(PhysicalTransport::class, [
                        'cancelled' => static function () use ($context): bool {
                            try {
                                $context->tick();

                                return false;
                            } catch (OutboundOwnershipLost) {
                                return true;
                            }
                        },
                    ]),
                    runtime: app(RuntimeCaller::class),
                    plan: $plan,
                    context: $context,
                    allowPausedOwner: true,
                ),
                canStart: static function () use ($context, $requiredDuration): bool {
                    try {
                        $context->tick();

                        return $context->canStart($requiredDuration);
                    } catch (OutboundOwnershipLost|SliceExhausted) {
                        return false;
                    }
                },
                proofVerifier: app(ProxymaDispatchProofVerifier::class),
                tenant: TenantKey::system(),
            );
        } catch (ReservationDeferred $deferred) {
            throw $deferred;
        } catch (AdmissionRejected $denied) {
            if (! in_array($denied->reason, [AdmissionReason::NetworkWaitExhausted->value, AdmissionReason::FullTimeoutDoesNotFit->value, AdmissionReason::SliceExhausted->value], true)) {
                $shouldCancelBeforeSubmit = true;
                $cancelReason = DirectBatchError::rejected($denied->reason)->value;
            }
            throw $denied;
        } catch (OperationDenied|AuthorizationDenied|\DomainException|\InvalidArgumentException $rejected) {
            $shouldCancelBeforeSubmit = true;
            $cancelReason = $rejected->getMessage() !== '' ? $rejected->getMessage() : DirectBatchDenial::ClaimRejected->value;
            throw $rejected;
        } finally {
            if ($prepared !== null && ! $authorized) {
                $network->cancelUnclaimed($prepared->permit);
            }
            if ($shouldCancelBeforeSubmit) {
                $this->cancelBeforeSubmit($batchRow->id, $itemsSorted, $cancelReason);
            }
        }
    }

    private function revalidateOutsideTx(DirectBatchRecord $expectedBatch, DirectBatchState $allowedInitialState): void
    {
        $currentBatch = $this->batches->findBatch($expectedBatch->id);
        if ($currentBatch === null
            || $currentBatch->revision !== $expectedBatch->revision
            || $currentBatch->state !== $allowedInitialState) {
            throw new OperationDenied(DirectBatchDenial::RevisionConflict->value);
        }

        foreach ($this->batches->itemsForBatch($expectedBatch->id) as $item) {
            if ($item->financialState !== DirectBatchItemFinancialState::Queued
                || $item->consumerState !== DirectBatchItemConsumerState::Waiting) {
                throw new OperationDenied(DirectBatchDenial::ItemStateDrift->value);
            }
        }
    }

    /** @param  list<DirectBatchItemRecord>  $itemsSorted */
    private function cancelBeforeSubmit(string $batchId, array $itemsSorted, string $reason): never
    {
        TransactionGuard::forbidActive('DirectBatch cancelBeforeSubmit');

        $this->transactions->run(function () use ($batchId, $itemsSorted, $reason): void {
            $lockedBatch = $this->batches->lockBatch($batchId);
            if ($lockedBatch === null || $lockedBatch->state->isTerminal()) {
                return;
            }

            foreach ($itemsSorted as $item) {
                $call = $this->requests->lock($this->requests->get($item->physicalCallId));
                if (! $call->claimed && $call->outcome === null) {
                    $this->requests->interruptLocked($call, provedNotSent: true);
                }

                $this->batches->updateItemFinancialStateLocked(
                    $item->id,
                    DirectBatchItemFinancialState::NotSent,
                );

                $woken = $this->wake->wakeIfLiveLocked($item->physicalCallId, provedNotSent: true);
                if (! $woken) {
                    $this->batches->updateItemConsumerStateLocked($item->id, DirectBatchItemConsumerState::Cancelled);
                }
            }

            $this->batches->markTerminalLocked(
                batchId: $batchId,
                terminalState: DirectBatchState::CancelledBeforeSubmit,
                expectedRevision: $lockedBatch->revision,
                lastErrorCode: substr($reason, 0, 128),
            );
        });

        throw new OperationDenied(DirectBatchDenial::CancelledBeforeSubmit->value);
    }

    private function batchProfile(string $endpointPolicy): RequestProfile
    {
        $definition = json_decode($endpointPolicy, true, flags: JSON_THROW_ON_ERROR);
        $profiles = is_array($definition) ? ($definition['profiles'] ?? null) : null;
        if (is_array($profiles)) {
            foreach ($profiles as $encoded) {
                if (is_array($encoded) && ($encoded['code'] ?? null) === self::PROFILE_CODE) {
                    $profile = RequestProfile::fromArray($encoded);

                    return new RequestProfile(
                        code: $profile->code,
                        connectSeconds: $profile->connectSeconds,
                        lowSpeedSeconds: $profile->lowSpeedSeconds,
                        totalSeconds: $profile->totalSeconds,
                        maxEntityBytes: $profile->maxEntityBytes,
                        maxTextBytes: $profile->maxTextBytes,
                        redirects: 0,
                        attempts: 1,
                        distinctRoutes: 1,
                        delaysMs: [],
                        responseKind: $profile->responseKind,
                        charsetDefault: $profile->charsetDefault,
                        version: $profile->version,
                    );
                }
            }
        }

        throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
    }
}
