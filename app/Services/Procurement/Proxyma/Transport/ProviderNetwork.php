<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Transport;

use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Repositories\Procurement\Proxy\TargetMappingRepository;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\TargetCatalogAdapter;
use App\Support\Time\Monotonic;
use ControLlm\Application\Execution\ProviderWireRequest;
use Proxyma\Application\Admission\DemandQueue;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Application\Routing\RouteSelector;
use Proxyma\Contracts\Admission\WorkBudget;
use Proxyma\Contracts\Catalog\CatalogQueries;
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
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\EffectivePolicy;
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
        private TargetMappingRepository $mappings = new TargetMappingRepository,
    ) {}

    /** @param \Closure(): void $revalidate */
    public function prepare(OutboundRequestPlan $plan, ProviderWireRequest $provider, ExecutionContext $context,
        #[\SensitiveParameter] string $apiKey, int $waitDeadlineNs, \Closure $revalidate): PreparedProviderNetwork
    {
        $tenant = TenantKey::system();
        $source = $this->mappings->providerSource($this->owners->connection(), $plan->targetId->value, $provider->operation->context->provider);
        if ($source === null || ! is_string($source->target_key)) {
            throw new AdmissionRejected('provider_target_mismatch');
        }
        $target = $this->targets->provider(new ProviderKey($provider->operation->context->provider), $source->target_key);
        $subjects = new SubjectChain(new SubjectRef($tenant, 'provider', $provider->operation->context->provider));
        $policy = self::withoutProbeBudgets(
            $this->policies->resolveEffective($subjects, $target->id, 'llm', panelKey: 'agelto.provider', bypassCache: true),
        );
        $profileId = $policy->routeProfileId ?? throw new AdmissionRejected('provider_profile_missing');
        $owner = $this->owners->reference($context->lease(), new ProviderKey($provider->operation->context->provider));
        $operation = new OperationCorrelation(new Uuid($plan->physicalRequestId->value), $owner,
            $context->lease()->leaseUntil, $plan->physicalRequestId->value);
        $limits = app(QueueLimits::class);
        $cleanup = $policy->timeouts->cleanupMarginMs;
        // Proxyma admits a send only when transfer and cleanup both fit before the ticket expires.
        $usable = $limits->ticketTtlMs - $cleanup - 1_000;
        if ($usable < 1) {
            throw new AdmissionRejected('provider_timeout_unfit');
        }
        $totalMs = min($policy->timeouts->totalTimeoutMs, $plan->profile->totalSeconds * 1000, $usable);
        $timeouts = new RequestTimeoutPolicy(
            min($totalMs, $policy->timeouts->connectTimeoutMs, $plan->profile->connectSeconds * 1000),
            min($totalMs, $policy->timeouts->readTimeoutMs, $plan->profile->lowSpeedSeconds * 1000),
            $totalMs,
            $cleanup,
        );
        $work = new class($context) implements WorkBudget
        {
            public function __construct(private ExecutionContext $context) {}

            public function canStart(Duration $required): bool
            {
                $this->context->tick();

                return $this->context->canStart(new \App\Dto\Procurement\Process\Primitives\Duration($required->milliseconds));
            }
        };
        $packageContext = new PackageContext($operation, $subjects, new Duration($timeouts->totalTimeoutMs + $timeouts->cleanupMarginMs),
            Monotonic::nanoseconds() + ($timeouts->totalTimeoutMs + $timeouts->cleanupMarginMs) * 1_000_000);
        $request = new WireRequest($operation->operationId, new Uuid($plan->physicalRequestId->value), $target->id,
            $policy->effectiveRevision, $provider->method, new SafeUrl($provider->endpoint), $timeouts, $operation->deadlineAt,
            new PreparedHeaders($provider->preparedHeaders($apiKey, $plan->physicalRequestId->value)),
            in_array($provider->method, ['GET', 'HEAD'], true) ? null : WireBody::fromString($provider->body),
            $provider->method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            trafficClass: 'llm', responseProfile: new ResponseProfile('raw', $plan->profile->maxEntityBytes,
                $plan->profile->maxEntityBytes, $plan->profile->maxEntityBytes));
        $destination = $this->destinations->resolve($request->url, $packageContext, $timeouts->connectTimeoutMs, $target);
        $selected = $this->selector->select($tenant, $profileId, $policy, $request, new RouteSelectionContext);
        $route = $selected->route ?? throw new AdmissionRejected('provider_route_unavailable');
        $selection = $selected->selection ?? throw new AdmissionRejected('provider_route_unavailable');
        $proxy = null;
        $credential = null;
        $proxyTls = null;
        if ($route->kind === RouteKind::Proxy) {
            $endpoint = $route->endpointId === null ? null : $this->catalog->findEndpoint($route->tenantKey, $route->endpointId);
            if ($endpoint === null || $endpoint->isRetired()) {
                throw new AdmissionRejected('provider_proxy_missing');
            }
            $proxy = $this->proxies->resolve($endpoint, $timeouts->connectTimeoutMs);
            if ($endpoint->credential !== null) {
                $credential = $this->secrets->resolve($endpoint->credential, $route->tenantKey)
                    ?? throw new AdmissionRejected('provider_proxy_credential_missing');
            }
            if ($endpoint->protocol === ProxyProtocol::Https) {
                $proxyTls = $this->tls->proxyConfigurationFor($endpoint->host);
            }
        }
        $wire = $this->sealer->seal($request, $route, $destination,
            $this->tls->tlsConfigurationFor($request->url->origin, $target->id), $credential, $proxyTls, $proxy);
        $this->guard->prepare($plan);
        $this->operations->create($operation, $profileId, $target->id, $timeouts, new Uuid($context->lease()->attemptId->value));
        $input = $this->reservations->prepare($wire->request, $operation, $selection, $policy, $work);
        $ticketIssuedNs = Monotonic::nanoseconds();
        $ticket = $this->reservations->enqueue($input, $work);
        if ($ticket instanceof DemandWait) {
            throw new ReservationDeferred($ticket);
        }
        $requiredMs = $timeouts->totalTimeoutMs + $timeouts->cleanupMarginMs;
        $ticketSlackMs = max(0, $limits->ticketTtlMs - $requiredMs);
        // Reserve post-claim headroom for ClaimSend + transport setup so AuthorizedWireRequest::consume never expires after commit.
        $dispatchReserveMs = min(2_000, max(500, intdiv($ticketSlackMs, 2)));
        $ticketReserveDeadlineNs = $ticketIssuedNs + max(0, $ticketSlackMs - $dispatchReserveMs) * 1_000_000;
        $reserveDeadlineNs = min($waitDeadlineNs, $ticketReserveDeadlineNs);

        $permit = null;
        $lastWait = null;
        try {
            $permit = $this->reserveWithinWait($ticket, $input, null);
            while ($permit instanceof DemandWait && Monotonic::nanoseconds() < $reserveDeadlineNs) {
                $lastWait = $permit;
                usleep(100_000);
                $revalidate();
                if (Monotonic::nanoseconds() >= $reserveDeadlineNs) {
                    break;
                }
                $permit = $this->reserveWithinWait($ticket, $input, $lastWait);
            }
            if ($permit instanceof DemandWait) {
                throw new ReservationDeferred($permit);
            }
            $db = $this->owners->connection();
            $now = DatabaseClock::now($db);
            while ($permit->slotAt > $now && Monotonic::nanoseconds() < $reserveDeadlineNs) {
                usleep(100_000);
                $revalidate();
                $now = DatabaseClock::now($db);
            }
            $remainingMs = intdiv(DatabaseClock::micros($permit->expiresAt) - DatabaseClock::micros($now), 1_000) - $requiredMs;
            if ($permit->slotAt > $now || $remainingMs < $dispatchReserveMs) {
                try {
                    $this->reservations->cancel($tenant, $operation->operationId, $permit->permitId);
                } catch (\Throwable) {
                    // Best-effort permit cancel; TTL expiry also prevents late claim.
                }
                $retryAt = $permit->slotAt > $now ? $permit->slotAt : $now->modify('+1 second');
                throw new ReservationDeferred(new DemandWait('rate_wait', new RetryAt($retryAt)));
            }
        } finally {
            if (! $permit instanceof ScheduledPermit) {
                try {
                    $this->demands->cancel($tenant, $operation->operationId, $ticket->demandId);
                } catch (\Throwable) {
                    // Best-effort cleanup of an unreserved demand must not mask the caller's rejection or interruption.
                }
            }
        }

        return new PreparedProviderNetwork($input, $permit, $wire, $reserveDeadlineNs);
    }

    /** Probe limits in `pxm_budgets` must not throttle ordinary LLM generation traffic. */
    public static function withoutProbeBudgets(EffectivePolicy $policy): EffectivePolicy
    {
        $filtered = array_values(array_filter(
            $policy->budgets,
            static fn (BudgetConstraint $budget): bool => ! str_starts_with($budget->scopeKey, 'probe:'),
        ));
        if (count($filtered) === count($policy->budgets)) {
            return $policy;
        }

        return new EffectivePolicy(
            tenantKey: $policy->tenantKey,
            subjectChain: $policy->subjectChain,
            targetId: $policy->targetId,
            destinationPolicyKey: $policy->destinationPolicyKey,
            trafficKey: $policy->trafficKey,
            routeProfileId: $policy->routeProfileId,
            routeProfileKey: $policy->routeProfileKey,
            routeProfileRevision: $policy->routeProfileRevision,
            allowedProfileKeys: $policy->allowedProfileKeys,
            timeouts: $policy->timeouts,
            retryDelaysDisabled: $policy->retryDelaysDisabled,
            allowDirectRoute: $policy->allowDirectRoute,
            strategyKey: $policy->strategyKey,
            outcomePolicyKey: $policy->outcomePolicyKey,
            deniedRoutes: $policy->deniedRoutes,
            allowedDestinations: $policy->allowedDestinations,
            budgets: $filtered,
            values: $policy->values,
            disabledSettings: $policy->disabledSettings,
            layerRevisions: $policy->layerRevisions,
            appliedLayers: $policy->appliedLayers,
            explanations: $policy->explanations,
            effectiveRevision: $policy->effectiveRevision,
            policyHash: $policy->policyHash,
            schemaVersion: $policy->schemaVersion,
            authorityVersions: $policy->authorityVersions,
        );
    }

    private function reserveWithinWait(DemandTicket $ticket, ReservationInput $input, ?DemandWait $lastWait): ScheduledPermit|DemandWait
    {
        try {
            return $this->reservations->reserve($ticket, $input);
        } catch (AdmissionRejected $denied) {
            if ($lastWait !== null && in_array($denied->reason, ['reservation_deadline', 'demand_terminal'], true)) {
                throw new ReservationDeferred($lastWait);
            }

            throw $denied;
        }
    }
}
