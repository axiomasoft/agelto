<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Cache\CachePrefix;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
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
use ControLlm\Errors\OperationDenied;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Providers\GeminiAssetClient;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\GeminiInteractionsClient;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;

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

test('GeminiGenerateContentClient и GeminiAssetClient требуют GA v1 для Gemini 4 (отклоняют v1beta), но разрешают ссылки на существующие v1beta file URIs', function (): void {
    $genClient = new GeminiGenerateContentClient;
    $assetClient = new GeminiAssetClient;
    $pdfBytes = "%PDF-1.7\ngemini4 v1beta check\n";

    // Generation with v1beta on Gemini 4 MUST be rejected
    $v1betaGenPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1beta', thinking: ['level' => 'medium']);
    expect(fn () => $genClient->compile($v1betaGenPlan))
        ->toThrow(InvalidArgumentException::class, 'GA v1');

    // Upload and Lookup with v1beta on Gemini 4 MUST be rejected
    $v1betaContext = new PinnedLlmContext('gemini', 'gemini-primary', 'v1beta', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'medium']);
    $v1betaCaps = new ProviderCapabilities($v1betaContext, 'generateContent', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'v1beta blocked');
    $v1betaKey = new FileAssetKey($v1betaContext, hash('sha256', $pdfBytes), 'application/pdf');
    $v1betaUploadPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1beta', purpose: OperationPurpose::FileUpload, inputHash: $v1betaKey->hash);
    $v1betaLookupPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1beta', purpose: OperationPurpose::Lookup, inputHash: $v1betaKey->hash);

    expect(fn () => $assetClient->upload($v1betaUploadPlan, $v1betaCaps, $v1betaKey, $pdfBytes))
        ->toThrow(OperationDenied::class, 'gemini4_requires_ga_v1')
        ->and(fn () => $assetClient->lookup($v1betaLookupPlan, $v1betaCaps, $v1betaKey, 'files/oldv1beta'))
        ->toThrow(OperationDenied::class, 'gemini4_requires_ga_v1');

    // Already-created v1beta file URI with REAL legacy v1beta FileAssetKey owned by same provider/account
    // is accepted on GA v1 Gemini 4 generation, while unowned (other account) v1beta key is rejected.
    $v1Context = new PinnedLlmContext('gemini', 'gemini-primary', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'medium']);
    $v1Caps = new ProviderCapabilities($v1Context, 'generateContent', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4 v1');
    $realLegacyV1BetaKey = new FileAssetKey($v1betaContext, hash('sha256', $pdfBytes), 'application/pdf');
    $legacyUriAsset = new ProviderFileAsset(
        key: $realLegacyV1BetaKey,
        uri: 'https://generativelanguage.googleapis.com/v1beta/files/legacyv1betafile',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
    );
    $v1WithLegacyUri = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', thinking: ['level' => 'medium'], files: [$legacyUriAsset], capabilities: $v1Caps);
    $wire = $genClient->compile($v1WithLegacyUri);
    $decoded = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
    expect($wire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/models/gemini-4-hydrogen:generateContent')
        ->and($decoded['contents'][0]['parts'][0]['fileData']['fileUri'])->toBe('https://generativelanguage.googleapis.com/v1beta/files/legacyv1betafile');

    $unownedV1BetaContext = new PinnedLlmContext('gemini', 'gemini-other-account', 'v1beta', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'medium']);
    $unownedLegacyAsset = new ProviderFileAsset(
        key: new FileAssetKey($unownedV1BetaContext, hash('sha256', $pdfBytes), 'application/pdf'),
        uri: 'https://generativelanguage.googleapis.com/v1beta/files/legacyotheracct',
        state: 'ACTIVE',
        expiresAt: gmdate('c', time() + 86400),
    );
    $v1WithUnownedLegacy = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', thinking: ['level' => 'medium'], files: [$unownedLegacyAsset], capabilities: $v1Caps);
    expect(fn () => $genClient->compile($v1WithUnownedLegacy))
        ->toThrow(InvalidArgumentException::class, 'different provider/account/API');
});

test('GeminiInteractionsClient компилирует POST /v1/interactions с owned ACTIVE файлом, processing.page_options и декодируется через ProviderCodecs', function (): void {
    $client = new GeminiInteractionsClient;
    $pdfBytes = "%PDF-1.7\n300-page estimate\n";
    $context = new PinnedLlmContext(
        provider: 'gemini',
        account: 'gemini-primary',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'],
        thinking: ['level' => 'XHIGH'],
    );
    $caps = new ProviderCapabilities($context, 'interactions', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4 interactions');
    $fileKey = new FileAssetKey($context, hash('sha256', $pdfBytes), 'application/pdf');
    $activeFile = new ProviderFileAsset($fileKey, 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 'ACTIVE', gmdate('c', time() + 86400));

    $plan = makeGemini4Plan(
        model: 'gemini-4-hydrogen',
        apiVersion: 'v1',
        options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'],
        thinking: ['level' => 'XHIGH'],
        files: [$activeFile],
        capabilities: $caps,
    );

    $wire = $client->compilePageSlice(
        plan: $plan,
        file: $activeFile,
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

    // Round-trip compilation & decoding of a completed Interactions receipt through ProviderCodecs
    $codecs = ProviderCodecs::default();
    $codecWire = $codecs->for('gemini')->compileGeneration($plan, 'https://generativelanguage.googleapis.com');
    expect($codecWire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/interactions');

    $interactionsBody = json_encode([
        'model' => 'gemini-4-hydrogen',
        'status' => 'completed',
        'outputs' => [
            ['type' => 'thought', 'text' => 'internal reasoning'],
            ['type' => 'text', 'text' => '{"ok":true}'],
        ],
    ], JSON_THROW_ON_ERROR);
    $auth = new AuthorizedProviderOperation(
        '00000000-0000-4000-8000-000000000030',
        '00000000-0000-4000-8000-000000000031',
        1,
        'tok',
        '00000000-0000-4000-8000-000000000032',
        1,
        '00000000-0000-4000-8000-000000000033',
    );
    $call = new ProviderCall($auth, OperationPurpose::Generate, str_repeat('a', 64), str_repeat('b', 64), $context, 'USD', '00000000-0000-4000-8000-000000000034', '0.10000000', 'completed', true, '00000000-0000-4000-8000-000000000035', 'local', 'r.json', hash('sha256', $interactionsBody), 'success', new ReceiptAssessment(ReceiptOutcome::Success, null, 'gemini-assets/2:interactions_reported_usage', new ProviderUsage(100, 0, 20, 0, 0, false)));
    $receipt = new VerifiedReceipt($call, hash('sha256', $interactionsBody), 200, $interactionsBody, $call->recordedAssessment);
    $codecDecoded = $codecs->for('gemini')->decodeGeneration($receipt);
    expect($codecDecoded->finishReason)->toBe('STOP')
        ->and($codecDecoded->modelJson)->toBe('{"ok":true}')
        ->and($codecDecoded->unexpectedContent)->toBeFalse();

    $incomplete = $client->decode(json_encode([
        'status' => 'incomplete',
        'incomplete_reason' => 'max_output_tokens',
        'outputs' => [],
    ], JSON_THROW_ON_ERROR));
    expect($incomplete->finishReason)->toBe('MAX_TOKENS')
        ->and($incomplete->unexpectedContent)->toBeFalse();

    // Reject raw unverified URI / empty files / inactive / expired / unbound assets
    $emptyFilesPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'], thinking: ['level' => 'XHIGH'], files: [], capabilities: $caps);
    expect(fn () => $client->compilePageSlice($emptyFilesPlan, 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 1, 5))
        ->toThrow(OperationDenied::class, 'file_asset_unavailable');

    expect(fn () => $client->compilePageSlice($plan, 'https://generativelanguage.googleapis.com/v1/files/unverified-raw', 1, 5))
        ->toThrow(OperationDenied::class, 'file_asset_unavailable');

    $processingAsset = new ProviderFileAsset($fileKey, 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 'PROCESSING', gmdate('c', time() + 86400));
    $processingPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'], thinking: ['level' => 'XHIGH'], files: [$processingAsset], capabilities: $caps);
    expect(fn () => $client->compilePageSlice($processingPlan, $processingAsset, 1, 5))
        ->toThrow(OperationDenied::class, 'file_asset_unavailable');

    $expiredAsset = new ProviderFileAsset($fileKey, 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 'ACTIVE', gmdate('c', time() - 60));
    $expiredPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'], thinking: ['level' => 'XHIGH'], files: [$expiredAsset], capabilities: $caps);
    expect(fn () => $client->compilePageSlice($expiredPlan, $expiredAsset, 1, 5))
        ->toThrow(OperationDenied::class, 'file_asset_unavailable');

    $otherAccountContext = new PinnedLlmContext('gemini', 'gemini-other-account', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'xhigh']);
    $unboundAsset = new ProviderFileAsset(new FileAssetKey($otherAccountContext, hash('sha256', $pdfBytes), 'application/pdf'), 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 'ACTIVE', gmdate('c', time() + 86400));
    $unboundPlan = makeGemini4Plan(model: 'gemini-4-hydrogen', apiVersion: 'v1', options: ['max_output_tokens' => 65_536, 'temperature' => '0.5', 'api_surface' => 'interactions'], thinking: ['level' => 'XHIGH'], files: [$unboundAsset], capabilities: $caps);
    expect(fn () => $client->compilePageSlice($unboundPlan, $unboundAsset, 1, 5))
        ->toThrow(InvalidArgumentException::class, 'different provider/account/API');

    // Compiling Interactions without explicit context.options.api_surface='interactions' MUST be rejected
    // so recovery ALWAYS sees the exact pinned surface in persisted context options.
    $unpinnedOptionsContext = new PinnedLlmContext(
        provider: 'gemini',
        account: 'gemini-primary',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 65_536],
        thinking: ['level' => 'XHIGH'],
    );
    $unpinnedCaps = new ProviderCapabilities($unpinnedOptionsContext, 'interactions', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 4096, 52_428_800, 172800, 'gemini 4 interactions');
    $unpinnedFile = new ProviderFileAsset(new FileAssetKey($unpinnedOptionsContext, hash('sha256', $pdfBytes), 'application/pdf'), 'https://generativelanguage.googleapis.com/v1/files/pdf300pages', 'ACTIVE', gmdate('c', time() + 86400));
    $unpinnedPlan = makeGemini4Plan(
        model: 'gemini-4-hydrogen',
        apiVersion: 'v1',
        options: ['max_output_tokens' => 65_536],
        thinking: ['level' => 'XHIGH'],
        files: [$unpinnedFile],
        capabilities: $unpinnedCaps,
    );
    expect(fn () => ProviderCodecs::default()->for('gemini')->compileGeneration($unpinnedPlan, 'https://generativelanguage.googleapis.com'))
        ->toThrow(InvalidArgumentException::class, 'api_surface');

    // Invalid page range rejected
    expect(fn () => $client->compilePageSlice($plan, $activeFile, 20, 10))
        ->toThrow(InvalidArgumentException::class, 'page_options');
});
