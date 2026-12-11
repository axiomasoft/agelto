<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;

/**
 * @param  array<string, bool|int|string|null>  $options
 * @param  array<string, bool|int|string|null>  $thinking
 * @param  list<ProviderFileAsset>  $files
 * @param  list<InlineFileAttachment>  $inlineFiles
 */
function makeResponsesPlan(
    string $model,
    array $options = ['max_output_tokens' => 4096],
    array $thinking = [],
    array $files = [],
    array $inlineFiles = [],
    ?string $plannedCacheTtlOverride = null,
    OperationPurpose $purpose = OperationPurpose::Generate,
): ProviderOperationPlan {
    $expectedPrefixReuses = is_int($options['expected_prefix_reuses'] ?? null) ? $options['expected_prefix_reuses'] : 1;
    $requestedCacheTtl = is_string($options['prompt_cache_ttl'] ?? null) ? $options['prompt_cache_ttl'] : null;
    $plannedCacheTtl = $plannedCacheTtlOverride ?? OpenAiResponsesClient::resolvePlannedCacheTtl($expectedPrefixReuses, $requestedCacheTtl);

    $context = new PinnedLlmContext(
        provider: 'openai',
        account: 'openai-primary',
        apiVersion: 'v1',
        model: $model,
        routePolicyVersion: 'catalog/2',
        options: $options,
        thinking: $thinking,
    );
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: $purpose,
        inputMaxTokens: 128_000,
        outputMaxTokens: 16_384,
        thinkingMaxTokens: 16_384,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 5_000_000,
        thinkingPerMillion: 5_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:'.$model,
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 50_000,
        schemaVersion: 2,
        cacheWrite30mPerMillion: 1_250_000,
        cacheWrite12hPerMillion: 2_500_000,
        longContextThresholdTokens: 272_000,
        longContextInputMultiplier: '2.0',
        longContextOutputMultiplier: '1.5',
        plannedCacheTtl: $plannedCacheTtl,
    );
    $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema((new JsonSchemaGenerator)->generate(ScreeningResult::class, canonical: true)));
    $identity = new RequestIdentity(
        recipeHash: str_repeat('a', 64),
        inputHash: str_repeat('b', 64),
        purpose: $purpose,
        semanticReaskOrdinal: 0,
        replayIntentId: '00000000-0000-4000-8000-000000000001',
    );

    $capabilities = new ProviderCapabilities(
        context: $context,
        apiSurface: 'responses',
        version: 'catalog/2',
        validUntil: '2027-12-31T23:59:59Z',
        files: true,
        explicitCache: false,
        implicitCache: false,
        minimumCacheTokens: 1024,
        maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
        maximumTtlSeconds: 43200,
        evidence: 'catalog:'.$model,
        promptCacheTtls: ['30m', '12h'],
        promptCacheBreakpoints: true,
    );

    return new ProviderOperationPlan(
        identity: $identity,
        context: $context,
        pricing: $pricing,
        consumerCorrelationId: 'corr-responses-1',
        generation: new ProviderGenerationInput(
            system: new PromptSnapshot('Reusable developer instructions and dictionaries.', 1),
            user: 'Analyze the estimate page.',
            schema: $schema,
            files: $files,
            capabilities: $capabilities,
            purpose: TaskPurpose::Screening,
            inlineFiles: $inlineFiles,
        ),
    );
}

function makeResponsesReceipt(string $body, string $model = 'gpt-6.1-terra'): VerifiedReceipt
{
    $context = new PinnedLlmContext('openai', 'openai-primary', 'v1', $model, 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $auth = new AuthorizedProviderOperation(
        logicalRequestId: '00000000-0000-4000-8000-000000000010',
        physicalCallId: '00000000-0000-4000-8000-000000000011',
        requestEpoch: 1,
        sendAuthorizationToken: 'token',
        ownerAttemptId: '00000000-0000-4000-8000-000000000012',
        ownerWorkGeneration: 1,
        reservationId: '00000000-0000-4000-8000-000000000013',
    );
    $call = new ProviderCall(
        authorization: $auth,
        purpose: OperationPurpose::Generate,
        recipeHash: str_repeat('a', 64),
        inputHash: str_repeat('b', 64),
        context: $context,
        currency: 'USD',
        periodId: '00000000-0000-4000-8000-000000000014',
        upperBound: '0.10000000',
        requestState: 'authorized',
        claimed: true,
        receiptId: '00000000-0000-4000-8000-000000000015',
        receiptDisk: 'local',
        receiptUploadKey: 'receipt.json',
        receiptHash: hash('sha256', $body),
        outcome: 'succeeded',
        recordedAssessment: null,
    );
    $assessment = new ReceiptAssessment(
        outcome: ReceiptOutcome::Success,
        cost: null,
        policyEvidence: 'openai/2:responses_reported_usage',
        usage: new ProviderUsage(100, 0, 20, 0, 0, false),
    );

    return new VerifiedReceipt($call, hash('sha256', $body), 200, $body, $assessment);
}

test('структурированный и сырой JSON дают одинаковую подпись, некорректный сырой JSON отклоняется', function (): void {
    $plan = makeResponsesPlan('gpt-6-luna');
    $origin = 'https://api.openai.com';
    $endpoint = $origin.'/v1/responses';
    $structured = new ProviderWireRequest($plan, 'POST', $endpoint, $origin, ['z' => 'a/b', 'a' => [1]]);
    $raw = new ProviderWireRequest($plan, 'POST', $endpoint, $origin, '{"a":[1],"z":"a/b"}');

    expect($structured->body)->toBe($raw->body)
        ->and($structured->bodyHash)->toBe($raw->bodyHash)
        ->and($structured->fingerprint)->toBe($raw->fingerprint);
    expect(fn () => new ProviderWireRequest($plan, 'POST', $endpoint, $origin, '{"broken":'))
        ->toThrow(JsonException::class);
    expect(fn () => new ProviderWireRequest($plan, 'POST', $endpoint, $origin, ['invalid' => "\xff"]))
        ->toThrow(JsonException::class);
});

test('при компиляции inline PDF не создаётся третья копия base64 для проверки JSON', function (): void {
    $pdf = InlineFileAttachment::fromBytes('fixture.pdf', str_repeat('x', 9 * 1_048_576));
    $plan = makeResponsesPlan('gpt-6-luna', inlineFiles: [$pdf]);
    $client = new OpenAiResponsesClient;

    memory_reset_peak_usage();
    $baseline = memory_get_usage(true);
    $wire = $client->compileGeneration($plan, 'https://provider.test');
    $peakGrowth = memory_get_peak_usage(true) - $baseline;

    expect(strlen($wire->body))->toBeGreaterThan(12 * 1_048_576)
        ->and($peakGrowth)->toBeLessThan(30 * 1_048_576);
});

test('gpt-6-luna при N=1 и effort=none шлёт POST /v1/responses, developer в input[0], store=false, temperature=0 и explicit без breakpoint', function (): void {
    $client = new OpenAiResponsesClient;
    $plan = makeResponsesPlan(
        model: 'gpt-6-luna',
        options: ['max_output_tokens' => 4096, 'temperature' => 0, 'expected_prefix_reuses' => 1],
        thinking: ['effort' => 'none'],
    );
    $wire = $client->compileGeneration($plan, 'https://api.openai.com');
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($wire->method)->toBe('POST')
        ->and($wire->endpoint)->toBe('https://api.openai.com/v1/responses')
        ->and($wire->authScheme)->toBe(AuthHeaderScheme::Bearer)
        ->and($decoded['model'])->toBe('gpt-6-luna')
        ->and($decoded['store'])->toBeFalse()
        ->and(array_key_exists('instructions', $decoded))->toBeFalse()
        ->and($decoded['input'][0]['role'])->toBe('developer')
        ->and($decoded['input'][0]['content'][0]['type'])->toBe('input_text')
        ->and(array_key_exists('prompt_cache_breakpoint', $decoded['input'][0]['content'][0]))->toBeFalse()
        ->and($decoded['prompt_cache_options'])->toBe(['mode' => 'explicit'])
        ->and(array_key_exists('prompt_cache_key', $decoded))->toBeFalse()
        ->and(array_key_exists('prompt_cache_retention', $decoded))->toBeFalse()
        ->and($decoded['reasoning'])->toBe(['effort' => 'none'])
        ->and($decoded['temperature'])->toBe(0)
        ->and($decoded['text']['format']['type'])->toBe('json_schema')
        ->and($decoded['text']['format']['strict'])->toBeTrue()
        ->and($decoded['text']['format']['schema']['additionalProperties'])->toBeFalse()
        ->and($client->isUncachedGenerationBody($wire->body))->toBeTrue();
});

test('при N>=2 добавляется prompt_cache_breakpoint строго в input[0] developer (30m и 12h), но не на user/PDF', function (string $ttl): void {
    $client = new OpenAiResponsesClient;
    $plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: [
            'max_output_tokens' => 8192,
            'expected_prefix_reuses' => 4,
            'prompt_cache_ttl' => $ttl,
            'temperature' => 0,
            'top_p' => '0.9',
        ],
        thinking: ['effort' => 'low'],
    );
    $wire = $client->compileGeneration($plan, 'https://api.openai.com');
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($decoded['prompt_cache_options'])->toBe(['mode' => 'explicit', 'ttl' => $ttl])
        ->and($decoded['input'][0]['role'])->toBe('developer')
        ->and($decoded['input'][0]['content'][0]['prompt_cache_breakpoint'])->toBe(['mode' => 'explicit', 'ttl' => $ttl])
        ->and(array_key_exists('prompt_cache_breakpoint', $decoded['input'][1]['content'][0]))->toBeFalse()
        ->and(array_key_exists('temperature', $decoded))->toBeFalse()
        ->and(array_key_exists('top_p', $decoded))->toBeFalse()
        ->and($decoded['reasoning'])->toBe(['effort' => 'low'])
        ->and($client->isUncachedGenerationBody($wire->body))->toBeFalse();
})->with(['30m', '12h']);

test('temperature и top_p всегда вырезаются при effort != none, а gpt-6.2-sol/astra отклоняют effort=none', function (): void {
    $client = new OpenAiResponsesClient;

    // gpt-6-luna with effort=medium MUST omit temperature and top_p
    $lunaReasoning = makeResponsesPlan(
        model: 'gpt-6-luna',
        options: ['max_output_tokens' => 4096, 'temperature' => '0.2', 'top_p' => '0.8'],
        thinking: ['effort' => 'medium'],
    );
    $decoded = json_decode($client->compileGeneration($lunaReasoning, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('temperature', $decoded))->toBeFalse()
        ->and(array_key_exists('top_p', $decoded))->toBeFalse()
        ->and($decoded['reasoning'])->toBe(['effort' => 'medium']);

    // gpt-6.2-sol and gpt-6.2-astra MUST reject effort=none
    foreach (['gpt-6.2-sol', 'gpt-6.1-sol', 'gpt-6.2-astra'] as $model) {
        $badPlan = makeResponsesPlan(model: $model, thinking: ['effort' => 'none']);
        expect(fn () => $client->compileGeneration($badPlan, 'https://api.openai.com'))
            ->toThrow(InvalidArgumentException::class, 'none');
    }

    // gpt-6.2-sol with effort=high + include_encrypted_reasoning=true
    $solPlan = makeResponsesPlan(
        model: 'gpt-6.2-sol',
        options: ['max_output_tokens' => 16_384, 'temperature' => 0, 'include_encrypted_reasoning' => true],
        thinking: ['effort' => 'high'],
    );
    $solBody = json_decode($client->compileGeneration($solPlan, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('temperature', $solBody))->toBeFalse()
        ->and($solBody['include'])->toBe(['reasoning.encrypted_content'])
        ->and($solBody['reasoning'])->toBe(['effort' => 'high']);
});

test('OpenAiResponsesClient поддерживает input_file (file_id и base64 PDF) с detail=high и запрещает detail=low и бан-модели', function (): void {
    $client = new OpenAiResponsesClient;
    $pdfBytes = "%PDF-1.7\nestimate page 1\n";

    $baseContext = new PinnedLlmContext('openai', 'openai-primary', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $fileAsset = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, hash('sha256', $pdfBytes), 'application/pdf'),
        uri: 'openai://files/file-pdf123456',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
        fileSizeBytes: strlen($pdfBytes),
    );
    $inlinePdf = InlineFileAttachment::fromBytes('smeta.pdf', $pdfBytes);

    $plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096],
        thinking: ['effort' => 'low'],
        files: [$fileAsset],
        inlineFiles: [$inlinePdf],
    );

    $wire = $client->compileGeneration($plan, 'https://api.openai.com');
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
    $userContent = $decoded['input'][1]['content'];

    expect($userContent)->toHaveCount(3)
        ->and($userContent[0])->toBe([
            'detail' => 'high',
            'file_id' => 'file-pdf123456',
            'type' => 'input_file',
        ])
        ->and($userContent[1])->toBe([
            'detail' => 'high',
            'file_data' => 'data:application/pdf;base64,'.base64_encode($pdfBytes),
            'filename' => 'smeta.pdf',
            'type' => 'input_file',
        ])
        ->and($userContent[2]['type'])->toBe('input_text');

    // detail=low MUST be rejected
    expect(fn () => InlineFileAttachment::fromBytes('smeta.pdf', $pdfBytes, detail: 'low'))
        ->toThrow(InvalidArgumentException::class, 'low');

    $lowDetailPlan = makeResponsesPlan('gpt-6.1-terra', ['max_output_tokens' => 4096, 'file_detail' => 'low'], ['effort' => 'low']);
    expect(fn () => $client->compileGeneration($lowDetailPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'low');

    // Banned models MUST be rejected
    foreach (['gpt-6.1-tera', 'gemini-4-argon', 'gpt-6-luna-latest'] as $banned) {
        $bannedPlan = makeResponsesPlan($banned);
        expect(fn () => $client->compileGeneration($bannedPlan, 'https://api.openai.com'))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('OpenAiResponsesClient декодирует completed (с reasoning item), refusal, incomplete (без парсинга обрывка) и function_call', function (
    string $body,
    string $expectedFinish,
    string $expectedJson,
    bool $expectedUnexpected,
): void {
    $client = new OpenAiResponsesClient;
    $response = $client->decodeGeneration(makeResponsesReceipt($body));

    expect($response->finishReason)->toBe($expectedFinish)
        ->and($response->modelJson)->toBe($expectedJson)
        ->and($response->unexpectedContent)->toBe($expectedUnexpected);
})->with([
    'completed with reasoning + output_text' => [
        json_encode([
            'id' => 'resp_1',
            'object' => 'response',
            'status' => 'completed',
            'error' => null,
            'output' => [
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]],
            ],
        ], JSON_THROW_ON_ERROR),
        'STOP',
        '{"ok":true}',
        false,
    ],
    'completed with refusal' => [
        json_encode([
            'status' => 'completed',
            'error' => null,
            'output' => [
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => 'Cannot comply']]],
            ],
        ], JSON_THROW_ON_ERROR),
        'REFUSAL',
        '',
        false,
    ],
    'incomplete max_output_tokens drops partial JSON cleanly' => [
        json_encode([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"rows":[']]],
            ],
        ], JSON_THROW_ON_ERROR),
        'MAX_TOKENS',
        '',
        false,
    ],
    'incomplete content_filter' => [
        json_encode([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'content_filter'],
            'output' => [],
        ], JSON_THROW_ON_ERROR),
        'SAFETY',
        '',
        false,
    ],
    'unexpected function_call' => [
        json_encode([
            'status' => 'completed',
            'output' => [
                ['type' => 'function_call', 'name' => 'exec'],
            ],
        ], JSON_THROW_ON_ERROR),
        'UNSUPPORTED',
        '',
        true,
    ],
]);

test('OpenAiStrictSchemaCompiler валидирует жёсткие лимиты OpenAI Structured Outputs (root object, depth<=10, oneOf/allOf/not, enums)', function (): void {
    $compiler = new OpenAiStrictSchemaCompiler;

    // Root anyOf rejected
    expect(fn () => $compiler->strictify(['anyOf' => [['type' => 'object', 'properties' => []], ['type' => 'null']]]))
        ->toThrow(InvalidArgumentException::class, 'root');

    // Forbidden keywords oneOf / allOf / not rejected
    expect(fn () => $compiler->strictify(['type' => 'object', 'properties' => ['x' => ['oneOf' => [['type' => 'string']]]]]))
        ->toThrow(InvalidArgumentException::class, 'oneOf');

    // Nesting depth > 10 rejected
    $deep = ['type' => 'string'];
    for ($i = 0; $i < 11; $i++) {
        $deep = ['type' => 'object', 'properties' => ['nested' => $deep], 'required' => ['nested']];
    }
    expect(fn () => $compiler->strictify($deep))
        ->toThrow(InvalidArgumentException::class, 'nesting depth');

    // > 1000 enum values rejected
    $tooManyEnums = array_map(static fn (int $n): string => 'v'.$n, range(1, 1001));
    expect(fn () => $compiler->strictify(['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'enum' => $tooManyEnums]], 'required' => ['code']]))
        ->toThrow(InvalidArgumentException::class, 'enum');

    // > 250 enums with > 15_000 total chars rejected
    $longEnums = array_map(static fn (int $n): string => str_repeat('a', 60).$n, range(1, 260));
    expect(fn () => $compiler->strictify(['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'enum' => $longEnums]], 'required' => ['code']]))
        ->toThrow(InvalidArgumentException::class, 'enum string length');
});

test('OpenAiResponsesClient отклоняет несогласованный plannedCacheTtl между PricingSnapshot и wire-опциями, а при N=1 игнорирует breakpoint', function (): void {
    $client = new OpenAiResponsesClient;

    // N=1 resolves plannedCacheTtl='none' even if prompt_cache_ttl='30m' is passed -> explicit without breakpoint
    $n1Plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 1, 'prompt_cache_ttl' => '30m'],
        thinking: ['effort' => 'low'],
    );
    expect($n1Plan->pricing->plannedCacheTtl)->toBe('none');
    $n1Decoded = json_decode($client->compileGeneration($n1Plan, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($n1Decoded['prompt_cache_options'])->toBe(['mode' => 'explicit'])
        ->and(array_key_exists('prompt_cache_breakpoint', $n1Decoded['input'][0]['content'][0]))->toBeFalse();

    // Mismatched TTL: PricingSnapshot reserved 'none' while wire wants N=4 ('30m') -> rejected
    $underReservedPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 4, 'prompt_cache_ttl' => '30m'],
        thinking: ['effort' => 'low'],
        plannedCacheTtlOverride: 'none',
    );
    expect(fn () => $client->compileGeneration($underReservedPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'plannedCacheTtl');

    // Mismatched TTL: PricingSnapshot reserved '30m' while wire wants '12h' -> rejected
    $cheaperReservedPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 4, 'prompt_cache_ttl' => '12h'],
        thinking: ['effort' => 'low'],
        plannedCacheTtlOverride: '30m',
    );
    expect(fn () => $client->compileGeneration($cheaperReservedPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'plannedCacheTtl');

    // Mismatched TTL: PricingSnapshot reserved '30m' while wire is N=1 ('none') -> rejected
    $overReservedN1Plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 1],
        thinking: ['effort' => 'low'],
        plannedCacheTtlOverride: '30m',
    );
    expect(fn () => $client->compileGeneration($overReservedN1Plan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'plannedCacheTtl');

    // Contradictory TTL: N=2 with prompt_cache_ttl='none' MUST be rejected (every N>=2 requires prompt_cache_breakpoint)
    expect(fn () => OpenAiResponsesClient::resolvePlannedCacheTtl(2, 'none'))
        ->toThrow(InvalidArgumentException::class, 'prompt_cache_ttl');
    expect(fn () => makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 2, 'prompt_cache_ttl' => 'none'],
        thinking: ['effort' => 'low'],
        plannedCacheTtlOverride: 'none',
    ))->not->toThrow(InvalidArgumentException::class);
    $contradictoryN2Plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 2, 'prompt_cache_ttl' => 'none'],
        thinking: ['effort' => 'low'],
        plannedCacheTtlOverride: 'none',
    );
    expect(fn () => $client->compileGeneration($contradictoryN2Plan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'prompt_cache_ttl');

    // 12h option resolved once before PricingSnapshot aligns wire + snapshot cleanly
    $aligned12hPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 2, 'prompt_cache_ttl' => '12h'],
        thinking: ['effort' => 'low'],
    );
    $aligned12hBody = json_decode($client->compileGeneration($aligned12hPlan, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($aligned12hPlan->pricing->plannedCacheTtl)->toBe('12h')
        ->and($aligned12hBody['input'][0]['content'][0]['prompt_cache_breakpoint'])->toBe(['mode' => 'explicit', 'ttl' => '12h'])
        ->and($aligned12hBody['prompt_cache_options'])->toBe(['mode' => 'explicit', 'ttl' => '12h']);
});

test('OpenAiResponsesClient отклоняет background=true и проверяет суммарный лимит 50 MiB across uploaded и inline PDF', function (): void {
    $client = new OpenAiResponsesClient;

    // background=true MUST be rejected until async Responses polling exists
    $bgPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'background' => true],
        thinking: ['effort' => 'low'],
    );
    expect(fn () => $client->compileGeneration($bgPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'background');

    // Two 30 MiB uploaded PDFs -> 60 MiB > 50 MiB aggregate limit -> rejected
    $baseContext = new PinnedLlmContext('openai', 'openai-primary', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $pdf30a = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, str_repeat('1', 64), 'application/pdf'),
        uri: 'openai://files/file-30m-a',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
        fileSizeBytes: 30 * 1024 * 1024,
    );
    $pdf30b = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, str_repeat('2', 64), 'application/pdf'),
        uri: 'openai://files/file-30m-b',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
        fileSizeBytes: 30 * 1024 * 1024,
    );
    $twoUploadedPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096],
        thinking: ['effort' => 'low'],
        files: [$pdf30a, $pdf30b],
    );
    expect(fn () => $client->compileGeneration($twoUploadedPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, '50 MiB');

    // 30 MiB uploaded + 25 MiB inline -> 55 MiB > 50 MiB -> rejected
    $inline25 = InlineFileAttachment::fromBytes('big.pdf', "%PDF-1.7\n".str_repeat('X', 25 * 1024 * 1024));
    $mixedPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096],
        thinking: ['effort' => 'low'],
        files: [$pdf30a],
        inlineFiles: [$inline25],
    );
    expect(fn () => $client->compileGeneration($mixedPlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, '50 MiB');

    // 50 MiB uploaded + unknown-size (fileSizeBytes: null) uploaded PDF MUST fail closed (rejected!)
    $pdf50m = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, str_repeat('3', 64), 'application/pdf'),
        uri: 'openai://files/file-50m',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
        fileSizeBytes: InlineFileAttachment::MAX_DECODED_BYTES,
    );
    $unknownSizeFile = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, str_repeat('4', 64), 'application/pdf'),
        uri: 'openai://files/file-unknown-size',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
        fileSizeBytes: null,
    );
    $unknownSizePlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096],
        thinking: ['effort' => 'low'],
        files: [$pdf50m, $unknownSizeFile],
    );
    expect(fn () => $client->compileGeneration($unknownSizePlan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'fileSizeBytes');
});

test('OpenAiResponsesClient компилирует POST /v1/responses/input_tokens с идентичным input/text и декодирует legacy Chat Completions при recovery', function (): void {
    $client = new OpenAiResponsesClient;
    $plan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 3, 'prompt_cache_ttl' => '30m'],
        thinking: ['effort' => 'low'],
    );

    $genWire = $client->compileGeneration($plan, 'https://api.openai.com');
    $countPlan = makeResponsesPlan(
        model: 'gpt-6.1-terra',
        options: ['max_output_tokens' => 4096, 'expected_prefix_reuses' => 3, 'prompt_cache_ttl' => '30m'],
        thinking: ['effort' => 'low'],
        purpose: OperationPurpose::InputTokenCount,
    );
    $countWire = $client->compileInputTokenCount($countPlan, 'https://api.openai.com');
    expect(fn () => $client->compileInputTokenCount($plan, 'https://api.openai.com'))
        ->toThrow(InvalidArgumentException::class, 'input_tokens');

    $genBody = json_decode($genWire->body, true, flags: JSON_THROW_ON_ERROR);
    $countBody = json_decode($countWire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($countWire->method)->toBe('POST')
        ->and($countWire->endpoint)->toBe('https://api.openai.com/v1/responses/input_tokens')
        ->and($countWire->authScheme)->toBe(AuthHeaderScheme::Bearer)
        ->and($countBody['model'])->toBe($genBody['model'])
        ->and($countBody['input'])->toBe($genBody['input'])
        ->and($countBody['text'])->toBe($genBody['text'])
        ->and($countBody['reasoning'])->toBe($genBody['reasoning'])
        ->and(array_key_exists('max_output_tokens', $countBody))->toBeFalse()
        ->and(array_key_exists('store', $countBody))->toBeFalse();

    // Backwards-compatible legacy Chat Completions receipt decoding through ProviderCodecs('openai')
    $legacyBody = json_encode([
        'id' => 'chatcmpl-legacy-1',
        'object' => 'chat.completion',
        'model' => 'gpt-4.1-mini-2025-04-14',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => [
                'role' => 'assistant',
                'content' => '{"legacy":true}',
            ],
        ]],
    ], JSON_THROW_ON_ERROR);
    $legacyReceipt = makeResponsesReceipt($legacyBody, 'gpt-4.1-mini');
    $decoded = ProviderCodecs::default()->for('openai')->decodeGeneration($legacyReceipt);

    expect($decoded->finishReason)->toBe('STOP')
        ->and($decoded->modelJson)->toBe('{"legacy":true}')
        ->and($decoded->unexpectedContent)->toBeFalse();
});

test('OpenAiResponsesClient требует положительной поддержки promptCacheBreakpoints и TTL в promptCacheTtls для N >= 2', function (): void {
    $client = new OpenAiResponsesClient;
    $makeWithCaps = static function (array $options, bool $breakpoints, array $ttls) use ($client): array {
        $plan = makeResponsesPlan(
            model: 'gpt-6.1-terra',
            options: $options,
            thinking: ['effort' => 'low'],
        );
        $withCaps = new ProviderOperationPlan(
            identity: $plan->identity,
            context: $plan->context,
            pricing: $plan->pricing,
            consumerCorrelationId: $plan->consumerCorrelationId,
            generation: new ProviderGenerationInput(
                system: $plan->generation->system,
                user: $plan->generation->user,
                schema: $plan->generation->schema,
                capabilities: new ProviderCapabilities(
                    context: $plan->context,
                    apiSurface: 'responses',
                    version: 'v1',
                    validUntil: gmdate('c', time() + 86400),
                    files: true,
                    explicitCache: true,
                    implicitCache: true,
                    minimumCacheTokens: 1024,
                    maximumFileBytes: 52_428_800,
                    maximumTtlSeconds: 86400,
                    evidence: 'test',
                    promptCacheTtls: $ttls,
                    promptCacheBreakpoints: $breakpoints,
                ),
                purpose: $plan->generation->purpose,
            ),
            documentVersionId: $plan->documentVersionId,
        );
        $wire = $client->compileGeneration($withCaps, 'https://api.openai.com');

        return json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
    };

    // 1. N = 1 (explicit) NEVER emits prompt_cache_breakpoint even with full capability support
    $n1Body = $makeWithCaps(['max_output_tokens' => 4096, 'expected_prefix_reuses' => 1, 'prompt_cache_ttl' => '30m'], true, ['30m', '12h']);
    expect(array_key_exists('prompt_cache_breakpoint', $n1Body))->toBeFalse()
        ->and(array_key_exists('prompt_cache_breakpoint', $n1Body['input'][0]['content'][0]))->toBeFalse();

    // 2. N >= 2 with promptCacheBreakpoints = false MUST reject fail-closed
    expect(fn () => $makeWithCaps(['max_output_tokens' => 4096, 'expected_prefix_reuses' => 4, 'prompt_cache_ttl' => '30m'], false, ['30m', '12h']))
        ->toThrow(InvalidArgumentException::class, 'prompt_cache_breakpoint');

    // 3. N >= 2 with TTL missing from promptCacheTtls MUST reject fail-closed
    expect(fn () => $makeWithCaps(['max_output_tokens' => 4096, 'expected_prefix_reuses' => 4, 'prompt_cache_ttl' => '12h'], true, ['30m']))
        ->toThrow(InvalidArgumentException::class, 'not supported');

    // 4. N >= 2 with BOTH promptCacheBreakpoints = true AND matching TTL in promptCacheTtls emits breakpoint on developer part
    $supportedBody = $makeWithCaps(['max_output_tokens' => 4096, 'expected_prefix_reuses' => 4, 'prompt_cache_ttl' => '12h'], true, ['30m', '12h']);
    expect($supportedBody['input'][0]['content'][0]['prompt_cache_breakpoint'] ?? null)->toBe(['mode' => 'explicit', 'ttl' => '12h']);
});
