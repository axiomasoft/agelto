<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Network as E;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Enums\Procurement\Proxy\ProbeState;
use App\Enums\Procurement\Proxy\ProxyPanel;
use App\Enums\Procurement\Proxy\ProxySlot;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Network\OutboundOwnershipLost;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Proxy\CallerOwnershipRepository;
use App\Repositories\Procurement\Proxy\ProbeHealthRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\TargetCatalogAdapter;
use App\Services\Procurement\Proxyma\Transport\StreamingCurlPhysicalTransport;
use App\Support\Telemetry\TraceId;
use App\Support\Time\Monotonic;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\Log;
use Proxyma\Application\Admission\DemandQueue;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Execution\OutboundExecutor;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Application\Extensions\ExtensionRuntime;
use Proxyma\Application\Health\ProbeCoordinator;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Application\Routing\RouteSelector;
use Proxyma\Application\Routing\StrategyRegistry;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Catalog\CandidateSnapshots;
use Proxyma\Contracts\Execution\FiniteExecutionPort;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\QueueLimits;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Execution as X;
use Proxyma\Domain\Policy\EffectivePolicy;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Domain\Routing\CandidateSnapshot;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\DatabaseClock;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;

/** Process owner и target mapping для одного immutable physical operation. */
final readonly class CallerExecutionPort implements FiniteExecutionPort
{
    private CallerWorkBudget $work;

    /**
     * @param  (\Closure(?X\ResponseDescriptor): void)|null  $onDeliveredResponse
     * @param  resource|null  $bodyStream
     */
    public function __construct(private OutboundRequestPlan $original, private ExecutionContext|OutboundExecutionContext $context,
        private CallerGate $gate, private UrlPolicy $origins, private TransferBudget $budget,
        private ?\Closure $onDeliveredResponse = null, private mixed $bodyStream = null,
        private CallerOwnershipRepository $records = new CallerOwnershipRepository,
        private ProbeHealthRepository $health = new ProbeHealthRepository,
    ) {
        $this->work = new CallerWorkBudget($context);
    }

    public function now(): \DateTimeImmutable
    {
        return DatabaseClock::now(app(ProcessOwnerAuthority::class)->connection());
    }

    public function canStart(X\Duration $required): bool
    {
        return $this->work->canStart($required);
    }

    public function redirectTarget(X\Uuid $from, X\SafeUrl $destination): ?X\Uuid
    {
        if (! $this->origins->allows(new SafeUrl($destination->reveal()))) {
            return null;
        }
        $source = app(TargetCatalogAdapter::class)->sourceFor($from);
        if ($source === null) {
            return null;
        }
        $mapped = $this->records->redirectTarget($source, $destination->origin->value());
        if (! is_string($mapped)) {
            return null;
        }
        $id = new X\Uuid($mapped);
        app(TargetCatalogAdapter::class)->redirect($from, $id, $destination->origin);

        return $id;
    }

    public function executeAttempt(X\OutboundRequest $request, X\RouteSelectionContext $routes, int $attempt, int $redirects): X\PhysicalExecutionResult|X\ExecutionResult
    {
        $context = $this->context;
        $source = app(TargetCatalogAdapter::class)->sourceFor($request->targetId) ?? throw new AdmissionRejected(AdmissionReason::TargetMissing->value);
        $plan = new OutboundRequestPlan(new ProcessUuid($request->operationId->value), new ProcessUuid($source->id),
            $request->method, new SafeUrl($request->url->reveal()), $this->original->profile, $this->original->trafficClass,
            $this->original->idempotency, $request->body === null ? null : new ContentHash($request->body->hash->hex),
            $this->original->sendLimit, $this->original->adapterClaim);
        if (! $this->origins->allows($plan->url)) {
            return new X\ExecutionBlocked(X\BlockedReason::UrlPolicyDenied);
        }
        $gate = $this->gate;
        $context->tick();
        $tenant = TenantKey::system();
        $targetId = $request->targetId;
        $lease = $context->lease();
        $probe = $lease instanceof OutboundOperationHandle && $lease->kind === E\OutboundOperationKind::Probe;
        $notification = $source->provider_key === ProviderKey::TELEGRAM && $source->capability === SourceCapability::Notification->value
            && $lease instanceof OutboundOperationHandle && $this->records->isCaller($lease->id->value, OutboundCallerCode::NotificationTelegram->value);
        $path = (string) parse_url($plan->url->reveal(), PHP_URL_PATH);
        $uuid = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
        $hubReadCaller = match (true) {
            $path === '/v1/catalog' => OutboundCallerCode::LlmAgentHubCatalog->value,
            $path === '/v1/webhooks' => OutboundCallerCode::LlmAgentHubWebhooks->value,
            preg_match("~^/v1/jobs/(?:by-idempotency/{$uuid}|{$uuid}/(?:receipt|result))$~D", $path) === 1 => OutboundCallerCode::LlmAgentHubJob->value,
            default => null,
        };
        $hubService = $source->provider_key === ProviderKey::AGENTHUB && $source->capability === SourceCapability::Provider->value
            && (($lease instanceof OutboundOperationHandle && $plan->method === 'GET' && $plan->bodyHash === null && $hubReadCaller !== null
                    && $this->records->isCaller($lease->id->value, $hubReadCaller))
                || ($lease instanceof OutboundOperationHandle && $plan->method === 'POST' && $path === '/v1/webhooks'
                    && $this->records->isCaller($lease->id->value, OutboundCallerCode::LlmAgentHubWebhooks->value))
                || ($lease instanceof ExecutionLease
                    && (($lease->stage === StageCode::Extraction
                            && (($plan->method === 'GET' && preg_match('~^/v1/jobs/(?:by-idempotency/)?[a-f0-9-]{36}(?:/receipt|/result)?$~D', $path))
                                || ($plan->method === 'POST' && ($path === '/v1/files' || preg_match('~^/v1/jobs/[a-f0-9-]{36}/cancel$~D', $path)))))
                        || ($lease->stage === StageCode::Screening
                            && $this->isValidScreeningHubPoll($lease, $plan, $path)))));
        $billingService = $source->provider_key === ProviderKey::OPENAI && $source->capability === SourceCapability::Provider->value
            && $lease instanceof OutboundOperationHandle && $plan->method === 'GET' && $plan->bodyHash === null
            && $path === '/v1/organization/costs'
            && $this->records->isCaller($lease->id->value, OutboundCallerCode::LlmOpenAiCosts->value);
        $directBatchCaller = $source->capability === SourceCapability::Provider->value
            && $lease instanceof OutboundOperationHandle
            && in_array($lease->kind, [E\OutboundOperationKind::Diagnostic, E\OutboundOperationKind::Probe], true)
            ? $this->resolveDirectBatchCaller($source->provider_key, $plan, $path)
            : null;
        $directBatchService = $directBatchCaller !== null
            && $this->records->isCaller($lease->id->value, $directBatchCaller);
        $evalStandalone = $source->capability === SourceCapability::Provider->value
            && $lease instanceof OutboundOperationHandle
            && $lease->kind === E\OutboundOperationKind::Standalone
            && (
                ($this->records->isCaller($lease->id->value, OutboundCallerCode::EvalStandalone->value)
                    && $this->records->isSending($plan->physicalRequestId->value))
                || ($source->provider_key === ProviderKey::AGENTHUB
                    && $plan->method === 'GET'
                    && $plan->bodyHash === null
                    && preg_match("~^/v1/jobs/(?:by-idempotency/{$uuid}|{$uuid}(?:/(?:receipt|result))?)$~D", $path) === 1
                    && $this->records->isCaller($lease->id->value, OutboundCallerCode::EvalAgentHubRead->value))
                || ($source->provider_key === ProviderKey::AGENTHUB
                    && $plan->method === 'POST'
                    && $plan->bodyHash !== null
                    && $path === '/v1/files'
                    && $this->records->isCaller($lease->id->value, OutboundCallerCode::EvalAgentHubUpload->value))
            );
        if ($source->provider_key !== null && ! $notification && ! $hubService && ! $billingService && ! $directBatchService && ! $evalStandalone
            && ! ($probe && in_array($plan->method, ['GET', 'HEAD'], true)
                && $this->records->isCaller($lease->id->value, OutboundCallerCode::NetworkProbe->value))) {
            throw new AdmissionRejected(AdmissionReason::ProviderOwnerRequired->value);
        }
        $settings = CallerPolicyContext::resolve($plan, $context);
        $effective = app(PolicyResolver::class)->resolveEffective($settings->subjects, $targetId, $settings->slot, panelKey: $settings->panel, bypassCache: true);
        $callerTimeouts = $request->timeouts;
        $maxAttempts = min($callerTimeouts->maxAttempts, $effective->timeouts->maxAttempts);
        $delays = array_slice($callerTimeouts->retryDelaysMs, 0, $maxAttempts - 1);
        if ($maxAttempts <= 1) {
            $delays = [];
        } elseif (($effective->explanations['retry.delays_ms']->explicit ?? false) && $effective->timeouts->retryDelaysMs !== []) {
            $delays = [];
            foreach (array_slice($effective->timeouts->retryDelaysMs, 0, $maxAttempts - 1) as $i => $delay) {
                $delays[] = min($callerTimeouts->retryDelaysMs[$i] ?? PHP_INT_MAX, $delay);
            }
        }
        $total = min($callerTimeouts->totalTimeoutMs, $effective->timeouts->totalTimeoutMs);
        $cleanup = max($callerTimeouts->cleanupMarginMs, $effective->timeouts->cleanupMarginMs);
        if ($settings->panel === ProxyPanel::Provider->value && $settings->slot === ProxySlot::Llm->value) {
            $total = ProviderAdmissionPolicy::transferMs(app(QueueLimits::class), $total, $cleanup, AdmissionReason::ReservationDeadline->value);
        }
        $timeouts = new X\RequestTimeoutPolicy(
            min($total, $callerTimeouts->connectTimeoutMs, $effective->timeouts->connectTimeoutMs),
            min($total, $callerTimeouts->readTimeoutMs, $effective->timeouts->readTimeoutMs), $total,
            $cleanup, $maxAttempts,
            min($maxAttempts, $callerTimeouts->maxDistinctRoutes, $effective->timeouts->maxDistinctRoutes),
            min($callerTimeouts->maxRedirects, $effective->timeouts->maxRedirects), retryDelaysMs: $delays);
        $request = new X\OutboundRequest($request->operationId, $request->targetId, $request->method, $request->url,
            $timeouts, $request->idempotency, $request->headers, $request->body, $settings->slot,
            responseProfile: $request->responseProfile, outcomePolicyKey: $request->outcomePolicyKey);
        $bindings = $gate->routePolicy();
        $profile = $effective->routeProfileId ?? ($bindings->profileId === null ? null : app(BindingAdapter::class)->activeProfile($bindings->profileId)->id);
        if ($bindings->directOnly && $bindings->profileId !== null
            && ! $profile?->equals(app(BindingAdapter::class)->activeProfile($bindings->profileId)->id)) {
            throw new AdmissionRejected(AdmissionReason::DirectProfileRequired->value);
        }
        if ($profile === null) {
            throw new AdmissionRejected(AdmissionReason::ProfileMissing->value);
        }
        $purpose = $lease instanceof ExecutionLease || $lease->kind === E\OutboundOperationKind::Standalone
            ? X\DemandPurpose::Ordinary : X\DemandPurpose::Diagnostic;
        $probeRoute = null;
        if ($probe) {
            $preflight = new X\WireRequest($request->operationId, $request->operationId, $request->targetId, $effective->effectiveRevision,
                $request->method, $request->url, $request->timeouts, min($lease->leaseUntil, $lease->deadlineAt),
                $request->headers, $request->body, $request->idempotency, $purpose, trafficClass: $request->trafficKey,
                responseProfile: $request->responseProfile);
            $normal = app(RouteSelector::class)->select($tenant, $profile, $effective, $preflight, $routes);
            $probeRoute = $this->probeRoute(snapshot: $normal->snapshot, target: $targetId, policy: $effective,
                allowBootstrap: $normal->route === null);
            if ($probeRoute !== null) {
                $purpose = X\DemandPurpose::Probe;
            } elseif ($normal->route === null) {
                throw new AdmissionRejected(AdmissionReason::ProbeRouteMissing->value);
            }
        }
        $networkProbe = $purpose === X\DemandPurpose::Probe;
        $owner = app(ProcessOwnerAuthority::class)->reference($lease,
            $source->provider_key === null ? null : new ProviderKey($source->provider_key),
            networkPurpose: $probe ? $purpose : null, probe: $networkProbe ? new X\Uuid($plan->physicalRequestId->value) : null);
        $deadline = $lease instanceof ExecutionLease ? $lease->leaseUntil : min($lease->leaseUntil, $lease->deadlineAt);
        $operation = new X\OperationCorrelation(new X\Uuid($plan->physicalRequestId->value), $owner, $deadline,
            $plan->physicalRequestId->value, $purpose, $networkProbe ? new X\Uuid($plan->physicalRequestId->value) : null);
        $timeouts = $request->timeouts;
        $packageContext = new X\ExecutionContext($operation, $settings->subjects, new X\Duration($context->remainingSlice()->milliseconds),
            Monotonic::nanoseconds() + $context->remainingSlice()->nanos());
        $parent = $lease instanceof ExecutionLease ? $lease->attemptId->value
            : $this->records->parentAttempt($lease->id->value);
        app(OperationCommands::class)->create($operation, $profile, $targetId, $timeouts, is_string($parent) ? new X\Uuid($parent) : null);
        try {
            LogChannel::Network->debug('network.outbound_correlated', array_filter([
                'trace_id' => TraceId::current(),
                'physical_request_id' => $plan->physicalRequestId->value,
                'work_id' => $lease instanceof ExecutionLease ? $lease->workId->value->value : null,
                'attempt_id' => $lease instanceof ExecutionLease ? $lease->attemptId->value : (is_string($parent) ? $parent : null),
            ], static fn (?string $value): bool => $value !== null));
        } catch (\Throwable) {
        }
        app(AdapterSendGuard::class)->prepare($plan);
        if ($probeRoute !== null) {
            $this->prepareProbe(plan: $plan, request: $request, operation: $operation,
                profile: $profile, effective: $effective, route: $probeRoute);
        }
        $cancelled = static function () use ($context): bool {
            try {
                $context->tick();

                return false;
            } catch (OutboundOwnershipLost|ExecutionInterrupted) {
                return true;
            }
        };
        $transport = $this->resolveTransport($plan->profile->maxEntityBytes, $bindings->directOnly, $cancelled);
        $executorParams = [
            'policies' => new CallerPolicyResolver(app(PolicyResolver::class), $settings->panel),
            'transport' => $transport,
        ];
        if ($this->original->excludedEgressIds !== []) {
            $executorParams['selector'] = new RouteSelector(
                new EgressExcludingSnapshots(app(CandidateSnapshots::class), $this->original->excludedEgressIds),
                app(StrategyRegistry::class),
                app(ExtensionRuntime::class),
                app(ProxymaOptions::class)->extensions->routeFilters,
            );
        }
        $result = app()->makeWith(OutboundExecutor::class, $executorParams)
            ->executeAttempt($request, $packageContext, $routes, $attempt, $redirects);
        if ($result instanceof X\ExecutionDeferred || $result instanceof X\ExecutionBlocked) {
            $this->cancelUnclaimedDemand($operation);
        }
        if ($result instanceof X\PhysicalExecutionResult) {
            $this->budget->wire($result->result->wireBytes);
            $this->budget->entity($result->result->decodedBytes);
            $this->onDeliveredResponse?->__invoke($result->result->response);
        }

        return $result;
    }

    private function cancelUnclaimedDemand(X\OperationCorrelation $operation): void
    {
        try {
            $demand = $this->records->unclaimedDemand($operation);
            if ($demand !== null) {
                app(DemandQueue::class)->cancel($operation->owner->tenantKey, $operation->operationId, $demand);
            }
        } catch (\Throwable $failure) {
            // Сбой очистки не подменяет исход admission. Пакет закроет билет по TTL.
            ProcessLog::deliveryWarning('proxyma_demand_cleanup_failed', [
                'operation_id' => $operation->operationId->value, 'exception' => $failure::class,
            ]);
        }
    }

    private function probeRoute(CandidateSnapshot $snapshot, X\Uuid $target, EffectivePolicy $policy, bool $allowBootstrap): ?Route
    {
        $profile = $snapshot->profile;
        if ($profile === null) {
            return null;
        }
        $db = app(ProcessOwnerAuthority::class)->connection();
        [$targetState, $profileState] = $this->health->targetAndProfile($db, $target, $profile->id);
        if ($targetState === 'blocked' || $profileState === 'blocked') {
            return null;
        }

        $targetRecovery = null;
        $routeRecovery = null;
        $bootstrap = null;
        foreach ($snapshot->candidates as $candidate) {
            $route = $candidate->route;
            if ($route === null || ! $route->enabled || $route->isRetired() || ! $policy->allowsRoute(route: $route, profile: $profile)) {
                continue;
            }
            [$routeState, $pairState] = $this->health->routeAndTarget($db, $target, $route);
            $states = [$profileState, $targetState, $routeState, $pairState];
            if (in_array(ProbeState::Blocked->value, $states, true)) {
                continue;
            }
            if ($routeState === ProbeState::Due->value || $pairState === ProbeState::Due->value) {
                $routeRecovery ??= $route;

                continue;
            }
            // When the target itself is due, another eligible route distinguishes target recovery
            // from a repeat failure of the previously probed pair.
            if ($targetState === ProbeState::Due->value || $profileState === ProbeState::Due->value) {
                $targetRecovery ??= $route;
            }
            if ($allowBootstrap && in_array(ProbeState::Unknown->value, $states, true)) {
                $bootstrap ??= $route;
            }
        }

        return $targetRecovery ?? $routeRecovery ?? $bootstrap;
    }

    /** Unlocked candidate read. ProbeCoordinator rechecks the selected route and health under locks. */
    private function prepareProbe(OutboundRequestPlan $plan,
        X\OutboundRequest $request, X\OperationCorrelation $operation, X\Uuid $profile, EffectivePolicy $effective, Route $route): void
    {
        $wire = new X\WireRequest($request->operationId, new X\Uuid($plan->physicalRequestId->value), $request->targetId,
            $effective->effectiveRevision, $request->method, $request->url, $request->timeouts, $operation->deadlineAt,
            $request->headers, $request->body, $request->idempotency, X\DemandPurpose::Probe, trafficClass: $request->trafficKey,
            responseProfile: $request->responseProfile);
        $selection = new X\RouteSelection($route->id, $route->kind, $profile, $route->endpointId, $route->credentialVersion, $route->egress, $route->independenceGroup);
        // Consumer exception: начальный unknown становится due probe; PostgreSQL остаётся authority времени.
        $this->health->prepareUnknownHealth($request->targetId, $route);
        $input = app(ReservationService::class)->prepare($wire, $operation, $selection, $effective, $this->work);
        app(ProbeCoordinator::class)->claim($input, min(300, $plan->profile->totalSeconds + 30));
    }

    /** @param  (\Closure(): bool)  $cancelled */
    private function resolveTransport(int $maxResponseBytes, bool $directOnly, \Closure $cancelled): PhysicalTransport
    {
        return $this->wrapStreamingTransport(
            app()->makeWith(PhysicalTransport::class, [
                'maxResponseBytes' => $maxResponseBytes,
                'directOnly' => $directOnly,
                'cancelled' => $cancelled,
            ]),
            $maxResponseBytes,
            $directOnly,
            $cancelled,
        );
    }

    /** @param  (\Closure(): bool)  $cancelled */
    private function wrapStreamingTransport(PhysicalTransport $transport, int $maxResponseBytes, bool $directOnly, \Closure $cancelled): PhysicalTransport
    {
        if ($this->bodyStream !== null && $transport instanceof PhysicalHttpTransport) {
            $logger = app()->bound('log') ? Log::channel('network') : null;

            return new StreamingCurlPhysicalTransport(
                app(ConnectionScope::class),
                app(WireSealer::class),
                $this->bodyStream,
                $maxResponseBytes,
                $cancelled,
                $directOnly,
                storage_path('app/private/proxyma-tmp'),
                $logger,
            );
        }

        return $transport;
    }

    private function isValidScreeningHubPoll(ExecutionLease $lease, OutboundRequestPlan $plan, string $path): bool
    {
        if ($plan->method !== 'GET' || $plan->bodyHash !== null) {
            return false;
        }
        $uuid = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
        if (preg_match("~^/v1/jobs/(?:by-idempotency/{$uuid}|{$uuid}(?:/receipt|/result)?)$~D", $path) !== 1) {
            return false;
        }

        $activeWork = $this->records->activeWork($lease);
        if (! $activeWork) {
            return false;
        }

        $mapping = app(AnalysisRequestRepository::class);
        $link = $mapping->active($lease->workId);
        if ($link === null || $link->expectedWorkInputHash != $lease->inputHash) {
            return false;
        }

        $operation = app(AsyncOperationRepository::class)->get($link->physicalCallId);
        if ($operation === null) {
            return false;
        }

        try {
            $run = app(AnalysisRepository::class)->getRun($link->analysisRunId);
            $call = app(RequestRepository::class)->get($link->physicalCallId);
            $scope = match ($call->inputHash) {
                $run->columnMapperInputHash()->hex => TaskPurpose::ColumnMapper,
                $run->screeningSecondOpinionInputHash()->hex => FailoverScope::ScreeningSecondOpinion->value,
                default => null,
            };
            $llm = $mapping->effectiveContext($run, $lease->workId, $scope);
            if ($llm != $call->context
                || $llm->provider !== BuiltinProvider::AgentHub->value
                || $operation->string('connection_id') !== ($llm->options['connection_id'] ?? null)) {
                return false;
            }
            $connection = AgeltoAgentHubConnection::configured($operation->string('connection_id'));
            if (! $plan->url->origin->equals(CanonicalOrigin::fromUrl($connection->origin))) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $job = $operation->nullableString('remote_job_id');
        $allowedPaths = $job === null
            ? ['/v1/jobs/by-idempotency/'.$link->physicalCallId]
            : ['/v1/jobs/'.$job, '/v1/jobs/'.$job.'/receipt', '/v1/jobs/'.$job.'/result'];

        return in_array($path, $allowedPaths, true);
    }

    private function resolveDirectBatchCaller(?string $providerKey, OutboundRequestPlan $plan, string $path): ?string
    {
        if (! in_array($providerKey, [ProviderKey::OPENAI, ProviderKey::GEMINI], true)) {
            return null;
        }

        $rawUrl = $plan->url->reveal();
        $query = parse_url($rawUrl, PHP_URL_QUERY);
        $hasNoQuery = $query === null && ! str_contains($rawUrl, '?');

        if ($providerKey === ProviderKey::OPENAI
            && $plan->method === 'POST'
            && $plan->bodyHash !== null
            && $hasNoQuery
            && $path === '/v1/files') {
            return OutboundCallerCode::LlmDirectBatchUpload->value;
        }

        if ($plan->method !== 'GET' || $plan->bodyHash !== null) {
            return null;
        }

        if ($hasNoQuery) {
            if (($providerKey === ProviderKey::OPENAI && preg_match('~^/v1/batches/[A-Za-z0-9_-]{1,160}$~D', $path) === 1)
                || ($providerKey === ProviderKey::GEMINI && preg_match('~^/v1(?:beta)?/batches/[A-Za-z0-9_-]{1,160}$~D', $path) === 1)) {
                return OutboundCallerCode::LlmDirectBatchPoll->value;
            }

            if ($providerKey === ProviderKey::OPENAI && preg_match('~^/v1/files/[A-Za-z0-9_-]{1,160}/content$~D', $path) === 1) {
                return OutboundCallerCode::LlmDirectBatchDownload->value;
            }

            return null;
        }

        if (is_string($query) && $query !== '' && $this->isValidDirectBatchReconcileRequest($providerKey, $path, $query)) {
            return OutboundCallerCode::LlmDirectBatchReconcile->value;
        }

        return null;
    }

    private function isValidDirectBatchReconcileRequest(string $providerKey, string $path, string $query): bool
    {
        $isOpenAi = $providerKey === ProviderKey::OPENAI && $path === '/v1/batches';
        $isGemini = $providerKey === ProviderKey::GEMINI && preg_match('~^/v1(?:beta)?/batches$~D', $path) === 1;
        if (! $isOpenAi && ! $isGemini) {
            return false;
        }

        $params = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '' || ! str_contains($pair, '=')) {
                return false;
            }
            [$rawKey, $rawValue] = explode('=', $pair, 2);
            if ($rawKey === '' || preg_match('/^[A-Za-z]+$/D', $rawKey) !== 1 || isset($params[$rawKey])) {
                return false;
            }
            $params[$rawKey] = rawurldecode($rawValue);
        }

        if ($isOpenAi) {
            if (array_diff(array_keys($params), ['limit', 'after']) !== [] || ! isset($params['limit'])) {
                return false;
            }
            if (preg_match('/^[1-9][0-9]{0,2}$/D', $params['limit']) !== 1 || (int) $params['limit'] < 1 || (int) $params['limit'] > 100) {
                return false;
            }

            return ! isset($params['after']) || preg_match('/^[A-Za-z0-9_-]{1,160}$/D', $params['after']) === 1;
        }

        if (array_diff(array_keys($params), ['pageSize', 'pageToken']) !== [] || ! isset($params['pageSize'])) {
            return false;
        }
        if (preg_match('/^[1-9][0-9]{0,2}$/D', $params['pageSize']) !== 1 || (int) $params['pageSize'] < 1 || (int) $params['pageSize'] > 100) {
            return false;
        }

        return ! isset($params['pageToken']) || preg_match('/^[A-Za-z0-9_.~+\/=-]{1,512}$/D', $params['pageToken']) === 1;
    }
}
