<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\ProviderApiSurface;
use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\Execution\UploadEscalationMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Exceptions\Procurement\Ai\JointProviderSendRejected;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Diagnostics\ProviderFailureRepository;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\ProviderAdmissionPolicy;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use App\Services\Procurement\Proxyma\Transport\ProviderNetwork;
use App\Services\Procurement\Proxyma\Transport\RuntimePhysicalTransport;
use App\Support\Time\Monotonic;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use ControLlm\ProxymaBridge\Transport\ProxymaPreparedTransport;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Admission\AuthorityLocker;
use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Execution\Completion;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\AuthorityLockTier;
use Proxyma\Domain\Admission\ReservationDeferred;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\DispatchWindowExpired;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;

/** Per-execution owning port. Not a singleton and not activated in paid stage handlers. */
final readonly class AnalysisProviderSendGate implements ProviderSendGate
{
    public function __construct(
        private ExecutionContext $context, private ProcessUuid $runId, private ProcessUuid $target,
        private RequestProfile $profile, private UrlPolicy $urlPolicy,
        #[\SensitiveParameter] private string $apiKey,
        private RequestRepository $requests,
        private FinancialReservationRepository $finance, private AnalysisRepository $analyses,
        private AnalysisRequestRepository $mapping, private ProcessTransaction $transactions,
        private OutboundPolicy $policy,
        private TaskPurpose|string|null $contextScope = null,
    ) {}

    public function target(): ProcessUuid
    {
        return $this->target;
    }

    /** Hub storage and job metadata use the existing work authority without a new financial claim. */
    public function exchangeAgentHubService(OutboundRequestPlan $plan, ProfileBindings $routes, HttpRequestPayload $payload): TransportOutcome
    {
        $run = $this->analyses->getRun($this->runId);
        $lease = $this->context->lease();
        $savedProgress = $lease->checkpoint?->stageProgress;
        $serviceScope = $this->contextScope ?? match (true) {
            $savedProgress instanceof AttachedDocumentUpload && $savedProgress->escalationMode === UploadEscalationMode::SecondOpinion->value => FailoverScope::ExtractionSecondOpinion->value,
            $savedProgress instanceof AttachedDocumentUpload && $savedProgress->escalationMode === UploadEscalationMode::RepairEscalated->value => FailoverScope::ExtractionRepair->value,
            default => null,
        };
        $llm = $this->mapping->effectiveContext($run, $lease->workId, $serviceScope);
        $path = parse_url($plan->url->reveal(), PHP_URL_PATH);
        if ($llm->provider !== BuiltinProvider::AgentHub->value || $plan->targetId != $this->target
            || ! $this->urlPolicy->allows($plan->url)) {
            throw new OperationDenied(OperationDenialCode::ConsumerOperationDrift->value);
        }
        if ($path !== '/v1/files') {
            $link = $this->mapping->active($this->context->lease()->workId);
            $operation = $link === null ? null : app(AsyncOperationRepository::class)->get($link->physicalCallId);
            $job = $operation?->nullableString('remote_job_id');
            if ($link?->analysisRunId != $run->id || $operation === null
                || $operation->string('connection_id') !== ($llm->options['connection_id'] ?? null)
                || ! in_array($path, $job === null
                    ? ['/v1/jobs/by-idempotency/'.$link->physicalCallId]
                    : ['/v1/jobs/'.$job, '/v1/jobs/'.$job.'/receipt', '/v1/jobs/'.$job.'/result', '/v1/jobs/'.$job.'/cancel'], true)) {
                throw new OperationDenied(OperationDenialCode::ConsumerOperationDrift->value);
            }
        }

        return app(CallerOutbound::class)->execute($plan, $this->context, new CallerGate($routes), $this->urlPolicy,
            new TransferBudget($plan->profile->maxEntityBytes, $plan->profile->maxEntityBytes), $payload);
    }

    public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
    {
        try {
            return $this->claimSendChecked($operation, $wireRequest);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== OperationDenialCode::AlreadyClaimed->value) {
                $this->revoke($operation);
            }

            return new SendClaimResult(null, match ($denied->getMessage()) {
                OperationDenialCode::AlreadyClaimed->value => ProviderSendDenial::AlreadyClaimed,
                OperationDenialCode::SealedWireConflict->value => ProviderSendDenial::WireMismatch,
                OperationDenialCode::FullTimeoutDoesNotFit->value => ProviderSendDenial::SliceExhausted,
                OperationDenialCode::NetworkWaitExhausted->value => ProviderSendDenial::RateLimit,
                OperationDenialCode::Paused->value => ProviderSendDenial::Paused,
                OperationDenialCode::AccountCooldown->value => ProviderSendDenial::TargetCooldown,
                OperationDenialCode::AccountUnknownHold->value, OperationDenialCode::AccountExposureHold->value,
                OperationDenialCode::BillingGroupBalanceExhausted->value,
                OperationDenialCode::AccountBalanceExhausted->value,
                OperationDenialCode::AccountSpendLimitExceeded->value,
                OperationDenialCode::AccountDisabled->value,
                OperationDenialCode::AccountUnavailableRemote->value,
                OperationDenialCode::AccountUnavailable->value,
                OperationDenialCode::TargetDisabled->value, OperationDenialCode::TargetUnavailableRemote->value => ProviderSendDenial::PolicyReview,
                OperationDenialCode::PricingOrReservationExpired->value => ProviderSendDenial::Financial,
                OperationDenialCode::AuthorizationRevoked->value,
                OperationDenialCode::FinancialReservationNotActive->value,
                OperationDenialCode::ConsumerOperationDrift->value => ProviderSendDenial::Revoked,
                default => ProviderSendDenial::Configuration,
            });
        } catch (SliceExhausted) {
            $this->revoke($operation);

            return new SendClaimResult(null, ProviderSendDenial::SliceExhausted);
        } catch (ExecutionInterrupted $interrupted) {
            $this->revoke($operation);

            throw $interrupted;
        }
    }

    private function claimSendChecked(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Provider gate cannot wait inside a transaction.');
        }
        $waitDeadlineNs = Monotonic::nanoseconds() + $this->policy->maxInlineWaitSeconds * 1_000_000_000;
        $this->revalidate($operation, $wireRequest);
        $this->context->tick();
        $plan = new OutboundRequestPlan(new ProcessUuid($operation->physicalCallId), $this->target, $wireRequest->method,
            new SafeUrl($wireRequest->endpoint), $this->profile, TrafficClass::Provider,
            $wireRequest->method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            $wireRequest->method === 'GET' ? null : new ContentHash($wireRequest->bodyHash), 1);
        if (! $this->urlPolicy->allows($plan->url)) {
            $this->revoke($operation);
            ProcessLog::deliveryWarning('provider_send_url_policy_denied', [
                'target_id' => $this->target->value,
            ]);

            return new SendClaimResult(null, ProviderSendDenial::Configuration);
        }

        return $this->claimPackage($operation, $wireRequest, $plan, $waitDeadlineNs);
    }

    private function claimPackage(AuthorizedProviderOperation $operation, ProviderWireRequest $wire,
        OutboundRequestPlan $plan, int $waitDeadlineNs): SendClaimResult
    {
        try {
            return app(RuntimeCaller::class)->run($plan, $this->context,
                fn (): SendClaimResult => $this->claimPackageAuthorized($operation, $wire, $plan, $waitDeadlineNs));
        } catch (AdmissionRejected $denied) {
            $this->revoke($operation);
            $denial = self::admissionDenial($denied->reason);
            if (in_array($denial, [ProviderSendDenial::Configuration, ProviderSendDenial::HandlerHold], true)) {
                ProcessLog::deliveryWarning('provider_send_admission_rejected', [
                    'reason' => $denied->reason,
                    'target_id' => $this->target->value,
                ]);
            }

            return new SendClaimResult(null, $denial);
        }
    }

    private function claimPackageAuthorized(AuthorizedProviderOperation $operation, ProviderWireRequest $wire,
        OutboundRequestPlan $plan, int $waitDeadlineNs): SendClaimResult
    {
        // Resolve the scoped coordinator before BEGIN so its monotonic clock observes the outer transaction.
        $coordinator = app(TransactionCoordinator::class);
        $scope = app(ConnectionScope::class);
        $scope->assertSame(DB::connection());
        $locks = app(AuthorityLocker::class);
        $owners = app(ProcessOwnerAuthority::class);
        $network = app(ProviderNetwork::class);
        $prepared = null;
        $authorized = false;
        try {
            $claims = app(ClaimSend::class);
            $prepared = $network->prepare($plan, $wire, $this->context, $this->apiKey,
                $waitDeadlineNs, fn () => $this->revalidate($operation, $wire));
            $requiredDuration = new Duration($prepared->input->request->timeouts->totalTimeoutMs + $prepared->input->request->timeouts->cleanupMarginMs);
            do {
                $this->context->tick();
                if (! $this->context->canStart($requiredDuration)) {
                    throw SliceExhausted::forWork($this->context->lease()->workId->value->value);
                }
                $claims->prepare($prepared->permit, $prepared->input, $prepared->wire);
                try {
                    $candidate = $this->transactions->run(fn () => $coordinator->locked(DB::connection(), function ($tx) use (
                        $operation, $wire, $prepared, $claims, $locks, $owners
                    ) {
                        $input = $prepared->input;
                        $state = $locks->owner($owners, $input->operation->owner, $input->ownerSnapshot, $tx);
                        $this->assertConsumer($operation, $wire);
                        $locks->enter(AuthorityLockTier::Finance, $operation->physicalCallId, $tx);
                        if (! $this->requests->claimFinancialLocked($operation, $wire->fingerprint)) {
                            throw new JointProviderSendRejected(new SendClaimResult(null, ProviderSendDenial::AlreadyClaimed));
                        }

                        return $claims->claimSendLocked($prepared->permit, $input, $prepared->wire, $tx, $state);
                    }));
                    break;
                } catch (AdmissionRejected $denied) {
                    if ($denied->reason !== AdmissionReason::SendBudgetUnavailable->value
                        || Monotonic::nanoseconds() + 100_000_000 >= $prepared->claimDeadlineNs) {
                        throw $denied;
                    }
                    // Финансовая запись откатилась. Повтор разрешён только после проверки вне транзакции.
                    usleep(100_000);
                    $this->revalidate($operation, $wire);
                    if (Monotonic::nanoseconds() >= $prepared->claimDeadlineNs) {
                        throw $denied;
                    }
                }
            } while (true);
            $authorized = true;
            try {
                $capability = $claims->activate($candidate);
            } catch (DispatchWindowExpired $failure) {
                // Финансовый claim уже зафиксирован, но ProviderDispatch ещё не получил транспорт.
                $id = new Uuid($operation->physicalCallId);
                if (! $candidate->isActivated() || ! $candidate->operationId->equals($id) || ! $candidate->physicalAttemptId->equals($id)
                    || ! app(ProxymaDispatchProofVerifier::class)->isDispatchRefusedNotSent(TenantKey::system(), $id, $id)) {
                    throw $failure;
                }

                return $this->settleRefusedDispatch($operation, $wire);
            }

            return new SendClaimResult(new ProxymaPreparedTransport($capability, $wire, $operation->physicalCallId,
                $capability->latestStartMonotonicNs, new RuntimePhysicalTransport(app()->makeWith(PhysicalTransport::class, ['cancelled' => function (): bool {
                    try {
                        $this->context->tick();

                        return false;
                    } catch (ExecutionInterrupted) {
                        // Авторизованный POST остаётся unknown: отмена transfer не доказывает отсутствие remote effect.
                        return true;
                    }
                }]), app(RuntimeCaller::class), $plan, $this->context, allowPausedOwner: true), function () use ($requiredDuration): bool {
                    try {
                        $this->context->tick();

                        return $this->context->canStart($requiredDuration);
                    } catch (ExecutionInterrupted|SliceExhausted) {
                        return false;
                    }
                }, app(ProxymaDispatchProofVerifier::class), TenantKey::system()), null);
        } catch (JointProviderSendRejected $denied) {
            return $denied->result instanceof SendClaimResult ? $denied->result : new SendClaimResult(null, ProviderSendDenial::RateLimit);
        } catch (ReservationDeferred $deferred) {
            $this->revoke($operation);

            return ProviderAdmissionPolicy::deferred($deferred->wait, $this->context->dbNow()->value);
        } catch (AdmissionRejected|AuthorizationDenied|\DomainException|\InvalidArgumentException $denied) {
            $this->revoke($operation);
            $denial = self::admissionDenial($denied instanceof AdmissionRejected ? $denied->reason : '');
            if (in_array($denial, [ProviderSendDenial::Configuration, ProviderSendDenial::HandlerHold], true)) {
                ProcessLog::deliveryWarning('provider_send_admission_rejected', [
                    'reason' => $denied instanceof AdmissionRejected ? $denied->reason : $denied::class,
                    'target_id' => $this->target->value,
                ]);
            }

            return new SendClaimResult(null, $denial);
        } finally {
            if ($prepared !== null && ! $authorized) {
                $network->cancelUnclaimed($prepared->permit);
            }
        }
    }

    private function settleRefusedDispatch(AuthorizedProviderOperation $operation, ProviderWireRequest $wire): SendClaimResult
    {
        return $this->transactions->run(function () use ($operation, $wire): SendClaimResult {
            $call = $this->requests->lock($this->requests->get($operation->physicalCallId));
            if (! $call->claimed || ! $call->authorization->sameAuthorityAs($operation)
                || $call->wireFingerprint !== $wire->fingerprint || $call->context->account !== $wire->operation->context->account) {
                return new SendClaimResult(null, ProviderSendDenial::PolicyReview);
            }
            $this->requests->interruptLocked($call, provedNotSent: true);

            return new SendClaimResult(null, $this->requests->get($operation->physicalCallId)->outcome === ProviderCallOutcome::NOT_SENT
                ? ProviderSendDenial::Dependency : ProviderSendDenial::PolicyReview);
        });
    }

    private static function admissionDenial(string $reason): ProviderSendDenial
    {
        return match (AdmissionReason::tryFrom($reason)) {
            AdmissionReason::AlreadyClaimed, AdmissionReason::PermitAlreadyClaimed => ProviderSendDenial::AlreadyClaimed,
            AdmissionReason::ProviderRouteUnavailable,
            AdmissionReason::NoRoute,
            AdmissionReason::HealthUnavailable,
            AdmissionReason::RouteHealthUnavailable,
            AdmissionReason::TargetHealthUnavailable => ProviderSendDenial::Network,
            AdmissionReason::OwnerPaused => ProviderSendDenial::Paused,
            AdmissionReason::HandlerHold, AdmissionReason::ConfigurationHold => ProviderSendDenial::HandlerHold,
            AdmissionReason::PolicyReview,
            AdmissionReason::UrlPolicyDenied,
            AdmissionReason::CrossTenantDenied,
            AdmissionReason::SharedGrantChanged,
            AdmissionReason::SharedGrantMissingOrRetired,
            AdmissionReason::DirectNotAllowed,
            AdmissionReason::DirectProfileRequired => ProviderSendDenial::PolicyReview,
            AdmissionReason::CapacityUnavailable => ProviderSendDenial::CapacityWait,
            AdmissionReason::TargetCooldown => ProviderSendDenial::TargetCooldown,
            AdmissionReason::SendBudgetUnavailable,
            AdmissionReason::QuotaExhausted,
            AdmissionReason::QuotaWindowExhausted => ProviderSendDenial::RateLimit,
            AdmissionReason::OperationDeadline,
            AdmissionReason::OperationDeadlineOutOfBounds,
            AdmissionReason::SliceExhausted,
            AdmissionReason::WorkBudgetExhausted,
            AdmissionReason::ReservationCostOrWorkConflict => ProviderSendDenial::SliceExhausted,
            AdmissionReason::ReservationDeadline,
            AdmissionReason::ClaimDeadline,
            AdmissionReason::FinalSendCasDenied,
            AdmissionReason::DemandTerminal,
            AdmissionReason::PolicyRevisionChanged,
            AdmissionReason::PolicyOrBindingChanged,
            AdmissionReason::PolicySnapshotStale,
            AdmissionReason::ClaimEvidenceChanged,
            AdmissionReason::ProfileMembershipChanged,
            AdmissionReason::RouteRevisionChanged,
            AdmissionReason::TargetRevisionChanged,
            AdmissionReason::EndpointRevisionChanged,
            AdmissionReason::RouteScopeSnapshotChanged,
            AdmissionReason::ConflictSetChanged => ProviderSendDenial::Dependency,
            AdmissionReason::OwnerLost,
            AdmissionReason::OwnerDeadline,
            AdmissionReason::OwnerSnapshotStale,
            AdmissionReason::OperationOwnerLost,
            AdmissionReason::OperationNotActive,
            AdmissionReason::ProbeOwnershipLost => ProviderSendDenial::Revoked,
            default => ProviderSendDenial::Configuration,
        };
    }

    private function assertConsumer(AuthorizedProviderOperation $operation, ProviderWireRequest $wire): void
    {
        $wire->capabilities?->assertContext($wire->operation->context, self::expectedApiSurface($wire));
        $lease = $this->context->lease();
        $link = $this->mapping->active($lease->workId);
        $run = $this->analyses->getRun($this->runId);
        $savedProgress = $lease->checkpoint?->stageProgress;
        $taskPurpose = $wire->operation->identity->taskPurpose;
        $purpose = match (true) {
            $taskPurpose === EscalatedPurpose::ScreeningSecondOpinion->value, $taskPurpose === EscalatedPurpose::ExtractionSecondOpinion->value => $taskPurpose,
            $taskPurpose === TaskPurpose::ExtractTechSpecProposal->value => TaskPurpose::ExtractTechSpecProposal,
            $savedProgress instanceof DocumentExtractionProgress => TaskPurpose::ExtractTechSpecProposal,
            $savedProgress instanceof AttachedDocumentUpload && $savedProgress->escalationMode === UploadEscalationMode::SecondOpinion->value => FailoverScope::ExtractionSecondOpinion->value,
            $savedProgress instanceof AttachedDocumentUpload && $savedProgress->escalationMode === UploadEscalationMode::RepairEscalated->value => FailoverScope::ExtractionRepair->value,
            $wire->operation->generation !== null => TaskPurpose::fromPurpose($wire->operation->generation->purpose),
            default => null,
        };
        $effectiveLlm = $this->mapping->effectiveContext($run, $lease->workId, $purpose);
        if ($operation->ownerAttemptId !== $lease->attemptId->value || $operation->ownerWorkGeneration !== $lease->generation
            || ! $this->mapping->current($operation->physicalCallId)
            || $link?->physicalCallId !== $operation->physicalCallId || $link->analysisRunId->value !== $this->runId->value
            || $link->expectedWorkInputHash->hex !== $lease->inputHash->hex || $link->recipeHash->hex !== $wire->operation->identity->recipeHash
            || $run->recipe->hash->hex !== $wire->operation->identity->recipeHash || $effectiveLlm != $wire->operation->context
            || ($wire->operation->generation !== null && ! $run->recipe->tasks->matches($wire->operation->generation))) {
            throw new OperationDenied(OperationDenialCode::ConsumerOperationDrift->value);
        }
    }

    private function revalidate(AuthorizedProviderOperation $operation, ProviderWireRequest $wire): void
    {
        $this->assertConsumer($operation, $wire);
        $this->transactions->run(function () use ($operation, $wire): void {
            $lockedAccount = null;
            $call = $this->requests->lock(expected: $this->requests->get($operation->physicalCallId), lockedAccount: $lockedAccount);
            if ($call->authorization != $operation || $call->wireFingerprint !== $wire->fingerprint) {
                throw new OperationDenied(OperationDenialCode::SealedWireConflict->value);
            }
            if ($call->claimed) {
                throw new OperationDenied(OperationDenialCode::AlreadyClaimed->value);
            }
            if ($call->requestState !== ProviderRequestState::Sending->value) {
                throw new OperationDenied(OperationDenialCode::AuthorizationRevoked->value);
            }
            $this->finance->assertSendEligible(account: $lockedAccount, newExposure: $call->upperBound, alreadyReserved: true);
        });
    }

    private function revoke(AuthorizedProviderOperation $operation): void
    {
        try {
            $this->transactions->run(function () use ($operation): void {
                $call = $this->requests->get($operation->physicalCallId);
                if ($call->authorization == $operation && ! $call->claimed) {
                    $this->requests->interruptLocked($call);
                }
            });
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'invalid_reservation_state') {
                throw $denied;
            }
            ProcessLog::deliveryWarning('provider_send_revoke_reservation_inactive', [
                'physical_call_id' => $operation->physicalCallId,
                'reason' => $denied->getMessage(),
            ]);
        }
    }

    public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void
    {
        if ($physicalCallId !== $outcome->physicalCallId
            || $this->mapping->physical($physicalCallId)->workId->value->value !== $this->context->lease()->workId->value->value) {
            throw new \InvalidArgumentException('Transport outcome belongs to a different physical operation.');
        }
        // Durable correlation chooses completion authority even after owner generation is lost.
        if (app(AttemptProofQueries::class)->hasAuthorizedAttempt(TenantKey::system(), new Uuid($physicalCallId))) {
            $attachment = $outcome->transportAttachment;
            $result = $attachment instanceof AttemptResult
                ? $attachment
                : AttemptResult::failed(TransportFailure::Protocol);
            try {
                app(RuntimeCaller::class)->recordReceipt(new Uuid($physicalCallId), $this->context,
                    fn () => app(Completion::class)->record(new Uuid($physicalCallId), new Uuid($physicalCallId), $result));
            } finally {
                ProviderFailureRepository::record($outcome);
            }

            return;
        }
        throw new \LogicException('Missing package transport authorization; legacy history is read-only.');
    }

    private static function expectedApiSurface(ProviderWireRequest $wire): string
    {
        $context = $wire->operation->context;
        $path = parse_url($wire->endpoint, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';

        return match ($context->provider) {
            BuiltinProvider::OpenAi->value => ProviderApiSurface::Responses->value,
            BuiltinProvider::Gemini->value => (in_array($wire->operation->identity->purpose, [
                OperationPurpose::FileUpload,
                OperationPurpose::CacheCreate,
                OperationPurpose::CacheRefresh,
                OperationPurpose::Lookup,
                OperationPurpose::Delete,
            ], true) || str_contains($path, '/files'))
                ? ProviderApiSurface::GenerateContent->value
                : ((str_ends_with($path, '/interactions') || ($context->options['api_surface'] ?? null) === ProviderApiSurface::Interactions->value)
                    ? ProviderApiSurface::Interactions->value
                    : ProviderApiSurface::GenerateContent->value),
            default => ProviderApiSurface::GenerateContent->value,
        };
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new \LogicException('Runtime provider owner cannot be serialized.');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['owner' => $this->context->lease()->attemptId->value];
    }
}
