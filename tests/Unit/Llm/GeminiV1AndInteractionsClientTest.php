<?php

declare(strict_types=1);

use App\Dto\Llm\Cache\CachePrefix;
use App\Dto\Llm\Cache\ContextCacheAsset;
use App\Dto\Llm\Cache\ContextCacheKey;
use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderCapabilities;
use App\Dto\Llm\Cache\ProviderFileAsset;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\PromptSnapshot;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Llm\AuthHeaderScheme;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\TaskPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Services\Llm\Execution\ProviderGenerationInput;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Providers\GeminiAssetClient;
use App\Services\Llm\Providers\GeminiGenerateContentClient;
use App\Services\Llm\Providers\GeminiInteractionsClient;
use App\Services\Llm\Schema\JsonSchemaGenerator;
use App\Services\Llm\Schema\ProviderSchemaCompiler;

/**
 * @param  array<string, bool|int|string|null>  $options
 * @param  array<string, bool|int|string|null>  $thinking
 * @param  list<ProviderFileAsset>  $files
 */
function makeGemini4Plan(
    string $model = 'gemini-4-neon',
    string $apiVersion = 'v1',
    array $options = ['max_output_tokens' => 65_536],
    array $thinking = ['level' => 'xhigh'],
    array $files = [],
    ?ContextCacheAsset $cache = null,
    ?CachePrefix $prefix = null,
    ?ProviderCapabilities $capabilities = null,
    OperationPurpose $purpose = OperationPurpose::Generate,
    ?string $inputHash = null,
): ProviderOperationPlan {
    $context = new PinnedLlmContext(
        provider: 'gemini',
        account: 'gemini-primary',
        apiVersion: $apiVersion,
        model: $model,
        routePolicyVersion: 'catalog/2',
        options: $options,
        thinking: $thinking,
    );
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: $purpose,
        inputMaxTokens: 500_000,
        outputMaxTokens: 65_536,
        thinkingMaxTokens: 65_536,
        thinkingIncludedInOutput: false,
        inputPerMillion: 3_000_000,
        outputPerMillion: 15_000_000,
        thinkingPerMillion: 15_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 2048,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:'.$model,
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 150_000,
        schemaVersion: 2,
        cacheWrite30mPerMillion: 0,
        cacheWrite12hPerMillion: 0,
    );
    $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema((new JsonSchemaGenerator)->generate(ScreeningResult::class, canonical: true)));
    $identity = new RequestIdentity(
        recipeHash: str_repeat('a', 64),
        inputHash: $inputHash ?? str_repeat('b', 64),
        purpose: $purpose,
        semanticReaskOrdinal: 0,
        replayIntentId: '00000000-0000-4000-8000-000000000021',
    );

    $generation = $purpose === OperationPurpose::Generate
        ? new ProviderGenerationInput(
            system: new PromptSnapshot('Gemini 4 system rules.', 1),
            user: 'Extract positions from this estimate.',
            schema: $schema,
            files: $files,
            cache: $cache,
            prefix: $prefix,
            capabilities: $capabilities,
            purpose: TaskPurpose::Screening,
        )
        : null;

    return new ProviderOperationPlan(
        identity: $identity,
        context: $context,
        pricing: $pricing,
        consumerCorrelationId: 'corr-gemini4-1',
        generation: $generation,
    );
}

test('GeminiGenerateContentClient использует GA v1, UPPERCASE thinkingLevel (XHIGH), вырезает temperature/topP/topK и принимает /v1/files/ без cachedContents', function (): void {
    $client = new GeminiGenerateContentClient;
    $pdfBytes = "%PDF-1.7\ngemini 4 estimate\n";
    $baseContext = new PinnedLlmContext(
        provider: 'gemini',
        account: 'gemini-primary',
        apiVersion: 'v1',
        model: 'gemini-4-neon',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.2', 'top_p' => '0.9', 'top_k' => 40],
        thinking: ['level' => 'xhigh'],
    );
    $caps = new ProviderCapabilities($baseContext, 'generateContent', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4 implicit only');
    $file = new ProviderFileAsset(
        key: new FileAssetKey($baseContext, hash('sha256', $pdfBytes), 'application/pdf'),
        uri: 'https://generativelanguage.googleapis.com/v1/files/gem4file123',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
    );

    $plan = makeGemini4Plan(
        model: 'gemini-4-neon',
        apiVersion: 'v1',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.2', 'top_p' => '0.9', 'top_k' => 40],
        thinking: ['level' => 'xhigh'],
        files: [$file],
        capabilities: $caps,
    );

    $wire = $client->compile($plan);
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($wire->method)->toBe('POST')
        ->and($wire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/models/gemini-4-neon:generateContent')
        ->and($wire->authScheme)->toBe(AuthHeaderScheme::XGoogApiKey)
        ->and($decoded['generationConfig']['thinkingConfig']['thinkingLevel'])->toBe('XHIGH')
        ->and($decoded['generationConfig']['maxOutputTokens'])->toBe(65_536)
        ->and($decoded['generationConfig']['mediaResolution'])->toBe('MEDIA_RESOLUTION_HIGH')
        ->and(array_key_exists('temperature', $decoded['generationConfig']))->toBeFalse()
        ->and(array_key_exists('topP', $decoded['generationConfig']))->toBeFalse()
        ->and(array_key_exists('topK', $decoded['generationConfig']))->toBeFalse()
        ->and(array_key_exists('cachedContent', $decoded))->toBeFalse()
        ->and($decoded['systemInstruction']['parts'][0]['text'])->toBe('Gemini 4 system rules.')
        ->and($decoded['contents'][0]['parts'][0]['fileData']['fileUri'])->toBe('https://generativelanguage.googleapis.com/v1/files/gem4file123')
        ->and($decoded['contents'][0]['parts'][1]['text'])->toBe('Extract positions from this estimate.');
});

test('GeminiGenerateContentClient отклоняет MINIMAL, thinkingBudget и запрещённый gemini-4-argon', function (): void {
    $client = new GeminiGenerateContentClient;

    $minimalPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', thinking: ['level' => 'minimal']);
    expect(fn () => $client->compile($minimalPlan))->toThrow(InvalidArgumentException::class, 'minimal');

    $budgetPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', thinking: ['budget' => 1024]);
    expect(fn () => $client->compile($budgetPlan))->toThrow(InvalidArgumentException::class, 'thinkingBudget');

    $argonPlan = makeGemini4Plan(model: 'gemini-4-argon', thinking: ['level' => 'low']);
    expect(fn () => $client->compile($argonPlan))->toThrow(InvalidArgumentException::class, 'banned');
});

test('GeminiAssetClient работает на GA /upload/v1/files и /v1/files/ и НИКОГДА не создаёт cachedContents для Gemini 4 или explicitCache=false', function (): void {
    $client = new GeminiAssetClient;
    $pdfBytes = "%PDF-1.7\n".str_repeat('B', 9 * 1024 * 1024);
    $context = new PinnedLlmContext('gemini', 'gemini-primary', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'medium']);
    $capsImplicitOnly = new ProviderCapabilities($context, 'generateContent', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4');
    $capsBogusExplicit = new ProviderCapabilities($context, 'generateContent', 'catalog/2', '2027-12-31T23:59:59Z', true, true, true, 4096, 52_428_800, 172800, 'misconfigured explicit');

    $fileKey = new FileAssetKey($context, hash('sha256', $pdfBytes), 'application/pdf');
    $uploadPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536], thinking: ['level' => 'medium'], purpose: OperationPurpose::FileUpload, inputHash: $fileKey->hash);

    $uploadWire = $client->upload($uploadPlan, $capsImplicitOnly, $fileKey, $pdfBytes);
    expect($uploadWire->endpoint)->toBe('https://generativelanguage.googleapis.com/upload/v1/files')
        ->and($uploadWire->headers)->toBe(['X-Goog-Upload-Protocol' => 'multipart']);

    $lookupPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536], thinking: ['level' => 'medium'], purpose: OperationPurpose::Lookup, inputHash: $fileKey->hash);
    $lookupWire = $client->lookup($lookupPlan, $capsImplicitOnly, $fileKey, 'files/gem4file123');
    expect($lookupWire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/files/gem4file123')
        ->and($lookupWire->method)->toBe('GET');

    // createCache MUST return null on Gemini 4 even if capabilities erroneously set explicitCache=true!
    $fileAsset = new ProviderFileAsset($fileKey, 'https://generativelanguage.googleapis.com/v1/files/gem4file123', 'ACTIVE', gmdate('c', time() + 86400));
    $system = new PromptSnapshot('System', 1);
    $cacheKey = new ContextCacheKey($context, $system->hash, str_repeat('c', 64), str_repeat('d', 64), CachePrefix::orderingHash([$fileAsset]));
    $prefix = new CachePrefix($cacheKey, $system, [$fileAsset]);
    $cachePlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536], thinking: ['level' => 'medium'], purpose: OperationPurpose::CacheCreate, inputHash: $cacheKey->hash);

    expect($client->createCache($cachePlan, $capsImplicitOnly, $prefix, 10_000, 10, 50_000, 3600))->toBeNull()
        ->and($client->createCache($cachePlan, $capsBogusExplicit, $prefix, 10_000, 10, 50_000, 3600))->toBeNull();

    // refreshCache and cachedContents lookup MUST be denied on Gemini 4
    $refreshPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536], thinking: ['level' => 'medium'], purpose: OperationPurpose::CacheRefresh, inputHash: $cacheKey->hash);
    $cacheAsset = new ContextCacheAsset($cacheKey, 'cachedContents/never-used', gmdate('c', time() + 3600));
    expect(fn () => $client->refreshCache($refreshPlan, $capsBogusExplicit, $cacheAsset, 10_000, 3600))
        ->toThrow(OperationDenied::class);
    expect(fn () => $client->lookup($lookupPlan, $capsBogusExplicit, $cacheKey, 'cachedContents/never-used'))
        ->toThrow(OperationDenied::class);
});

test('GeminiInteractionsClient компилирует POST /v1/interactions с processing.page_options, lowercase thinking_level и декодирует ответ', function (): void {
    $client = new GeminiInteractionsClient;
    $context = new PinnedLlmContext(
        provider: 'gemini',
        account: 'gemini-primary',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.5'],
        thinking: ['level' => 'XHIGH'],
    );
    $caps = new ProviderCapabilities($context, 'interactions', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4 interactions');
    $plan = makeGemini4Plan(
        model: 'gemini-4-hydrogen',
        apiVersion: 'v1',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.5'],
        thinking: ['level' => 'XHIGH'],
        capabilities: $caps,
    );

    $wire = $client->compilePageSlice(
        plan: $plan,
        fileUri: 'https://generativelanguage.googleapis.com/v1/files/pdf300pages',
        startPage: 11,
        endPage: 20,
        contentLayers: ['page_image', 'page_text'],
        resolution: 'high',
    );
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($wire->method)->toBe('POST')
        ->and($wire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/interactions')
        ->and($wire->authScheme)->toBe(AuthHeaderScheme::XGoogApiKey)
        ->and($decoded['model'])->toBe('gemini-4-hydrogen')
        ->and($decoded['system_instruction'])->toBe('Gemini 4 system rules.')
        ->and($decoded['generation_config'])->toBe([
            'max_output_tokens' => 65_536,
            'thinking_level' => 'xhigh',
            'thinking_summaries' => 'none',
        ])
        ->and($decoded['input'][0])->toBe([
            'mime_type' => 'application/pdf',
            'processing' => [
                'page_options' => [
                    'content_layers' => ['page_image', 'page_text'],
                    'end_page' => 20,
                    'start_page' => 11,
                ],
                'type' => 'static',
            ],
            'resolution' => 'high',
            'type' => 'document',
            'uri' => 'https://generativelanguage.googleapis.com/v1/files/pdf300pages',
        ])
        ->and($decoded['input'][1])->toBe([
            'text' => 'Extract positions from this estimate.',
            'type' => 'text',
        ])
        ->and($decoded['response_format']['type'])->toBe('text')
        ->and($decoded['response_format']['mime_type'])->toBe('application/json')
        ->and($decoded['response_format']['schema'])->toBeArray();

    // Decode Interactions response
    $completed = $client->decode(json_encode([
        'status' => 'completed',
        'outputs' => [
            ['type' => 'thought', 'text' => 'internal reasoning'],
            ['type' => 'text', 'text' => '{"ok":true}'],
        ],
    ], JSON_THROW_ON_ERROR));
    expect($completed->finishReason)->toBe('STOP')
        ->and($completed->modelJson)->toBe('{"ok":true}')
        ->and($completed->unexpectedContent)->toBeFalse();

    $incomplete = $client->decode(json_encode([
        'status' => 'incomplete',
        'incomplete_reason' => 'max_output_tokens',
        'outputs' => [],
    ], JSON_THROW_ON_ERROR));
    expect($incomplete->finishReason)->toBe('MAX_TOKENS')
        ->and($incomplete->unexpectedContent)->toBeFalse();

    // Invalid page range and banned model rejected
    expect(fn () => $client->compilePageSlice($plan, 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 20, 10))
        ->toThrow(InvalidArgumentException::class, 'page_options');
});
