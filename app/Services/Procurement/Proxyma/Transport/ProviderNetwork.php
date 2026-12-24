<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Transport;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\Duration as WorkDuration;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Enums\Procurement\Proxy\DemandWaitReason;
use App\Enums\Procurement\Proxy\ProxyPanel;
use App\Enums\Procurement\Proxy\ProxySlot;
use App\Enums\Procurement\Proxy\ProxySubjectType;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Repositories\Procurement\Proxy\TargetMappingRepository;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Caller\CallerWorkBudget;
use App\Services\Procurement\Proxyma\Caller\ProviderAdmissionPolicy;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\TargetCatalogAdapter;
use App\Support\Telemetry\TraceId;
use App\Support\Time\Monotonic;
use ControLlm\Application\Execution\ProviderWireRequest;
use Proxyma\Application\Admission\DemandQueue;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Application\Routing\RouteSelector;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Contracts\Security\SecretResolver;
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\DemandWait;
use Proxyma\Domain\Admission\QueueLimits;
use Proxyma\Domain\Admission\ReservationDeferred;
use Proxyma\Domain\Admission\ReservationInput;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\DemandTicket;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionContext as PackageContext;
use Proxyma\Domain\Execution\IdempotencyClass;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\RetryAt;
use Proxyma\Domain\Execution\RouteSelectionContext;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\ScheduledPermit;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\DatabaseClock;

/** Подготовка выполняется до process/finance locks; provider wire принадлежит Agelto. */
final readonly class ProviderNetwork
{
    public function __construct(
        private ProcessOwnerAuthority $owners, private TargetCatalogAdapter $targets,
        private AdapterSendGuard $guard, private CatalogQueries $catalog, private PolicyResolver $policies,
        private RouteSelector $selector, private DestinationResolver $destinations,
        private ProxyResolver $proxies, private SecretResolver $secrets, private TlsTrustPolicy $tls,
        private WireSealer $sealer, private OperationCommands $operations,
        private ReservationService $reservations, private DemandQueue $demands,
        private AttemptProofQueries $attempts,
        private TargetMappingRepository $mappings = new TargetMappingRepository,
    ) {}

    /** @param \Closure(): void $revalidate */
    public function prepare(OutboundRequestPlan $plan, ProviderWireRequest $provider, ExecutionContext|OutboundExecutionContext $context,
        #[\SensitiveParameter] string $apiKey, int $waitDeadlineNs, \Closure $revalidate): PreparedProviderNetwork
    {
        $tenant = TenantKey::system();
        $source = $this->mappings->providerSource($this->owners->connection(), $plan->targetId->value, $provider->operation->context->provider);
        if ($source === null || ! is_string($source->target_key)) {
            throw new AdmissionRejected(AdmissionReason::ProviderTargetMismatch->value);
        }
        $target = $this->targets->provider(new ProviderKey($provider->operation->context->provider), $source->target_key);
        $subjects = new SubjectChain(new SubjectRef($tenant, ProxySubjectType::Provider->value, $provider->operation->context->provider));
        $policy = $this->policies->resolveEffective($subjects, $target->id, ProxySlot::Llm->value, panelKey: ProxyPanel::Provider->value, bypassCache: true);
        $profileId = $policy->routeProfileId ?? throw new AdmissionRejected(AdmissionReason::ProviderProfileMissing->value);
        $lease = $context->lease();
        $deadline = $lease instanceof ExecutionLease ? $lease->leaseUntil : min($lease->deadlineAt, $lease->leaseUntil);
        $owner = $this->owners->reference($lease, new ProviderKey($provider->operation->context->provider));
        $operation = new OperationCorrelation(new Uuid($plan->physicalRequestId->value), $owner,
            $deadline, $plan->physicalRequestId->value);
        $limits = app(QueueLimits::class);
        $cleanup = $policy->timeouts->cleanupMarginMs;
        $totalMs = ProviderAdmissionPolicy::transferMs($limits,
            min($policy->timeouts->totalTimeoutMs, $plan->profile->totalSeconds * 1000), $cleanup, 'provider_timeout_unfit');
        $timeouts = new RequestTimeoutPolicy(
            min($totalMs, $policy->timeouts->connectTimeoutMs, $plan->profile->connectSeconds * 1000),
            min($totalMs, $policy->timeouts->readTimeoutMs, $plan->profile->lowSpeedSeconds * 1000),
            $totalMs,
            $cleanup,
        );
        $work = new CallerWorkBudget($context);
        $requiredMs = $timeouts->totalTimeoutMs + $timeouts->cleanupMarginMs;
        if (! $context->canStart(new WorkDuration($requiredMs))) {
            throw $lease instanceof ExecutionLease
                ? SliceExhausted::forWork($lease->workId->value->value)
                : new AdmissionRejected(AdmissionReason::SliceExhausted->value);
        }
        $packageContext = new PackageContext($operation, $subjects, new Duration($requiredMs),
            Monotonic::nanoseconds() + $requiredMs * 1_000_000);
        $request = new WireRequest($operation->operationId, new Uuid($plan->physicalRequestId->value), $target->id,
            $policy->effectiveRevision, $provider->method, new SafeUrl($provider->endpoint), $timeouts, $operation->deadlineAt,
            new PreparedHeaders($provider->preparedHeaders($apiKey, $plan->physicalRequestId->value)),
            in_array($provider->method, ['GET', 'HEAD'], true) ? null : WireBody::fromString($provider->body),
            $provider->method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            trafficClass: 'llm', responseProfile: new ResponseProfile('raw', $plan->profile->maxEntityBytes,
                $plan->profile->maxEntityBytes, $plan->profile->maxEntityBytes));
        $destination = $this->destinations->resolve($request->url, $packageContext, $timeouts->connectTimeoutMs, $target);
        $selected = $this->selector->select($tenant, $profileId, $policy, $request, new RouteSelectionContext);
        $route = $selected->route ?? throw new AdmissionRejected(AdmissionReason::ProviderRouteUnavailable->value);
        $selection = $selected->selection ?? throw new AdmissionRejected(AdmissionReason::ProviderRouteUnavailable->value);
        $proxy = null;
        $credential = null;
        $proxyTls = null;
        if ($route->kind === RouteKind::Proxy) {
            $endpoint = $route->endpointId === null ? null : $this->catalog->findEndpoint($route->tenantKey, $route->endpointId);
            if ($endpoint === null || $endpoint->isRetired()) {
                throw new AdmissionRejected(AdmissionReason::ProviderProxyMissing->value);
            }
            $proxy = $this->proxies->resolve($endpoint, $timeouts->connectTimeoutMs);
            if ($endpoint->credential !== null) {
                $credential = $this->secrets->resolve($endpoint->credential, $route->tenantKey)
                    ?? throw new AdmissionRejected(AdmissionReason::ProviderProxyCredentialMissing->value);
            }
            if ($endpoint->protocol === ProxyProtocol::Https) {
                $proxyTls = $this->tls->proxyConfigurationFor($endpoint->host);
            }
        }
        $wire = $this->sealer->seal($request, $route, $destination,
            $this->tls->tlsConfigurationFor($request->url->origin, $target->id), $credential, $proxyTls, $proxy);
        $this->guard->prepare($plan);
        $this->operations->create(
            $operation,
            $profileId,
            $target->id,
            $timeouts,
            $lease instanceof ExecutionLease ? new Uuid($lease->attemptId->value) : null,
        );
        try {
            LogChannel::Network->debug('network.outbound_correlated', array_filter([
                'trace_id' => TraceId::current(),
                'physical_request_id' => $plan->physicalRequestId->value,
                'work_id' => $lease instanceof ExecutionLease ? $lease->workId->value->value : null,
                'attempt_id' => $lease instanceof ExecutionLease ? $lease->attemptId->value : $lease->id->value,
            ], static fn (?string $value): bool => $value !== null));
        } catch (\Throwable) {
        }
        $input = $this->reservations->prepare($wire->request, $operation, $selection, $policy, $work);
        $ticketIssuedNs = Monotonic::nanoseconds();
        $ticket = $this->reservations->enqueue($input, $work);
        if ($ticket instanceof DemandWait) {
            throw new ReservationDeferred($ticket);
        }
        $ticketSlackMs = max(0, $limits->ticketTtlMs - $requiredMs);
        // Оставляем время на ClaimSend и начало передачи после фиксации транзакции.
        $dispatchReserveMs = min(2_000, max(500, intdiv($ticketSlackMs, 2)));
        $ticketReserveDeadlineNs = $ticketIssuedNs + max(0, $ticketSlackMs - $dispatchReserveMs) * 1_000_000;
        $reserveDeadlineNs = min($waitDeadlineNs, $ticketReserveDeadlineNs);

        $permit = null;
        try {
            $permit = $this->reserveWithinWait($ticket, $input, $context, $reserveDeadlineNs, $requiredMs, $dispatchReserveMs, $revalidate);
            $now = $this->await($context, $permit, $permit->expiresAt, $reserveDeadlineNs, $requiredMs, $dispatchReserveMs, $revalidate);
            $remainingMs = intdiv(DatabaseClock::micros($permit->expiresAt) - DatabaseClock::micros($now), 1_000) - $requiredMs;
            if ($remainingMs < $dispatchReserveMs) {
                throw new ReservationDeferred(new DemandWait(DemandWaitReason::RateWait->value, new RetryAt($now->modify('+1 second'))));
            }
            $nowNs = Monotonic::nanoseconds();
            $claimDeadlineNs = min(
                $reserveDeadlineNs,
                $nowNs + max(0, $remainingMs - $dispatchReserveMs) * 1_000_000,
                $nowNs + $context->waitBudgetFor(new WorkDuration($requiredMs))->nanos(),
            );

            return new PreparedProviderNetwork($input, $permit, $wire, $claimDeadlineNs);
        } catch (\Throwable $failure) {
            // До возврата PreparedProviderNetwork владелец очистки здесь, после него — send gate.
            $this->cancelUnclaimed($permit ?? $ticket);

            throw $failure;
        }
    }

    public function cancelUnclaimed(DemandTicket|ScheduledPermit $reservation): void
    {
        try {
            $tenant = TenantKey::system();
            if ($reservation instanceof DemandTicket) {
                $this->demands->cancel($tenant, $reservation->operationId, $reservation->demandId);
            } elseif ($this->attempts->isPermitReservedUnclaimed($tenant, $reservation->permitId)) {
                $this->reservations->cancel($tenant, $reservation->ticket->operationId, $reservation->permitId);
            }
        } catch (\Throwable $cleanupFailure) {
            if (DatabaseFailureClassifier::isTransient($cleanupFailure)) {
                ProcessLog::dependencyUnavailable(Dependency::Database, $cleanupFailure);
            } else {
                ProcessLog::deliveryWarning('provider_reservation_cancel_failed', [
                    'exception' => $cleanupFailure::class,
                    'reason' => $cleanupFailure instanceof AdmissionRejected ? $cleanupFailure->reason : $cleanupFailure->getMessage(),
                ]);
            }
        }
    }

    /** @param \Closure(): void $revalidate */
    private function reserveWithinWait(DemandTicket $ticket, ReservationInput $input, ExecutionContext|OutboundExecutionContext $context,
        int $deadlineNs, int $requiredMs, int $dispatchReserveMs, \Closure $revalidate): ScheduledPermit
    {
        $lastWait = null;
        while (true) {
            try {
                $result = $this->reservations->reserve($ticket, $input);
            } catch (AdmissionRejected $denied) {
                if ($lastWait !== null && in_array($denied->reason, [AdmissionReason::ReservationDeadline->value, AdmissionReason::DemandTerminal->value], true)) {
                    throw new ReservationDeferred($lastWait);
                }

                throw $denied;
            }
            if ($result instanceof ScheduledPermit) {
                return $result;
            }
            if (! ProviderAdmissionPolicy::canWaitInline($result)) {
                throw new ReservationDeferred($result);
            }
            $this->await($context, $result, $ticket->expiresAt, $deadlineNs, $requiredMs, $dispatchReserveMs, $revalidate);
            $lastWait = $result;
        }
    }

    /** @param \Closure(): void $revalidate */
    private function await(
        ExecutionContext|OutboundExecutionContext $context,
        DemandWait|ScheduledPermit $reservation,
        \DateTimeImmutable $expiresAt,
        int $deadlineNs,
        int $requiredMs,
        int $dispatchReserveMs,
        \Closure $revalidate,
    ): \DateTimeImmutable {
        $db = $this->owners->connection();
        $now = DatabaseClock::now($db);
        // Прошедший slotAt допускает немедленный claim. Повторный reserve требует паузы.
        if ($reservation instanceof DemandWait && ! $reservation->retryAt->isAfter($now)) {
            throw new ReservationDeferred(ProviderAdmissionPolicy::futureWait($reservation, $now));
        }
        $wait = $reservation instanceof ScheduledPermit
            ? new DemandWait(DemandWaitReason::RateWait->value, new RetryAt($reservation->slotAt))
            : $reservation;
        $needed = new WorkDuration($requiredMs);
        $lease = $context->lease();
        $sliceExhausted = static fn (): SliceExhausted|AdmissionRejected => $lease instanceof ExecutionLease
            ? SliceExhausted::forWork($lease->workId->value->value)
            : new AdmissionRejected(AdmissionReason::SliceExhausted->value);
        while ($wait->retryAt->isAfter($now)) {
            $nowNs = Monotonic::nanoseconds();
            if (! $context->canStart($needed)) {
                throw $sliceExhausted();
            }
            $expiryMs = intdiv(DatabaseClock::micros($expiresAt) - DatabaseClock::micros($now), 1_000) - $requiredMs - $dispatchReserveMs;
            $reservationDeadlineNs = min($deadlineNs, $nowNs + max(0, $expiryMs) * 1_000_000);
            $sliceDeadlineNs = $nowNs + $context->waitBudgetFor($needed)->nanos();
            $effectiveDeadlineNs = min($reservationDeadlineNs, $sliceDeadlineNs);
            $delayUs = DatabaseClock::micros($wait->retryAt->value) - DatabaseClock::micros($now);
            if ($delayUs >= intdiv($effectiveDeadlineNs - $nowNs, 1_000)) {
                if ($sliceDeadlineNs < $reservationDeadlineNs) {
                    throw $sliceExhausted();
                }

                throw new ReservationDeferred($wait);
            }
            usleep(min(500_000, $delayUs));
            $context->tick();
            $revalidate();
            $now = DatabaseClock::now($db);
            if ($reservation instanceof DemandWait) {
                // Proxyma grants a permit only within its inline window before the slot. Re-reserve after
                // each chunk instead of sleeping until retryAt: the permit then holds the slot early and the
                // remaining wait runs with the permit, so the claim transaction re-checks every owner fence
                // after the wait instead of racing a change made at the very end of it.
                break;
            }
        }
        if (! $context->canStart($needed)) {
            throw $sliceExhausted();
        }
        $expiryMs = intdiv(DatabaseClock::micros($expiresAt) - DatabaseClock::micros($now), 1_000) - $requiredMs - $dispatchReserveMs;
        if (Monotonic::nanoseconds() >= $deadlineNs || $expiryMs < 0) {
            throw new ReservationDeferred(ProviderAdmissionPolicy::futureWait($wait, $now));
        }

        return $now;
    }
}
