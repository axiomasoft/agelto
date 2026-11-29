<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Llm\AgentHub\AgentHubCatalogTransport;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\CallerSendFacts;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Support\Database\TransactionGuard;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

final readonly class AgentHubNetwork implements AgentHubCatalogTransport
{
    public function __construct(
        private CallerOutbound $outbound,
        private OutboundOperationRepository $operations,
        private ProcessTransaction $transactions,
        private ProfileResolver $profiles,
        private SourceCatalogRepository $targets,
    ) {}

    public function catalog(AgentHubConnection $connection): Response
    {
        return $this->readOutsideWork($connection, '/v1/catalog', 'agenthub.catalog');
    }

    /** @return \Closure(string, string, ?string=, ?string=): Response */
    public function forFinancialRecovery(AgentHubConnection $connection, string $physical, ?string $job, bool $result = false): \Closure
    {
        $path = $job === null ? '/v1/jobs/by-idempotency/'.$physical : '/v1/jobs/'.$job.($result ? '/result' : '/receipt');

        return function (string $method, string $requestedPath, ?string $body = null, ?string $type = null) use ($connection, $path): Response {
            if ($method !== 'GET' || $requestedPath !== $path || $body !== null || $type !== null) {
                throw new OperationDenied('consumer_operation_drift');
            }

            return $this->readOutsideWork($connection, $path, 'agenthub.job');
        };
    }

    private function readOutsideWork(AgentHubConnection $connection, string $path, string $profileCode): Response
    {
        TransactionGuard::forbidActive('AgentHub service read');
        $target = $this->targets->targetForCall(null, 'agenthub', 'provider', $connection->origin)
            ?? throw new OperationDenied('provider_target_missing');
        $profile = $this->registeredProfile($target->string('endpoint_policy'), $profileCode);
        $url = new SafeUrl($connection->origin.$path);
        $plan = new OutboundRequestPlan(ProcessUuid::random(), new ProcessUuid($target->string('id')), 'GET', $url,
            $profile, TrafficClass::Diagnostic, IdempotencyClass::ReadOnly, sendLimit: 1);
        $routes = $this->profiles->profile(provider: true);
        $probe = CallerSendFacts::needsProbe($routes, $plan->targetId->value);
        $token = ProcessUuid::random();
        $deadline = $profile->totalSeconds + 35;
        $handle = $this->transactions->run(fn () => $this->operations->open(
            ProcessUuid::random(), $token, $probe ? OutboundOperationKind::Probe : OutboundOperationKind::Diagnostic,
            null, 'llm.'.$profileCode, ContentHash::of(json_encode($profile->toArray(), JSON_THROW_ON_ERROR)),
            ['system', 'provider:agenthub'], $deadline, $deadline, probeToken: $probe ? $token : null,
            providerKey: new ProviderKey('agenthub'),
        ));
        try {
            $context = new OutboundExecutionContext($handle,
                fn ($lease) => $this->transactions->run(fn () => $this->operations->renew($lease, $deadline)), null, $deadline, 15);
            $result = $this->outbound->execute($plan, $context, new CallerGate($routes), new UrlPolicy([$url->origin]),
                new TransferBudget($profile->maxEntityBytes, $profile->maxEntityBytes), $this->payload($connection));
        } finally {
            try {
                $this->transactions->run(fn () => $this->operations->close($handle));
            } catch (\Throwable $failure) {
                report($failure);
            }
        }

        return $this->response($result);
    }

    private function registeredProfile(string $policy, string $code): RequestProfile
    {
        $definition = json_decode($policy, true, flags: JSON_THROW_ON_ERROR);
        $profiles = is_array($definition) ? ($definition['profiles'] ?? null) : null;
        if (is_array($profiles)) {
            foreach ($profiles as $encoded) {
                if (is_array($encoded) && ($encoded['code'] ?? null) === $code) {
                    return RequestProfile::fromArray($encoded);
                }
            }
        }

        throw new OperationDenied('provider_configuration_hold');
    }

    public static function profile(AgentHubConnection $connection): RequestProfile
    {
        return self::makeProfile('agenthub.job', $connection->timeout, 8_388_608);
    }

    public static function catalogProfile(AgentHubConnection $connection): RequestProfile
    {
        return self::makeProfile('agenthub.catalog', min($connection->timeout, 20), 1_048_576);
    }

    private static function makeProfile(string $code, int $timeout, int $maxBytes): RequestProfile
    {
        return new RequestProfile($code, min(10, $timeout), min(20, $timeout), $timeout, $maxBytes, $maxBytes,
            0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
    }

    /** @return \Closure(string, string, ?string=, ?string=): Response */
    public function forExecution(AgentHubConnection $connection, ExecutionContext $execution, AnalysisRunSnapshot $run): \Closure
    {
        $gate = $this->gate($connection, $execution, $run);

        return fn (string $method, string $path, ?string $body = null, ?string $type = null): Response => $this->request($connection, $gate, $method, $path, $body, $type);
    }

    public function gate(AgentHubConnection $connection, ExecutionContext $execution, AnalysisRunSnapshot $run): AnalysisProviderSendGate
    {
        $target = $this->targets->targetForCall(null, 'agenthub', 'provider', $connection->origin)
            ?? throw new OperationDenied('provider_target_missing');

        return app()->make(AnalysisProviderSendGate::class, [
            'context' => $execution, 'runId' => $run->id, 'target' => new ProcessUuid($target->string('id')),
            'profile' => self::profile($connection), 'urlPolicy' => new UrlPolicy([(new SafeUrl($connection->origin))->origin]),
            'apiKey' => $connection->credential(),
        ]);
    }

    private function request(AgentHubConnection $connection, AnalysisProviderSendGate $gate, string $method, string $path,
        ?string $body = null, ?string $contentType = null): Response
    {
        TransactionGuard::forbidActive('AgentHub HTTP');
        $url = new SafeUrl($connection->origin.$path);
        $profile = self::profile($connection);
        $plan = new OutboundRequestPlan(ProcessUuid::random(), $gate->target(), $method, $url, $profile,
            TrafficClass::Provider, $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            $body === null ? null : new ContentHash(hash('sha256', $body)), 1);
        $result = $gate->exchangeAgentHubService($plan, $this->profiles->profile(provider: true), $this->payload($connection, $body, $contentType));

        return $this->response($result);
    }

    private function response(TransportOutcome $result): Response
    {
        if ($result instanceof TransportSucceeded && $result->response->body instanceof DecodedTextBody) {
            return new Response(new PsrResponse($result->response->status, $result->response->headers, $result->response->body->utf8));
        }

        if ($result instanceof TransportDeferred || $result instanceof TransportBlocked) {
            return $this->httpEvidence(new OutboundUnavailable($result));
        }

        throw new OperationDenied('provider_unavailable');
    }

    private function payload(AgentHubConnection $connection, ?string $body = null, ?string $type = null): HttpRequestPayload
    {
        return new HttpRequestPayload(['Authorization' => 'Bearer '.$connection->credential(), 'Accept' => 'application/json',
            ...($type === null ? [] : ['Content-Type' => $type])], $body);
    }

    private function httpEvidence(OutboundUnavailable $failure): Response
    {
        $evidence = $failure->outcome instanceof TransportDeferred ? $failure->outcome->finalResponse : null;
        if ($evidence === null) {
            throw $failure;
        }

        return new Response(new PsrResponse($evidence->status, [], $evidence->body->utf8));
    }
}
