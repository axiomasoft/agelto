<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Domain\Dto\Cache\CachePrefix;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\ReceiptUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function batchTestPricing(string $tierMultiplier = '1.0'): PricingSnapshot
{
    return new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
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
        tierMultiplier: $tierMultiplier,
    );
}

function batchTestOpenAiWire(
    string $provider = 'openai',
    string $model = 'gpt-4o-mini',
    string $apiVersion = 'v1',
    array $options = ['max_output_tokens' => 1024],
    ?string $billingMode = null,
    TaskPurpose|string $purpose = TaskPurpose::Rows,
    string $tierMultiplier = '1.0',
    bool $stream = false,
    bool $background = false,
    ?ContextCacheAsset $cache = null,
    ?CachePrefix $prefix = null,
    ?ProviderCapabilities $capabilities = null,
    ?FileAssetKey $assetKey = null,
    ?string $userText = null,
): ProviderWireRequest {
    $context = new PinnedLlmContext(
        provider: $provider,
        account: 'acc-1',
        apiVersion: $apiVersion,
        model: $model,
        routePolicyVersion: 'v1',
        options: $options,
        thinking: [],
        catalogAccountId: (string) Str::uuid(),
        billingMode: $billingMode,
    );
    $system = new PromptSnapshot('You are an extractor.', 3);
    $schema = new ProviderSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]], [], hash('sha256', 'schema'));
    $generation = new ProviderGenerationInput(
        system: $system,
        user: $userText ?? 'Extract row 1',
        schema: $schema,
        files: $prefix?->files ?? [],
        cache: $cache,
        prefix: $prefix,
        capabilities: $capabilities,
        purpose: $purpose,
    );
    $identity = new RequestIdentity(
        recipeHash: hash('sha256', 'recipe-1'),
        inputHash: hash('sha256', 'input-1'),
        purpose: OperationPurpose::Generate,
        semanticReaskOrdinal: 0,
        replayIntentId: (string) Str::uuid(),
        taskPurpose: $purpose instanceof TaskPurpose ? $purpose->value : $purpose,
    );
    $plan = new ProviderOperationPlan(
        identity: $identity,
        context: $context,
        pricing: batchTestPricing($tierMultiplier),
        consumerCorrelationId: (string) Str::uuid(),
        maxPhysicalAttempts: 3,
        generation: $generation,
        spendScopeKey: 'doc_ver:42',
    );

    if ($provider === 'gemini') {
        $origin = 'https://generativelanguage.googleapis.com';
        $endpoint = "{$origin}/{$apiVersion}/models/{$model}:generateContent";
        if (($options['api_surface'] ?? null) === 'interactions') {
            $endpoint = "{$origin}/{$apiVersion}/interactions";
        }
        $body = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $userText ?? 'Extract row 1']]]],
        ];
        $authScheme = AuthHeaderScheme::XGoogApiKey;
        $headers = [];
    } else {
        $origin = 'https://api.openai.com';
        $endpoint = "{$origin}/v1/responses";
        $body = [
            'model' => $model,
            'input' => $userText ?? 'Extract row 1',
        ];
        $authScheme = AuthHeaderScheme::Bearer;
        $headers = ['OpenAI-Organization' => 'org_test'];
    }
    if ($stream) {
        $body['stream'] = true;
    }
    if ($background) {
        $body['background'] = true;
    }

    return new ProviderWireRequest(
        operation: $plan,
        method: 'POST',
        endpoint: $endpoint,
        allowedOrigin: $origin,
        body: CanonicalJson::encode($body),
        contentType: 'application/json',
        headers: $headers,
        assetKey: $assetKey,
        capabilities: $capabilities,
        authScheme: $authScheme,
    );
}

test('DirectBatch enums содержат все состояния и корректно определяют терминальность', function (): void {
    expect(array_column(DirectBatchState::cases(), 'value'))->toBe([
        'collecting',
        'sealed',
        'uploading',
        'uploaded',
        'submitting',
        'submit_reconciling',
        'polling',
        'downloading',
        'settling',
        'completed',
        'failed',
        'expired',
        'cancelled_before_submit',
        'ambiguous_unknown',
    ]);

    foreach (DirectBatchState::cases() as $state) {
        $expectedTerminal = in_array($state, [
            DirectBatchState::Completed,
            DirectBatchState::Failed,
            DirectBatchState::Expired,
            DirectBatchState::CancelledBeforeSubmit,
            DirectBatchState::AmbiguousUnknown,
        ], true);
        expect($state->isTerminal())->toBe($expectedTerminal)
            ->and($state->isActive())->toBe(! $expectedTerminal);
    }

    expect(array_column(DirectBatchItemFinancialState::cases(), 'value'))
        ->toBe(['queued', 'claimed', 'receipt_recorded', 'not_sent', 'unknown_unresolved'])
        ->and(array_column(DirectBatchItemConsumerState::cases(), 'value'))
        ->toBe(['waiting', 'woken', 'consumed', 'superseded', 'cancelled']);
});

test('DirectBatchCompatibilityKey каноничен, исключает секреты и сохраняет max_output_tokens', function (): void {
    $withSecret = new DirectBatchCompatibilityKey(
        provider: 'openai',
        accountId: 'acc-1',
        catalogAccountId: null,
        model: 'gpt-4o-mini',
        apiVersion: 'v1',
        origin: 'https://api.openai.com/',
        contextJson: '{"options":{"max_output_tokens":2048,"api_key":"sk-secret"}}',
        promptFamily: 'rows:default:v1:0123456789abcdef',
    );
    $clean = new DirectBatchCompatibilityKey(
        provider: 'openai',
        accountId: 'acc-1',
        catalogAccountId: null,
        model: 'gpt-4o-mini',
        apiVersion: 'v1',
        origin: 'https://api.openai.com',
        contextJson: '{"options":{"max_output_tokens":2048}}',
        promptFamily: 'rows:default:v1:0123456789abcdef',
    );

    expect($withSecret->hash)->toBe($clean->hash)
        ->and(strlen($clean->hash))->toBe(64)
        ->and($clean->origin)->toBe('https://api.openai.com')
        ->and($withSecret->contextJson)->toContain('max_output_tokens')
        ->and($withSecret->contextJson)->not->toContain('sk-secret');
});

test('DirectBatchPolicy ограничивает числовые настройки после runtime-замены', function (
    int $items, int $chunk, int $bytes, int $expectedItems, int $expectedChunk, int $openAi, int $gemini,
): void {
    config()->set('llm.direct_batch.max_items', $items);
    config()->set('llm.direct_batch.settlement_chunk_size', $chunk);
    $policy = new DirectBatchPolicy(['max_openai_bytes' => (string) $bytes, 'max_gemini_bytes' => (string) $bytes]);

    expect($policy->maxItems)->toBe($expectedItems)
        ->and($policy->settlementChunkSize)->toBe($expectedChunk)
        ->and($policy->maxOpenAiBytes)->toBe($openAi)
        ->and($policy->maxGeminiBytes)->toBe($gemini);
})->with([
    [0, 0, 1023, 1, 1, 1024, 1024],
    [1, 1, 1024, 1, 1, 1024, 1024],
    [1000, 100, 7_500_001, 1000, 100, 7_500_001, 7_500_000],
    [1001, 101, 48_000_001, 1000, 100, 48_000_000, 7_500_000],
]);

test('DirectBatchPolicy отделяет отсрочку работы от потолка опроса и требует явного допуска', function (): void {
    config()->set('llm.direct_batch.enabled', true);
    config()->set('llm.direct_batch.poll_interval_seconds', '60');
    $wire = batchTestOpenAiWire();
    $policy = new DirectBatchPolicy(['enabled' => true, 'collect_window_seconds' => '15', 'max_poll_interval_seconds' => '5']);
    expect($policy->isEligible($wire))->toBeTrue()
        ->and($policy->deferSeconds())->toBe(75)
        ->and($policy->backoffSeconds(0))->toBe(5)
        ->and($policy->backoffSeconds(11))->toBe(5)
        ->and((new DirectBatchPolicy([]))->isEligible($wire))->toBeFalse()
        ->and((new DirectBatchPolicy(['enabled' => 'true']))->isEligible($wire))->toBeFalse()
        ->and((new DirectBatchPolicy(['enabled' => true, 'allowed_purposes' => null]))->isEligible($wire))->toBeFalse()
        ->and((new DirectBatchPolicy(['enabled' => true, 'allowed_purposes' => []]))->isEligible($wire))->toBeFalse();

    $policy = new DirectBatchPolicy(['collect_window_seconds' => -1, 'poll_interval_seconds' => 0, 'max_poll_interval_seconds' => 2000]);
    expect($policy->deferSeconds())->toBe(5)
        ->and($policy->backoffSeconds(-1))->toBe(1)
        ->and($policy->backoffSeconds(10))->toBe(1024)
        ->and($policy->backoffSeconds(11))->toBe(1024);
});

test('DirectBatchPolicy применяет все правила допуска и вычисляет promptFamily', function (): void {
    $disabled = new DirectBatchPolicy(['enabled' => false]);
    $wire = batchTestOpenAiWire();
    expect($disabled->isEligible($wire))->toBeFalse()
        ->and($disabled->denialReason($wire))->toBe('direct_batch_disabled');

    $policy = new DirectBatchPolicy([
        'enabled' => true,
        'allowed_purposes' => ['screening', 'discovery', 'rows'],
        'max_openai_bytes' => 4096,
        'max_gemini_bytes' => 4096,
    ]);

    expect($policy->isEligible($wire))->toBeTrue()
        ->and($policy->promptFamily($wire, 'estimate.rows'))->toStartWith('rows:estimate.rows:v3:')
        ->and($policy->compatibilityKey($wire, 'estimate.rows')->provider)->toBe('openai');

    expect($policy->denialReason(batchTestOpenAiWire(purpose: TaskPurpose::Repair)))->toBe('unsupported_purpose')
        ->and($policy->denialReason(batchTestOpenAiWire(provider: 'agenthub')))->toBe('unsupported_provider')
        ->and($policy->denialReason(batchTestOpenAiWire(provider: 'openai_compatible')))->toBe('unsupported_provider')
        ->and($policy->denialReason(batchTestOpenAiWire(provider: 'deterministic')))->toBe('unsupported_provider')
        ->and($policy->denialReason(batchTestOpenAiWire(billingMode: 'subscription_quota')))->toBe('subscription_quota_excluded')
        ->and($policy->denialReason(batchTestOpenAiWire(options: ['max_output_tokens' => 1024, 'billing_mode' => 'subscription_quota'])))->toBe('subscription_quota_excluded')
        ->and($policy->denialReason(batchTestOpenAiWire(provider: 'gemini', model: 'gemini-2.5-flash', apiVersion: 'v1', options: ['max_output_tokens' => 1024, 'api_surface' => 'interactions'])))->toBe('gemini_interactions_excluded')
        ->and($policy->denialReason(batchTestOpenAiWire(provider: 'gemini', model: 'gemini-4-hydrogen', apiVersion: 'v1beta')))->toBe('gemini4_requires_v1')
        ->and($policy->denialReason(batchTestOpenAiWire(tierMultiplier: '0.5')))->toBe('tier_multiplier_required')
        ->and($policy->denialReason(batchTestOpenAiWire(stream: true)))->toBe('streaming_or_background_excluded')
        ->and($policy->denialReason(batchTestOpenAiWire(background: true)))->toBe('streaming_or_background_excluded')
        ->and($policy->denialReason(batchTestOpenAiWire(userText: str_repeat('x', 5000))))->toBe('wire_bytes_exceeded');

    // Explicit cache exclusion.
    $geminiWire = batchTestOpenAiWire(provider: 'gemini', model: 'gemini-2.5-flash', apiVersion: 'v1');
    $ctx = $geminiWire->operation->context;
    $fileKey = new FileAssetKey($ctx, hash('sha256', 'pdf'), 'application/pdf');
    $fileAsset = new ProviderFileAsset($fileKey, 'https://generativelanguage.googleapis.com/v1/files/abc123', 'ACTIVE', '2099-01-01T00:00:00Z', 100);
    $cacheKey = new ContextCacheKey($ctx, $geminiWire->operation->generation->system->hash, hash('sha256', 'schema'), hash('sha256', 'rep'), CachePrefix::orderingHash([$fileAsset]));
    $cachedWire = batchTestOpenAiWire(
        provider: 'gemini',
        model: 'gemini-2.5-flash',
        apiVersion: 'v1',
        cache: new ContextCacheAsset($cacheKey, 'cachedContents/abc', '2099-01-01T00:00:00Z'),
        prefix: new CachePrefix($cacheKey, $geminiWire->operation->generation->system, [$fileAsset]),
    );
    expect($policy->denialReason($cachedWire))->toBe('explicit_cache_excluded');
});

test('DirectBatchWireStorage выполняет lossless сохранение, восстановление с проверкой fingerprint и хранит артефакты', function (): void {
    Storage::fake('local');
    $storage = new DirectBatchWireStorage(new ReceiptsOptions('local', 'llm-receipts/v2'));

    $capabilities = new ProviderCapabilities(
        context: new PinnedLlmContext('openai', 'acc-1', 'v1', 'gpt-4o-mini', 'v1', ['max_output_tokens' => 1024], [], null, null),
        apiSurface: 'responses',
        version: 'cap/1',
        validUntil: '2099-01-01T00:00:00Z',
        files: true,
        explicitCache: false,
        implicitCache: true,
        minimumCacheTokens: 1024,
        maximumFileBytes: 1024 * 1024,
        maximumTtlSeconds: 3600,
        evidence: 'test',
    );
    $wire = batchTestOpenAiWire(capabilities: $capabilities);
    $callId = (string) Str::uuid();
    $saved = $storage->put($wire, $callId);

    expect($saved['disk'])->toBe('local')
        ->and($saved['key'])->toBe("direct-batch-wires/v1/{$callId}.json")
        ->and($saved['bytes'])->toBe(strlen($wire->body))
        ->and(strlen($saved['sha256']))->toBe(64);

    $item = new DirectBatchItemRecord(
        id: (string) Str::uuid(),
        batchId: (string) Str::uuid(),
        physicalCallId: $callId,
        logicalRequestId: (string) Str::uuid(),
        reservationId: (string) Str::uuid(),
        workId: (string) Str::uuid(),
        analysisRunId: (string) Str::uuid(),
        ownerAttemptId: (string) Str::uuid(),
        authorizedWorkGeneration: 1,
        requestEpoch: 1,
        recipeHash: $wire->operation->identity->recipeHash,
        expectedInputHash: $wire->operation->identity->inputHash,
        logicalKey: $wire->operation->identity->logicalKey,
        wireFingerprint: $wire->fingerprint,
        wireDisk: $saved['disk'],
        wireKey: $saved['key'],
        wireSha256: $saved['sha256'],
        wireBytes: $saved['bytes'],
        wireMetaJson: $saved['meta_json'],
        financialState: DirectBatchItemFinancialState::Queued,
        consumerState: DirectBatchItemConsumerState::Waiting,
        receiptOutcome: null,
        settledAt: null,
        createdAt: '2026-12-15T00:00:00Z',
        updatedAt: '2026-12-15T00:00:00Z',
    );

    $restored = $storage->restore($item);
    expect($restored->fingerprint)->toBe($wire->fingerprint)
        ->and($restored->body)->toBe($wire->body)
        ->and($restored->headers)->toBe(['OpenAI-Organization' => 'org_test'])
        ->and($restored->operation->context->json)->toBe($wire->operation->context->json)
        ->and($restored->operation->pricing->json)->toBe($wire->operation->pricing->json);

    // SHA-256 tamper fails closed.
    Storage::disk('local')->put($saved['key'], '{"tampered":true}');
    expect(fn (): ProviderWireRequest => $storage->restore($item))->toThrow(ReceiptUnavailable::class, 'SHA-256 mismatch');

    // Artifact put/get roundtrip.
    $batchId = (string) Str::uuid();
    $artifact = $storage->putArtifact($batchId, 'output', '{"ok":true}');
    expect($storage->getArtifact($artifact['disk'], $artifact['key'], $artifact['sha256']))->toBe('{"ok":true}');
    expect(fn (): string => $storage->getArtifact($artifact['disk'], $artifact['key'], str_repeat('0', 64)))
        ->toThrow(ReceiptUnavailable::class, 'SHA-256 mismatch');
});

test('DirectBatchWireStorage запрещает I/O внутри активной транзакции БД', function (): void {
    Storage::fake('local');
    $storage = new DirectBatchWireStorage(new ReceiptsOptions('local', 'llm-receipts/v2'));
    $wire = batchTestOpenAiWire();

    DB::transaction(static function () use ($storage, $wire): void {
        expect(fn (): array => $storage->put($wire, (string) Str::uuid()))
            ->toThrow(DomainException::class, 'must run outside database transactions');
    });
});
