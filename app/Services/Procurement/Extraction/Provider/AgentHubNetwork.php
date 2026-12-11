<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\TrafficClass;
use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Application\Providers\LlmProviderFactory;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Contracts\AgentHub\AgentHubCatalogTransport;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\CallerSendFacts;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Support\Database\TransactionGuard;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

final readonly class AgentHubNetwork implements AgentHubCatalogTransport, AgentHubWebhookTransport
{
    public const int JOB_MAX_BYTES = 37_748_736; // 36 MiB HTTP envelope for up-to-16 MiB decoded result + raw_output wrapper

    public function __construct(
        private CallerOutbound $outbound,
        private OutboundOperationRepository $operations,
        private ProcessTransaction $transactions,
        private ProfileResolver $profiles,
        private SourceCatalogRepository $targets,
    ) {}

    public function fetchCatalog(string $connectionId): array
    {
        $connection = $this->resolveConnection($connectionId);
        $response = $this->readOutsideWork($connection, '/v1/catalog', 'agenthub.catalog');
        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    public function catalog(AgentHubConnection $connection): Response
    {
        return $this->readOutsideWork($connection, '/v1/catalog', 'agenthub.catalog');
    }

    public function listWebhooks(AgentHubConnection $connection): Response
    {
        return $this->serviceOutsideWork($connection, 'GET', '/v1/webhooks', 'agenthub.catalog', 'llm.agenthub.webhooks');
    }

    /** @return array{status: int, body: string} */
    public function registerWebhook(string $connectionId, string $webhookUrl, string $secret): array
    {
        $connection = $this->resolveConnection($connectionId);
        $body = json_encode(['url' => $webhookUrl, 'secret' => $secret], JSON_THROW_ON_ERROR);
        $response = $this->serviceOutsideWork($connection, 'POST', '/v1/webhooks', 'agenthub.catalog', 'llm.agenthub.webhooks', $body, 'application/json');

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }

    private function resolveConnection(string $connectionId): AgentHubConnection
    {
        return AgentHubConnection::fromOptions(
            options: app(AgentHubOptions::class),
            routingSettings: app(RoutingSettingsProvider::class),
            endpointPolicy: app()->bound(ProviderEndpointPolicy::class) ? app(ProviderEndpointPolicy::class) : null,
            redactor: app()->bound(SecretRedactor::class) ? app(SecretRedactor::class) : null,
            connectionId: $connectionId,
        );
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
        return $this->serviceOutsideWork($connection, 'GET', $path, $profileCode, 'llm.'.$profileCode);
    }

    private function serviceOutsideWork(
        AgentHubConnection $connection,
        string $method,
        string $path,
        string $profileCode,
        string $callerCode,
        ?string $body = null,
        ?string $contentType = null,
    ): Response {
        TransactionGuard::forbidActive('AgentHub service read');
        $target = $this->targets->targetForCall(null, 'agenthub', 'provider', CanonicalOrigin::fromUrl($connection->origin)->value())
            ?? throw new OperationDenied('provider_target_missing');
        $profile = $this->registeredProfile($target->string('endpoint_policy'), self::profileCodeFor($connection, $profileCode));
        $url = new SafeUrl($connection->origin.$path);
        $bodyHash = $body === null ? null : new ContentHash(hash('sha256', $body));
        $plan = new OutboundRequestPlan(
            ProcessUuid::random(),
            new ProcessUuid($target->string('id')),
            $method,
            $url,
            $profile,
            TrafficClass::Diagnostic,
            $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            $bodyHash,
            sendLimit: 1,
        );
        $routes = $this->profiles->profile(provider: true);
        $probe = CallerSendFacts::needsProbe($routes, $plan->targetId->value);
        $token = ProcessUuid::random();
        $deadline = $profile->totalSeconds + 35;
        $handle = $this->transactions->run(fn () => $this->operations->open(
            ProcessUuid::random(), $token, $probe ? OutboundOperationKind::Probe : OutboundOperationKind::Diagnostic,
            null, $callerCode, ContentHash::of(json_encode($profile->toArray(), JSON_THROW_ON_ERROR)),
            ['system', 'provider:agenthub'], $deadline, $deadline, probeToken: $probe ? $token : null,
            providerKey: new ProviderKey('agenthub'),
        ));
        try {
            $context = new OutboundExecutionContext($handle,
                fn ($lease) => $this->transactions->run(fn () => $this->operations->renew($lease, $deadline)), null, $deadline, 15);
            $result = $this->outbound->execute($plan, $context, new CallerGate($routes), new UrlPolicy([$url->origin]),
                new TransferBudget($profile->maxEntityBytes, $profile->maxEntityBytes), $this->payload($connection, $body, $contentType));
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
        return self::makeProfile(self::profileCodeFor($connection, 'agenthub.job'), $connection->timeout, self::JOB_MAX_BYTES);
    }

    public static function catalogProfile(AgentHubConnection $connection): RequestProfile
    {
        return self::makeProfile(self::profileCodeFor($connection, 'agenthub.catalog'), min($connection->timeout, 20), 1_048_576);
    }

    /**
     * Canonical per-connection AgentHub source target definitions shared by both
     * `platform:sync-catalog` and `process:sync-analysis`.
     *
     * @param  list<string>  $extraOrigins
     */
    public static function targetDefinitions(
        LlmProviderFactory $factory,
        string $providerKey = 'agenthub',
        array $extraOrigins = [],
    ): ProviderTargetDefinitions {
        /** @var array<string, array{origin: string, job: RequestProfile, catalog: RequestProfile, extra: array<string, RequestProfile>}> $grouped */
        $grouped = [];

        foreach ($factory->agentHubConnections() as $connection) {
            $origin = CanonicalOrigin::fromUrl($connection->origin)->value();
            if (! isset($grouped[$origin])) {
                $grouped[$origin] = [
                    'origin' => $connection->origin,
                    'job' => self::makeProfile('agenthub.job', $connection->timeout, self::JOB_MAX_BYTES),
                    'catalog' => self::makeProfile('agenthub.catalog', min($connection->timeout, 20), 1_048_576),
                    'extra' => [],
                ];

                continue;
            }

            $job = self::profile($connection);
            if ($job->code !== 'agenthub.job' && $job != $grouped[$origin]['job']) {
                $grouped[$origin]['extra'][$job->code] = $job;
            }
            $catalog = self::catalogProfile($connection);
            if ($catalog->code !== 'agenthub.catalog' && $catalog != $grouped[$origin]['catalog']) {
                $grouped[$origin]['extra'][$catalog->code] = $catalog;
            }
        }

        /** @var array<string, SourceTargetDefinition> $targets */
        $targets = [];
        foreach ($grouped as $origin => $entry) {
            $targets[$origin] = self::targetDefinition(
                $providerKey,
                $entry['origin'],
                $entry['job'],
                $entry['catalog'],
                array_values($entry['extra']),
            );
        }

        foreach ($extraOrigins as $url) {
            $origin = CanonicalOrigin::fromUrl($url);
            if (! isset($targets[$origin->value()])) {
                $targets[$origin->value()] = self::targetDefinition(
                    $providerKey,
                    $url,
                    self::makeProfile('agenthub.job', 60, self::JOB_MAX_BYTES),
                    self::makeProfile('agenthub.catalog', 20, 1_048_576),
                );
            }
        }

        return new ProviderTargetDefinitions(new ProviderKey($providerKey), array_values($targets));
    }

    /**
     * @param  list<RequestProfile>  $extraProfiles
     */
    public static function targetDefinition(
        string $providerKey,
        string $baseUrl,
        RequestProfile $jobProfile,
        RequestProfile $catalogProfile,
        array $extraProfiles = [],
    ): SourceTargetDefinition {
        $origin = CanonicalOrigin::fromUrl($baseUrl);

        return new SourceTargetDefinition(
            'provider:'.$providerKey.':'.substr($origin->hash()->hex, 0, 16),
            'provider',
            $origin,
            [
                $jobProfile,
                $catalogProfile,
                ...$extraProfiles,
                new RequestProfile('network.probe', 5, 10, 20, 2_097_152, 6_291_456, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1),
            ],
            originBudget: new OriginBudgetPolicy(120, 12, 8),
            probeUrl: $origin->value().'/v1/catalog',
        );
    }

    private static function profileCodeFor(AgentHubConnection $connection, string $baseCode): string
    {
        if (! function_exists('config')) {
            return $baseCode;
        }
        $configured = config('llm.agenthub.connections', []);
        if (! is_array($configured)) {
            return $baseCode;
        }

        $first = null;
        foreach (array_keys($configured) as $id) {
            try {
                $candidate = AgentHubConnection::configured((string) $id);
            } catch (OperationDenied) {
                continue;
            }
            if ($candidate->origin === $connection->origin) {
                $first = $candidate;

                break;
            }
        }

        if ($first === null || $first->id === $connection->id) {
            return $baseCode;
        }

        $sameTimeout = $baseCode === 'agenthub.catalog'
            ? min($first->timeout, 20) === min($connection->timeout, 20)
            : $first->timeout === $connection->timeout;

        return $sameTimeout
            ? $baseCode
            : $baseCode.'.c_'.substr(hash('sha256', $connection->id), 0, 12);
    }

    private static function makeProfile(string $code, int $timeout, int $maxBytes): RequestProfile
    {
        return new RequestProfile($code, min(10, $timeout), min(20, $timeout), $timeout, $maxBytes, $maxBytes,
            0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
    }

    /** @return \Closure(string, string, mixed=, ?string=, ?string=, ?int=): Response */
    public function forExecution(AgentHubConnection $connection, ExecutionContext $execution, AnalysisRunSnapshot $run): \Closure
    {
        $gate = $this->gate($connection, $execution, $run);

        return fn (string $method, string $path, mixed $body = null, ?string $type = null, ?string $bodySha256 = null, ?int $bodyLength = null): Response => $this->request($connection, $gate, $method, $path, $body, $type, $bodySha256, $bodyLength);
    }

    public function gate(AgentHubConnection $connection, ExecutionContext $execution, AnalysisRunSnapshot $run): AnalysisProviderSendGate
    {
        $target = $this->targets->targetForCall(null, 'agenthub', 'provider', CanonicalOrigin::fromUrl($connection->origin)->value())
            ?? throw new OperationDenied('provider_target_missing');

        return app()->make(AnalysisProviderSendGate::class, [
            'context' => $execution, 'runId' => $run->id, 'target' => new ProcessUuid($target->string('id')),
            'profile' => self::profile($connection), 'urlPolicy' => new UrlPolicy([(new SafeUrl($connection->origin))->origin]),
            'apiKey' => $connection->credential(),
        ]);
    }

    private function request(AgentHubConnection $connection, AnalysisProviderSendGate $gate, string $method, string $path,
        mixed $body = null, ?string $contentType = null, ?string $bodySha256 = null, ?int $bodyLength = null): Response
    {
        TransactionGuard::forbidActive('AgentHub HTTP');
        $url = new SafeUrl($connection->origin.$path);
        $profile = self::profile($connection);
        $bodyHash = null;
        if (is_resource($body)) {
            $hashHex = $bodySha256 ?? self::hashStream($body);
            $bodyHash = new ContentHash($hashHex);
        } elseif (is_string($body)) {
            $bodyHash = new ContentHash($bodySha256 ?? hash('sha256', $body));
        } elseif ($body !== null) {
            throw new \InvalidArgumentException('AgentHub request body must be a string, stream resource, or null.');
        }
        $plan = new OutboundRequestPlan(ProcessUuid::random(), $gate->target(), $method, $url, $profile,
            TrafficClass::Provider, $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            $bodyHash, 1);
        $result = $gate->exchangeAgentHubService(
            $plan,
            $this->profiles->profile(provider: true),
            $this->payload($connection, $body, $contentType, $bodyHash?->hex, $bodyLength),
        );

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

    private function payload(AgentHubConnection $connection, mixed $body = null, ?string $type = null, ?string $bodySha256 = null, ?int $bodyLength = null): HttpRequestPayload
    {
        $headers = ['Authorization' => 'Bearer '.$connection->credential(), 'Accept' => 'application/json',
            ...($type === null ? [] : ['Content-Type' => $type])];

        if (is_resource($body)) {
            return new HttpRequestPayload($headers, bodyStream: $body, bodySha256: $bodySha256, bodyLength: $bodyLength);
        }

        return new HttpRequestPayload($headers, is_string($body) ? $body : null);
    }

    private function httpEvidence(OutboundUnavailable $failure): Response
    {
        $evidence = $failure->outcome->finalResponse;
        if ($evidence === null) {
            throw $failure;
        }

        return new Response(new PsrResponse($evidence->status, [], $evidence->body->utf8));
    }

    /** @param resource $stream */
    private static function hashStream(mixed $stream): string
    {
        if (! rewind($stream)) {
            throw new \InvalidArgumentException('AgentHub request stream must be rewindable.');
        }
        $ctx = hash_init('sha256');
        $bytes = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 65_536);
            if ($chunk === false) {
                throw new \InvalidArgumentException('Unable to read AgentHub request stream.');
            }
            if ($chunk === '') {
                continue;
            }
            $bytes += strlen($chunk);
            if ($bytes > HttpRequestPayload::MAX_STREAM_WIRE_BYTES) {
                throw new \InvalidArgumentException('AgentHub request stream exceeds 51 MiB wire limit.');
            }
            hash_update($ctx, $chunk);
        }
        rewind($stream);

        return hash_final($ctx);
    }
}
