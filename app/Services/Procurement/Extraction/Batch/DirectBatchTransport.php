<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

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
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\RequestProfileCode;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Governance\ScopeKind;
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
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Errors\OperationDenied;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Штатный Proxyma-транспорт для служебных операций DirectBatch (upload/poll/download/reconcile).
 */
final readonly class DirectBatchTransport
{
    private const string PROFILE_CODE = RequestProfileCode::ProviderBatch->value;

    public function __construct(
        private CallerOutbound $outbound,
        private OutboundOperationRepository $operations,
        private ProcessTransaction $transactions,
        private ProfileResolver $profiles,
        private SourceCatalogRepository $targets,
        private ?UrlPolicy $urls = null,
    ) {}

    public function sendWire(
        ProviderWireRequest $wire,
        #[SensitiveParameter] string $apiKey,
        string $callerCode,
    ): Response {
        TransactionGuard::forbidActive('DirectBatch HTTP');

        $provider = $wire->operation->context->provider;
        if (! in_array($provider, [DirectBatchProvider::OpenAi->value, DirectBatchProvider::Gemini->value], true)) {
            throw new InvalidArgumentException("DirectBatchTransport does not support provider: {$provider}.");
        }

        match ($callerCode) {
            OutboundCallerCode::LlmDirectBatchUpload->value => self::assertUploadWire($provider, $wire),
            OutboundCallerCode::LlmDirectBatchPoll->value => self::assertGetWire($wire),
            OutboundCallerCode::LlmDirectBatchDownload->value => self::assertDownloadWire($provider, $wire),
            default => throw new InvalidArgumentException("Unsupported DirectBatch wire caller code: {$callerCode}."),
        };

        $canonicalOrigin = CanonicalOrigin::fromUrl($wire->allowedOrigin);
        $url = new SafeUrl($wire->endpoint);
        if (! $url->origin->equals($canonicalOrigin)) {
            throw new InvalidArgumentException('DirectBatch wire endpoint origin does not match allowedOrigin.');
        }

        $body = $wire->method === 'GET' ? null : $wire->body;

        return $this->executeRequest(
            provider: $provider,
            canonicalOrigin: $canonicalOrigin,
            method: $wire->method,
            url: $url,
            headers: $wire->preparedHeaders($apiKey),
            body: $body,
            callerCode: $callerCode,
        );
    }

    public function listOpenAiBatches(
        string $origin,
        #[SensitiveParameter] string $apiKey,
        int $limit = 100,
        ?string $after = null,
    ): Response {
        TransactionGuard::forbidActive('DirectBatch HTTP');
        self::assertApiKey($apiKey);

        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('OpenAI batches list limit must be between 1 and 100.');
        }
        if ($after !== null && preg_match('/^[A-Za-z0-9_-]{1,160}$/D', $after) !== 1) {
            throw new InvalidArgumentException('Invalid OpenAI batches list after cursor.');
        }

        $canonicalOrigin = CanonicalOrigin::fromUrl($origin);
        $query = ['limit' => (string) $limit];
        if ($after !== null) {
            $query['after'] = $after;
        }
        $url = new SafeUrl(rtrim($origin, '/').'/v1/batches?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        if (! $url->origin->equals($canonicalOrigin)) {
            throw new InvalidArgumentException('OpenAI batches list URL origin does not match pinned origin.');
        }

        return $this->executeRequest(
            provider: DirectBatchProvider::OpenAi->value,
            canonicalOrigin: $canonicalOrigin,
            method: 'GET',
            url: $url,
            headers: [
                'Authorization' => 'Bearer '.$apiKey,
                'Accept' => 'application/json',
            ],
            body: null,
            callerCode: OutboundCallerCode::LlmDirectBatchReconcile->value,
        );
    }

    public function listGeminiBatches(
        string $origin,
        string $apiVersion,
        #[SensitiveParameter] string $apiKey,
        int $pageSize = 100,
        ?string $pageToken = null,
    ): Response {
        TransactionGuard::forbidActive('DirectBatch HTTP');
        self::assertApiKey($apiKey);

        if (! in_array($apiVersion, ['v1', 'v1beta'], true)) {
            throw new InvalidArgumentException("Unsupported Gemini API version for batch list: {$apiVersion}.");
        }
        if ($pageSize < 1 || $pageSize > 100) {
            throw new InvalidArgumentException('Gemini batches list pageSize must be between 1 and 100.');
        }
        if ($pageToken !== null && preg_match('/^[A-Za-z0-9_.~+\/=-]{1,512}$/D', $pageToken) !== 1) {
            throw new InvalidArgumentException('Invalid Gemini batches list pageToken.');
        }

        $canonicalOrigin = CanonicalOrigin::fromUrl($origin);
        $query = ['pageSize' => (string) $pageSize];
        if ($pageToken !== null) {
            $query['pageToken'] = $pageToken;
        }
        $url = new SafeUrl(rtrim($origin, '/').'/'.$apiVersion.'/batches?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        if (! $url->origin->equals($canonicalOrigin)) {
            throw new InvalidArgumentException('Gemini batches list URL origin does not match pinned origin.');
        }

        return $this->executeRequest(
            provider: DirectBatchProvider::Gemini->value,
            canonicalOrigin: $canonicalOrigin,
            method: 'GET',
            url: $url,
            headers: [
                'x-goog-api-key' => $apiKey,
                'Accept' => 'application/json',
            ],
            body: null,
            callerCode: OutboundCallerCode::LlmDirectBatchReconcile->value,
        );
    }

    /** @param array<string, string> $headers */
    private function executeRequest(
        string $provider,
        CanonicalOrigin $canonicalOrigin,
        string $method,
        SafeUrl $url,
        array $headers,
        ?string $body,
        string $callerCode,
    ): Response {
        $target = $this->targets->targetForCall(null, $provider, SourceCapability::Provider->value, $canonicalOrigin->value())
            ?? throw new OperationDenied(OperationDenialCode::ProviderTargetMissing->value);

        $profile = $this->batchProfile($target->string('endpoint_policy'));
        $bodyHash = $body === null ? null : new ContentHash(hash('sha256', $body));
        $plan = new OutboundRequestPlan(
            physicalRequestId: ProcessUuid::random(),
            targetId: new ProcessUuid($target->string('id')),
            method: $method,
            url: $url,
            profile: $profile,
            trafficClass: TrafficClass::Diagnostic,
            idempotency: $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
            bodyHash: $bodyHash,
            sendLimit: 1,
        );

        $routes = $this->profiles->profile(provider: true);
        $probe = CallerSendFacts::needsProbe($routes, $plan->targetId->value);
        $token = ProcessUuid::random();
        $deadline = min(420, $profile->totalSeconds + 35);

        $handle = $this->transactions->run(fn () => $this->operations->open(
            id: ProcessUuid::random(),
            ownerToken: $token,
            kind: $probe ? OutboundOperationKind::Probe : OutboundOperationKind::Diagnostic,
            platformId: null,
            callerCode: $callerCode,
            policyHash: ContentHash::of(json_encode($profile->toArray(), JSON_THROW_ON_ERROR)),
            controlScopeKeys: [ScopeKind::System->value, ControlScopeKey::provider($provider)->value],
            leaseSeconds: $deadline,
            deadlineSeconds: $deadline,
            probeToken: $probe ? $token : null,
            providerKey: new ProviderKey($provider),
        ));

        try {
            $context = new OutboundExecutionContext(
                handle: $handle,
                renew: fn ($lease) => $this->transactions->run(fn () => $this->operations->renew($lease, $deadline)),
                checkpoint: null,
                deadlineSeconds: $deadline,
                renewIntervalSeconds: 15,
            );
            $result = $this->outbound->execute(
                plan: $plan,
                context: $context,
                gate: new CallerGate($routes),
                policy: $this->urls ?? new UrlPolicy([$canonicalOrigin]),
                budget: new TransferBudget($profile->maxEntityBytes, $profile->maxEntityBytes),
                payload: new HttpRequestPayload($headers, $body),
            );
        } finally {
            try {
                $this->transactions->run(fn () => $this->operations->close($handle));
            } catch (Throwable $failure) {
                report($failure);
            }
        }

        return $this->toHttpResponse($result);
    }

    private function batchProfile(string $endpointPolicy): RequestProfile
    {
        $definition = json_decode($endpointPolicy, true, flags: JSON_THROW_ON_ERROR);
        $profiles = is_array($definition) ? ($definition['profiles'] ?? null) : null;
        if (is_array($profiles)) {
            foreach ($profiles as $encoded) {
                if (is_array($encoded) && ($encoded['code'] ?? null) === self::PROFILE_CODE) {
                    return RequestProfile::fromArray($encoded);
                }
            }
        }

        throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
    }

    private function toHttpResponse(TransportOutcome $result): Response
    {
        if ($result instanceof TransportSucceeded && $result->response->body instanceof DecodedTextBody) {
            return new Response(new PsrResponse($result->response->status, $result->response->headers, $result->response->body->utf8));
        }

        if ($result instanceof TransportDeferred || $result instanceof TransportBlocked) {
            if ($result->finalResponse !== null) {
                return new Response(new PsrResponse($result->finalResponse->status, [], $result->finalResponse->body->utf8));
            }

            throw new OutboundUnavailable($result);
        }

        throw new OperationDenied(OperationDenialCode::ProviderUnavailable->value);
    }

    private static function assertApiKey(#[SensitiveParameter] string $apiKey): void
    {
        if ($apiKey === '' || preg_match('/[\r\n\x00]/', $apiKey) === 1) {
            throw new InvalidArgumentException('Invalid provider credential.');
        }
    }

    private static function assertUploadWire(string $provider, ProviderWireRequest $wire): void
    {
        if ($provider !== DirectBatchProvider::OpenAi->value || $wire->method !== 'POST' || $wire->body === '') {
            throw new InvalidArgumentException('DirectBatch upload requires an OpenAI POST wire with non-empty body.');
        }
    }

    private static function assertDownloadWire(string $provider, ProviderWireRequest $wire): void
    {
        if ($provider !== DirectBatchProvider::OpenAi->value) {
            throw new InvalidArgumentException('DirectBatch download is only supported for OpenAI.');
        }
        self::assertGetWire($wire);
    }

    private static function assertGetWire(ProviderWireRequest $wire): void
    {
        if ($wire->method !== 'GET' || $wire->body !== '') {
            throw new InvalidArgumentException('DirectBatch GET wire must use GET method with an empty body.');
        }
    }
}
