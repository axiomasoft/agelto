<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

beforeEach(function (): void {
    ProxymaFixtures::clean();
});

afterEach(function (): void {
    ProxymaFixtures::clean();
});

function batchTransportPricing(OperationPurpose $purpose = OperationPurpose::Generate): PricingSnapshot
{
    return new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: $purpose,
        inputMaxTokens: 128_000,
        outputMaxTokens: 4096,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 2_000_000,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:test',
        validUntil: '2099-01-01T00:00:00Z',
        schemaVersion: 2,
        tierMultiplier: '1.0',
    );
}

function makeDirectBatchProtocol(string $provider, string $origin): DirectBatch
{
    $model = $provider === 'openai' ? 'gpt-4o-mini' : 'gemini-2.5-flash';
    $context = new PinnedLlmContext(
        provider: $provider,
        account: 'acc-batch-wire',
        apiVersion: 'v1',
        model: $model,
        routePolicyVersion: 'v1',
        options: ['max_output_tokens' => 1024],
        thinking: [],
    );
    $system = new PromptSnapshot('You are an extractor.', 1);
    $schema = new ProviderSchema(['type' => 'object'], [], hash('sha256', 'schema'));
    $generation = new ProviderGenerationInput($system, 'Extract', $schema, purpose: TaskPurpose::Rows);
    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(hash('sha256', 'recipe'), hash('sha256', 'input'), OperationPurpose::Generate, 0, (string) Str::uuid(), 'rows'),
        context: $context,
        pricing: batchTransportPricing(),
        consumerCorrelationId: (string) Str::uuid(),
        maxPhysicalAttempts: 1,
        generation: $generation,
    );

    if ($provider === 'openai') {
        $wire = new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $origin.'/v1/responses',
            allowedOrigin: $origin,
            body: CanonicalJson::encode(['model' => $model, 'input' => 'Extract']),
            contentType: 'application/json',
            headers: ['OpenAI-Organization' => 'org_fixture'],
            authScheme: AuthHeaderScheme::Bearer,
        );
    } else {
        $wire = new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $origin.'/v1/models/'.$model.':generateContent',
            allowedOrigin: $origin,
            body: CanonicalJson::encode(['contents' => [['role' => 'user', 'parts' => [['text' => 'Extract']]]]]),
            contentType: 'application/json',
            headers: [],
            authScheme: AuthHeaderScheme::XGoogApiKey,
        );
    }

    return new DirectBatch([$wire]);
}

function makeBatchAuxPlan(DirectBatch $batch, string $provider, OperationPurpose $purpose, ?string $remoteId): ProviderOperationPlan
{
    $model = $provider === 'openai' ? 'gpt-4o-mini' : 'gemini-2.5-flash';
    $context = new PinnedLlmContext(
        provider: $provider,
        account: 'acc-batch-wire',
        apiVersion: 'v1',
        model: $model,
        routePolicyVersion: 'v1',
        options: ['max_output_tokens' => 1024],
        thinking: [],
    );

    return new ProviderOperationPlan(
        identity: new RequestIdentity(
            recipeHash: hash('sha256', 'batch-aux'),
            inputHash: $batch->inputHash($purpose, $remoteId),
            purpose: $purpose,
            semanticReaskOrdinal: 0,
            replayIntentId: (string) Str::uuid(),
            taskPurpose: 'rows',
        ),
        context: $context,
        pricing: batchTransportPricing($purpose),
        consumerCorrelationId: (string) Str::uuid(),
        maxPhysicalAttempts: 1,
    );
}

function setupProviderCatalogAndProxyma(WireFixture $wire): void
{
    $origin = rtrim($wire->url('/')->reveal(), '/');
    foreach (['openai', 'gemini'] as $code) {
        Provider::query()->updateOrCreate(
            ['code' => $code],
            ['driver' => $code, 'transport_kind' => 'http', 'base_url' => $origin, 'is_active' => true],
        );
    }
    app(SourceCatalogSync::class)->syncProviders(['openai', 'gemini']);
    ProxymaCallerFixtures::install($wire);
}

test('DirectBatchTransport отправляет upload/poll/download/reconcile через CallerOutbound и Proxyma', function (): void {
    $wire = new WireFixture;
    try {
        setupProviderCatalogAndProxyma($wire);
        $origin = rtrim($wire->url('/')->reveal(), '/');
        $transport = app()->makeWith(DirectBatchTransport::class, ['urls' => $wire->policy()]);

        $openAiBatch = makeDirectBatchProtocol('openai', $origin);
        $uploadWire = $openAiBatch->upload(makeBatchAuxPlan($openAiBatch, 'openai', OperationPurpose::FileUpload, null));
        $pollWire = $openAiBatch->poll(makeBatchAuxPlan($openAiBatch, 'openai', OperationPurpose::Lookup, 'batch_123'), 'batch_123');
        $downloadWire = $openAiBatch->download(makeBatchAuxPlan($openAiBatch, 'openai', OperationPurpose::Lookup, 'file_out_1'), 'file_out_1');

        $wire->respond('/v1/files', '{"id":"file_in_1"}', status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);
        $wire->respond('/v1/batches/batch_123', '{"id":"batch_123","status":"completed"}', status: 200, headers: ['Content-Type' => 'application/json']);
        $wire->respond('/v1/files/file_out_1/content', '{"custom_id":"k1"}'."\n", status: 200, headers: ['Content-Type' => 'application/jsonl']);
        $wire->respond('/v1/batches', '{"object":"list","data":[{"id":"batch_123"}]}', status: 200, headers: ['Content-Type' => 'application/json']);

        $uploadResp = $transport->sendWire($uploadWire, 'sk-openai-test', 'llm.direct_batch.upload');
        $pollResp = $transport->sendWire($pollWire, 'sk-openai-test', 'llm.direct_batch.poll');
        $downloadResp = $transport->sendWire($downloadWire, 'sk-openai-test', 'llm.direct_batch.download');
        $listOpenAiResp = $transport->listOpenAiBatches($origin, 'sk-openai-test', 50, 'batch_prev');

        expect($uploadResp->status())->toBe(200)
            ->and($uploadResp->json('id'))->toBe('file_in_1')
            ->and($pollResp->status())->toBe(200)
            ->and($pollResp->json('status'))->toBe('completed')
            ->and($downloadResp->status())->toBe(200)
            ->and($downloadResp->body())->toContain('k1')
            ->and($listOpenAiResp->status())->toBe(200)
            ->and($listOpenAiResp->json('data.0.id'))->toBe('batch_123');

        // Gemini poll and reconcile.
        $geminiBatch = makeDirectBatchProtocol('gemini', $origin);
        $geminiPollWire = $geminiBatch->poll(makeBatchAuxPlan($geminiBatch, 'gemini', OperationPurpose::Lookup, 'batches/gem_1'), 'batches/gem_1');
        $wire->respond('/v1/batches/gem_1', '{"name":"batches/gem_1","done":false}', status: 200, headers: ['Content-Type' => 'application/json']);
        $wire->respond('/v1beta/batches', '{"operations":[]}', status: 200, headers: ['Content-Type' => 'application/json']);

        $geminiPollResp = $transport->sendWire($geminiPollWire, 'AIza-gemini-test', 'llm.direct_batch.poll');
        $listGeminiResp = $transport->listGeminiBatches($origin, 'v1beta', 'AIza-gemini-test', 25, 'tok+abc/1==');

        expect($geminiPollResp->status())->toBe(200)
            ->and($geminiPollResp->json('name'))->toBe('batches/gem_1')
            ->and($listGeminiResp->status())->toBe(200)
            ->and($listGeminiResp->json('operations'))->toBe([]);

        $receipts = $wire->receipts();
        expect($receipts)->toHaveCount(6)
            ->and($receipts[0]['headers']['authorization'] ?? null)->toBe('Bearer sk-openai-test')
            ->and($receipts[0]['headers']['openai-organization'] ?? null)->toBe('org_fixture')
            ->and($receipts[3]['path'])->toBe('/v1/batches?limit=50&after=batch_prev')
            ->and($receipts[4]['headers']['x-goog-api-key'] ?? null)->toBe('AIza-gemini-test')
            ->and($receipts[5]['path'])->toBe('/v1beta/batches?pageSize=25&pageToken=tok%2Babc%2F1%3D%3D');

        expect(DB::table('prc_outbound_operations')->where('caller_code', 'like', 'llm.direct_batch.%')->where('state', 'closed')->count())
            ->toBe(6);
    } finally {
        $wire->stop();
    }
});

test('DirectBatchTransport различает полученный HTTP-статус ошибки и сбой транспорта без HTTP-ответа', function (): void {
    $wire = new WireFixture;
    try {
        setupProviderCatalogAndProxyma($wire);
        $origin = rtrim($wire->url('/')->reveal(), '/');
        $transport = app()->makeWith(DirectBatchTransport::class, ['urls' => $wire->policy()]);

        $openAiBatch = makeDirectBatchProtocol('openai', $origin);
        $pollWire = $openAiBatch->poll(makeBatchAuxPlan($openAiBatch, 'openai', OperationPurpose::Lookup, 'batch_429'), 'batch_429');

        // 1. Received HTTP 429 is returned as Illuminate Response (not thrown as OutboundUnavailable).
        $wire->respond('/v1/batches/batch_429', '{"error":{"message":"rate limited"}}', status: 429, headers: ['Content-Type' => 'application/json']);
        $httpErrorResponse = $transport->sendWire($pollWire, 'sk-openai-test', 'llm.direct_batch.poll');
        expect($httpErrorResponse->status())->toBe(429)
            ->and($httpErrorResponse->json('error.message'))->toBe('rate limited');

        // 2. Dropped connection without HTTP response throws OutboundUnavailable.
        $wire->respond('/v1/batches/batch_429', '', drop: true, replace: true);
        expect(fn () => $transport->sendWire($pollWire, 'sk-openai-test', 'llm.direct_batch.poll'))
            ->toThrow(OutboundUnavailable::class);
    } finally {
        $wire->stop();
    }
});

test('DirectBatchTransport валидирует аргументы list и sendWire до выхода в сеть', function (): void {
    $wire = new WireFixture;
    try {
        $origin = rtrim($wire->url('/')->reveal(), '/');
        $transport = app()->makeWith(DirectBatchTransport::class, ['urls' => $wire->policy()]);
        $geminiBatch = makeDirectBatchProtocol('gemini', $origin);
        $geminiPoll = $geminiBatch->poll(makeBatchAuxPlan($geminiBatch, 'gemini', OperationPurpose::Lookup, 'batches/g1'), 'batches/g1');

        expect(fn () => $transport->listOpenAiBatches($origin, 'sk-test', 0))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->listOpenAiBatches($origin, 'sk-test', 101))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->listOpenAiBatches($origin, 'sk-test', 10, 'bad cursor'))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->listGeminiBatches($origin, 'v2', 'AIza-test', 10))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->listGeminiBatches($origin, 'v1', 'AIza-test', 101))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->sendWire($geminiPoll, 'AIza-test', 'llm.direct_batch.upload'))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->sendWire($geminiPoll, 'AIza-test', 'llm.direct_batch.download'))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $transport->sendWire($geminiPoll, 'AIza-test', 'llm.direct_batch.reconcile'))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        $wire->stop();
    }
});

test('CallerExecutionPort блокирует неразрешённые path, query, method и kind для direct_batch callers', function (): void {
    $wire = new WireFixture;
    try {
        setupProviderCatalogAndProxyma($wire);
        $origin = rtrim($wire->url('/')->reveal(), '/');
        $canonicalOrigin = CanonicalOrigin::fromUrl($origin);

        $outbound = app(CallerOutbound::class);
        $operations = app(OutboundOperationRepository::class);
        $tx = app(ProcessTransaction::class);
        $profiles = app(ProfileResolver::class);
        $targets = app(SourceCatalogRepository::class);

        $routes = $profiles->profile(provider: true);

        $cases = [
            // Invalid path for upload
            ['openai', 'llm.direct_batch.upload', OutboundOperationKind::Diagnostic, 'POST', '/v1/batches', '{"ok":true}'],
            // Gemini cannot upload
            ['gemini', 'llm.direct_batch.upload', OutboundOperationKind::Diagnostic, 'POST', '/v1/files', '{"ok":true}'],
            // Poll with query string or trailing ?
            ['openai', 'llm.direct_batch.poll', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches/batch_1?extra=1', null],
            ['openai', 'llm.direct_batch.poll', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches/batch_1?', null],
            // Poll with POST
            ['openai', 'llm.direct_batch.poll', OutboundOperationKind::Diagnostic, 'POST', '/v1/batches/batch_1', '{"x":1}'],
            // Download on gemini or wrong path
            ['gemini', 'llm.direct_batch.download', OutboundOperationKind::Diagnostic, 'GET', '/v1/files/file_1/content', null],
            ['openai', 'llm.direct_batch.download', OutboundOperationKind::Diagnostic, 'GET', '/v1/files/file_1', null],
            // Reconcile invalid query parameters
            ['openai', 'llm.direct_batch.reconcile', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches', null],
            ['openai', 'llm.direct_batch.reconcile', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches?limit=101', null],
            ['openai', 'llm.direct_batch.reconcile', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches?limit=10&extra=foo', null],
            ['gemini', 'llm.direct_batch.reconcile', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches?limit=10', null],
            ['gemini', 'llm.direct_batch.reconcile', OutboundOperationKind::Diagnostic, 'GET', '/v1/batches?pageSize=0', null],
            // Standalone kind is rejected for direct_batch callers
            ['openai', 'llm.direct_batch.poll', OutboundOperationKind::Standalone, 'GET', '/v1/batches/batch_1', null],
        ];

        foreach ($cases as [$provider, $callerCode, $kind, $method, $pathAndQuery, $body]) {
            $target = $targets->targetForCall(null, $provider, 'provider', $canonicalOrigin->value());
            expect($target)->not->toBeNull();
            $definition = json_decode($target->string('endpoint_policy'), true, flags: JSON_THROW_ON_ERROR);
            $batchProfile = null;
            foreach ($definition['profiles'] as $encoded) {
                if (($encoded['code'] ?? null) === 'provider.batch') {
                    $batchProfile = RequestProfile::fromArray($encoded);
                }
            }
            expect($batchProfile)->not->toBeNull();

            $token = ProcessUuid::random();
            $handle = $tx->run(fn () => $operations->open(
                id: ProcessUuid::random(),
                ownerToken: $token,
                kind: $kind,
                platformId: null,
                callerCode: $callerCode,
                policyHash: ContentHash::of(json_encode($batchProfile->toArray(), JSON_THROW_ON_ERROR)),
                controlScopeKeys: ['system', 'provider:'.$provider],
                leaseSeconds: 220,
                deadlineSeconds: 220,
                providerKey: new ProviderKey($provider),
            ));

            try {
                $plan = new OutboundRequestPlan(
                    physicalRequestId: ProcessUuid::random(),
                    targetId: new ProcessUuid($target->string('id')),
                    method: $method,
                    url: new SafeUrl($origin.$pathAndQuery),
                    profile: $batchProfile,
                    trafficClass: TrafficClass::Diagnostic,
                    idempotency: $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
                    bodyHash: $body === null ? null : new ContentHash(hash('sha256', $body)),
                    sendLimit: 1,
                );
                $context = new OutboundExecutionContext(
                    handle: $handle,
                    renew: fn ($lease) => $tx->run(fn () => $operations->renew($lease, 220)),
                    checkpoint: null,
                    deadlineSeconds: 220,
                    renewIntervalSeconds: 15,
                );
                $result = $outbound->execute(
                    plan: $plan,
                    context: $context,
                    gate: new CallerGate($routes),
                    policy: $wire->policy(),
                    budget: new TransferBudget($batchProfile->maxEntityBytes, $batchProfile->maxEntityBytes),
                    payload: new HttpRequestPayload(['Authorization' => 'Bearer sk-test'], $body),
                );
                expect($result)->toBeInstanceOf(TransportBlocked::class, "Expected blocked for {$provider} {$callerCode} {$method} {$pathAndQuery}")
                    ->and($result->reason)->toBe(NetworkBlockedReason::OwnerLost);
            } finally {
                $tx->run(fn () => $operations->close($handle));
            }
        }

        expect($wire->receipts())->toBeEmpty();
    } finally {
        $wire->stop();
    }
});
