<?php

declare(strict_types=1);

use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Psr\Log\LoggerInterface;

test('OpenAiReceiptPolicy различает при 429 окончательный отказ без списания и временный лимит с Retry-After', function (
    string $errorCode,
    ReceiptOutcome $expectedOutcome,
    ProviderErrorKind $expectedKind,
    bool $expectedFailFast,
): void {
    $policy = new OpenAiReceiptPolicy;
    $body = json_encode([
        'error' => [
            'message' => 'Limit reached',
            'type' => 'insufficient_quota',
            'code' => $errorCode,
        ],
    ], JSON_THROW_ON_ERROR);

    // Override type for transient rate limit case so code alone drives classification cleanly
    if ($errorCode === 'rate_limit_exceeded') {
        $body = json_encode([
            'error' => [
                'message' => 'Rate limit reached',
                'type' => 'tokens',
                'code' => 'rate_limit_exceeded',
            ],
        ], JSON_THROW_ON_ERROR);
    }

    $assessment = $policy->assessWithHeaders(OperationPurpose::Generate, 429, $body, ['Retry-After' => '45']);
    $classification = $policy->classifyHttpError(429, $body, ['Retry-After' => '45']);

    expect($assessment->outcome)->toBe($expectedOutcome)
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->usage?->unknown)->toBeFalse()
        ->and($classification->kind)->toBe($expectedKind)
        ->and($classification->shouldFailFast)->toBe($expectedFailFast);

    if ($expectedKind === ProviderErrorKind::TransientRateLimit) {
        expect($classification->retryAfterSeconds)->toBe(45)
            ->and($assessment->retryAfterSeconds)->toBe(45);
    } else {
        expect($classification->retryAfterSeconds)->toBeNull()
            ->and($assessment->retryAfterSeconds)->toBeNull();
    }
})->with([
    'credit_balance_exhausted' => ['credit_balance_exhausted', ReceiptOutcome::BilledError, ProviderErrorKind::BalanceExhausted, true],
    'insufficient_quota' => ['insufficient_quota', ReceiptOutcome::BilledError, ProviderErrorKind::BalanceExhausted, true],
    'organization_spend_limit_exceeded' => ['organization_spend_limit_exceeded', ReceiptOutcome::BilledError, ProviderErrorKind::SpendLimitExceeded, true],
    'project_spend_limit_exceeded' => ['project_spend_limit_exceeded', ReceiptOutcome::BilledError, ProviderErrorKind::SpendLimitExceeded, true],
    'api_key_spend_limit_exceeded' => ['api_key_spend_limit_exceeded', ReceiptOutcome::BilledError, ProviderErrorKind::SpendLimitExceeded, true],
    'organization_usage_limit_exceeded' => ['organization_usage_limit_exceeded', ReceiptOutcome::BilledError, ProviderErrorKind::SpendLimitExceeded, true],
    'custom *_spend_limit_exceeded' => ['workspace_spend_limit_exceeded', ReceiptOutcome::BilledError, ProviderErrorKind::SpendLimitExceeded, true],
    'transient rate_limit_exceeded' => ['rate_limit_exceeded', ReceiptOutcome::NonbillableRetry, ProviderErrorKind::TransientRateLimit, false],
]);

test('OpenAiReceiptPolicy парсит Retry-After (delta и HTTP-date), классифицирует 402 и держит 502/504 как Unknown', function (): void {
    $policy = new OpenAiReceiptPolicy;

    $now = strtotime('Tue, 08 Dec 2026 12:00:00 GMT');
    expect(ProviderErrorClassification::parseRetryAfterSeconds(['retry-after' => 'Tue, 08 Dec 2026 12:01:15 GMT'], $now))->toBe(75)
        ->and(ProviderErrorClassification::parseRetryAfterSeconds(['Retry-After' => ['12']], $now))->toBe(12);

    $payment402 = $policy->assess(OperationPurpose::Generate, 402, '{"error":{"message":"Payment required"}}');
    expect($payment402->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($payment402->cost)->toBe('0.00000000')
        ->and($policy->classifyHttpError(402, '')->kind)->toBe(ProviderErrorKind::BalanceExhausted);

    foreach ([502, 504] as $gatewayStatus) {
        $assessment = $policy->assess(OperationPurpose::Generate, $gatewayStatus, 'Bad Gateway');
        expect($assessment->outcome)->toBe(ReceiptOutcome::Unknown)
            ->and($assessment->cost)->toBeNull()
            ->and($assessment->usage?->unknown)->toBeTrue();
    }
});

test('OpenAiReceiptPolicy парсит HTTP 200 Responses API (error: null, cache_write_tokens 30m/12h, reasoning_tokens)', function (): void {
    $policy = new OpenAiReceiptPolicy;
    $body = json_encode([
        'id' => 'resp_abc123',
        'object' => 'response',
        'status' => 'completed',
        'error' => null,
        'model' => 'gpt-6.1-terra-2026-11-17',
        'output' => [
            ['type' => 'reasoning', 'id' => 'rs_1'],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]],
        ],
        'usage' => [
            'input_tokens' => 10_000,
            'input_tokens_details' => [
                'cached_tokens' => 4_000,
                'cache_write_tokens' => [
                    'ttl_30m_tokens' => 1_500,
                    'ttl_12h_tokens' => 500,
                ],
            ],
            'output_tokens' => 1_200,
            'output_tokens_details' => [
                'reasoning_tokens' => 400,
            ],
            'total_tokens' => 11_200,
        ],
    ], JSON_THROW_ON_ERROR);

    $assessment = $policy->assess(OperationPurpose::Generate, 200, $body);

    expect($assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($assessment->resolvedModelVersion)->toBe('gpt-6.1-terra-2026-11-17')
        ->and($assessment->finishReason)->toBe('STOP')
        ->and($assessment->usage?->uncachedInput)->toBe(4_000)
        ->and($assessment->usage?->cachedInput)->toBe(4_000)
        ->and($assessment->usage?->cacheWrite30m)->toBe(1_500)
        ->and($assessment->usage?->cacheWrite12h)->toBe(500)
        ->and($assessment->usage?->output)->toBe(800)
        ->and($assessment->usage?->thinking)->toBe(400)
        ->and($assessment->usage?->unknown)->toBeFalse();
});

test('Responses API сообщает сумму записи кеша отдельно от разбивки по TTL', function (int $sum, int $short, int $long, ReceiptOutcome $expected): void {
    $body = json_encode([
        'object' => 'response', 'status' => 'completed', 'model' => 'gpt-6-luna',
        'usage' => [
            'input_tokens' => 100, 'output_tokens' => 10,
            'input_tokens_details' => ['cached_tokens' => 5, 'cache_write_tokens' => $sum,
                'cache_write_tokens_details' => ['ttl_30m_tokens' => $short, 'ttl_12h_tokens' => $long]],
        ],
    ], JSON_THROW_ON_ERROR);
    $assessment = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, $body);
    expect($assessment->outcome)->toBe($expected);
    if ($expected === ReceiptOutcome::Success) {
        expect($assessment->usage?->uncachedInput)->toBe(95 - $sum)
            ->and($assessment->usage?->cacheWrite30m)->toBe($short)
            ->and($assessment->usage?->cacheWrite12h)->toBe($long);
    }
})->with([[0, 0, 0, ReceiptOutcome::Success], [9, 2, 7, ReceiptOutcome::Success], [8, 2, 7, ReceiptOutcome::Unknown]]);

test('GeminiAssetReceiptPolicy классифицирует HTTP 402 (Prepay exhaustion) с pauseBillingGroup=true и 429 PerDay/limit:0 как fail-fast', function (): void {
    $policy = new GeminiAssetReceiptPolicy;

    foreach ([
        'JSON 402' => '{"error":{"code":402,"status":"PAYMENT_REQUIRED","message":"Prepay credit balance exhausted"}}',
        'Plain gateway 402' => 'Payment Required',
    ] as $body) {
        $assessment = $policy->assess(OperationPurpose::Generate, 402, $body);
        $classification = $policy->classifyHttpError(402, $body);

        expect($assessment->outcome)->toBe(ReceiptOutcome::BilledError)
            ->and($assessment->cost)->toBe('0.00000000')
            ->and($assessment->policyEvidence)->toBe(GeminiAssetReceiptPolicy::PREPAY_402_POLICY_EVIDENCE)
            ->and($assessment->usage?->unknown)->toBeFalse()
            ->and($classification->kind)->toBe(ProviderErrorKind::BalanceExhausted)
            ->and($classification->providerCode)->toBe(GeminiAssetReceiptPolicy::PREPAY_402_CODE)
            ->and($classification->pauseBillingGroup)->toBeTrue()
            ->and($classification->shouldFailFast)->toBeTrue();
    }

    // 429 PerDay quota failure -> BilledError fail-fast
    $perDay429 = json_encode([
        'error' => [
            'code' => 429,
            'status' => 'RESOURCE_EXHAUSTED',
            'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']],
            ]],
        ],
    ], JSON_THROW_ON_ERROR);
    expect($policy->assess(OperationPurpose::Generate, 429, $perDay429)->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($policy->classifyHttpError(429, $perDay429)->kind)->toBe(ProviderErrorKind::DailyQuotaExhausted)
        ->and($policy->classifyHttpError(429, $perDay429)->shouldFailFast)->toBeTrue();

    // 429 limit: 0 -> BilledError fail-fast
    $zeroLimit429 = json_encode([
        'error' => [
            'code' => 429,
            'status' => 'RESOURCE_EXHAUSTED',
            'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                'violations' => [['quotaId' => 'GenerateContentInputTokensPerMinute', 'limit' => 0]],
            ]],
        ],
    ], JSON_THROW_ON_ERROR);
    expect($policy->assess(OperationPurpose::Generate, 429, $zeroLimit429)->outcome)->toBe(ReceiptOutcome::BilledError);

    // 502 / 504 -> Unknown (never $0 retry!)
    foreach ([502, 504] as $status) {
        expect($policy->assess(OperationPurpose::Generate, $status, 'Bad Gateway')->outcome)->toBe(ReceiptOutcome::Unknown);
    }
});

test('GeminiAssetReceiptPolicy учитывает toolUsePromptTokenCount, Interactions usage и GA /v1/files/ assetMetadata', function (): void {
    $policy = new GeminiAssetReceiptPolicy;

    // GenerateContent with toolUsePromptTokenCount and omitted thoughtsTokenCount
    $genBody = json_encode([
        'modelVersion' => 'gemini-4-hydrogen-001',
        'error' => null,
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => [
            'promptTokenCount' => 5_000,
            'toolUsePromptTokenCount' => 250,
            'cachedContentTokenCount' => 3_000,
            'candidatesTokenCount' => 400,
            'totalTokenCount' => 5_650,
        ],
    ], JSON_THROW_ON_ERROR);

    $genAssessment = $policy->assess(OperationPurpose::Generate, 200, $genBody);
    expect($genAssessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($genAssessment->usage?->uncachedInput)->toBe(2_250)
        ->and($genAssessment->usage?->cachedInput)->toBe(3_000)
        ->and($genAssessment->usage?->output)->toBe(400)
        ->and($genAssessment->usage?->thinking)->toBe(0);

    // Interactions API HTTP 200 usage
    $interactionsBody = json_encode([
        'model' => 'gemini-4-neon',
        'status' => 'completed',
        'outputs' => [['type' => 'text', 'text' => '{}']],
        'usage' => [
            'total_input_tokens' => 10_000,
            'total_cached_tokens' => 8_000,
            'total_output_tokens' => 600,
            'total_thought_tokens' => 1_400,
            'total_tokens' => 12_000,
        ],
    ], JSON_THROW_ON_ERROR);
    $interAssessment = $policy->assess(OperationPurpose::Generate, 200, $interactionsBody);
    expect($interAssessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($interAssessment->finishReason)->toBe('STOP')
        ->and($interAssessment->usage?->uncachedInput)->toBe(2_000)
        ->and($interAssessment->usage?->cachedInput)->toBe(8_000)
        ->and($interAssessment->usage?->output)->toBe(600)
        ->and($interAssessment->usage?->thinking)->toBe(1_400);

    // GA v1 file asset metadata accepted
    $context = new PinnedLlmContext('gemini', 'gemini-primary', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 65_536], ['level' => 'medium']);
    $key = new FileAssetKey($context, str_repeat('a', 64), 'application/pdf');
    $fileBody = json_encode([
        'file' => [
            'name' => 'files/gem4v1file',
            'mimeType' => 'application/pdf',
            'uri' => 'https://generativelanguage.googleapis.com/v1/files/gem4v1file',
            'state' => 'ACTIVE',
            'expirationTime' => gmdate('c', time() + 86400),
        ],
    ], JSON_THROW_ON_ERROR);
    $fileAssessment = $policy->assess(OperationPurpose::FileUpload, 200, $fileBody);
    $auth = new AuthorizedProviderOperation(
        '00000000-0000-4000-8000-000000000010',
        '00000000-0000-4000-8000-000000000011',
        1,
        'tok',
        '00000000-0000-4000-8000-000000000012',
        1,
        '00000000-0000-4000-8000-000000000013',
    );
    $call = new ProviderCall($auth, OperationPurpose::FileUpload, str_repeat('a', 64), $key->hash, $context, 'USD', '00000000-0000-4000-8000-000000000014', '0.00000000', 'completed', true, '00000000-0000-4000-8000-000000000015', 'local', 'r.json', hash('sha256', $fileBody), 'success', $fileAssessment);
    $receipt = new VerifiedReceipt($call, hash('sha256', $fileBody), 200, $fileBody, $fileAssessment);

    $meta = $policy->assetMetadata($key, $receipt);
    expect($meta->uri)->toBe('https://generativelanguage.googleapis.com/v1/files/gem4v1file')
        ->and($meta->usable())->toBeTrue();
});

test('GeminiAssetReceiptPolicy логирует warning llm.gemini_usage_mismatch при невязке totalTokenCount', function (): void {
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning')
        ->once()
        ->with('llm.gemini_usage_mismatch', Mockery::on(static fn (array $ctx): bool => ($ctx['reported_total_tokens'] ?? null) === 9999
            && ($ctx['computed_sum_tokens'] ?? null) === 1500));

    $policy = new GeminiAssetReceiptPolicy($logger);
    $mismatchBody = json_encode([
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => [
            'promptTokenCount' => 1000,
            'candidatesTokenCount' => 500,
            'totalTokenCount' => 9999,
        ],
    ], JSON_THROW_ON_ERROR);

    $assessment = $policy->assess(OperationPurpose::Generate, 200, $mismatchBody);
    expect($assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($assessment->usage?->thinking)->toBe(0);
});

test('GeminiAssetReceiptPolicy отклоняет запрещённый gemini-4-argon в ответе и сохраняет Retry-After на 429', function (): void {
    $policy = new GeminiAssetReceiptPolicy;

    $argonBody = json_encode([
        'modelVersion' => 'gemini-4-argon',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20],
    ], JSON_THROW_ON_ERROR);
    expect($policy->assess(OperationPurpose::Generate, 200, $argonBody)->outcome)->toBe(ReceiptOutcome::Unknown);

    $rateLimit429 = json_encode([
        'error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED'],
    ], JSON_THROW_ON_ERROR);
    $rateAssessment = $policy->assessWithHeaders(OperationPurpose::Generate, 429, $rateLimit429, ['Retry-After' => '30']);
    expect($rateAssessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($rateAssessment->retryAfterSeconds)->toBe(30);

    // HTTP 400 BilledError with usageMetadata preserves resolvedModelVersion for RequestRepository validation
    $argon400 = json_encode([
        'modelVersion' => 'gemini-4-argon',
        'error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Bad request'],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 0],
    ], JSON_THROW_ON_ERROR);
    $argon400Assessment = $policy->assess(OperationPurpose::Generate, 400, $argon400);
    expect($argon400Assessment->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($argon400Assessment->resolvedModelVersion)->toBe('gemini-4-argon')
        ->and($argon400Assessment->usage?->uncachedInput)->toBe(100);
});

test('OpenAiReceiptPolicy обрабатывает OperationPurpose::InputTokenCount как бесплатный Success (без Unknown)', function (): void {
    $policy = new OpenAiReceiptPolicy;
    $body = json_encode([
        'object' => 'response.input_tokens',
        'input_tokens' => 4_250,
    ], JSON_THROW_ON_ERROR);

    $assessment = $policy->assess(OperationPurpose::InputTokenCount, 200, $body);
    expect($assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->policyEvidence)->toBe('openai/2:input_token_count')
        ->and($assessment->usage?->unknown)->toBeFalse()
        ->and($assessment->usage?->uncachedInput)->toBe(0);
});
