<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Batch\DirectBatchReceiptMapper;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;

test('DirectBatchReceiptMapper корректно мапит OpenAI response и batch_expired vs fail-closed error', function (): void {
    $mapper = new DirectBatchReceiptMapper;
    $policy = new OpenAiReceiptPolicy;

    $okLine = json_decode(json_encode([
        'id' => 'batch_req_1',
        'custom_id' => 'key-1',
        'response' => [
            'status_code' => 200,
            'request_id' => 'req_123',
            'body' => [
                'id' => 'resp_1',
                'object' => 'response',
                'status' => 'completed',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ],
        ],
        'error' => null,
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

    $mappedOk = $mapper->map('openai', $okLine, 'batch_1', str_repeat('a', 64), 'file_err_1', 'key-1');
    expect($mappedOk['status'])->toBe(200)
        ->and($mappedOk['headers'])->toBe([])
        ->and($policy->assess(OperationPurpose::Generate, $mappedOk['status'], $mappedOk['body'])->outcome)->toBe(ReceiptOutcome::Success);

    $expiredLine = json_decode(json_encode([
        'id' => 'batch_req_2',
        'custom_id' => 'key-2',
        'response' => null,
        'error' => ['code' => 'batch_expired', 'message' => 'This request could not be executed before the completion window expired.'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

    $mappedExpired = $mapper->map('openai', $expiredLine, 'batch_1', str_repeat('a', 64), 'file_err_1', 'key-2');
    $expiredAssessment = $policy->assess(OperationPurpose::Generate, $mappedExpired['status'], $mappedExpired['body']);
    expect($mappedExpired['status'])->toBe(410)
        ->and($expiredAssessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($expiredAssessment->cost)->toBe('0.00000000')
        ->and($expiredAssessment->policyEvidence)->toBe('openai/1:batch_expired');

    // Без полного binding context даже batch_expired обязан fail-closed в 500 -> Unknown.
    $mappedExpiredUnbound = $mapper->map('openai', $expiredLine, 'batch_1', str_repeat('a', 64), null, 'key-2');
    expect($mappedExpiredUnbound['status'])->toBe(500)
        ->and($policy->assess(OperationPurpose::Generate, $mappedExpiredUnbound['status'], $mappedExpiredUnbound['body'])->outcome)
        ->toBe(ReceiptOutcome::Unknown);

    // Другая ошибка OpenAI без доказанного nonbillable статуса -> fail-closed 500 -> Unknown.
    $otherErrorLine = json_decode(json_encode([
        'id' => 'batch_req_3',
        'custom_id' => 'key-3',
        'response' => null,
        'error' => ['code' => 'server_error', 'message' => 'Internal error'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

    $mappedOther = $mapper->map('openai', $otherErrorLine, 'batch_1', str_repeat('a', 64), 'file_err_1', 'key-3');
    expect($mappedOther['status'])->toBe(500)
        ->and($policy->assess(OperationPurpose::Generate, $mappedOther['status'], $mappedOther['body'])->outcome)
        ->toBe(ReceiptOutcome::Unknown);
});

test('DirectBatchReceiptMapper корректно мапит Gemini response и ошибки по правилам GeminiAssetReceiptPolicy', function (): void {
    $mapper = new DirectBatchReceiptMapper;
    $policy = new GeminiAssetReceiptPolicy;

    $okEntry = json_decode(json_encode([
        'response' => [
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{"ok":true}']]]]],
            'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10, 'totalTokenCount' => 30],
        ],
        'metadata' => ['key' => 'k1'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

    $mappedOk = $mapper->map('gemini', $okEntry);
    expect($mappedOk['status'])->toBe(200)
        ->and($policy->assess(OperationPurpose::Generate, $mappedOk['status'], $mappedOk['body'])->outcome)
        ->toBe(ReceiptOutcome::Success);

    // 429 RESOURCE_EXHAUSTED -> 429 -> NonbillableRetry
    $rateLimitEntry = json_decode(json_encode([
        'error' => ['code' => 429, 'message' => 'Quota exceeded', 'status' => 'RESOURCE_EXHAUSTED'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    $mapped429 = $mapper->map('gemini', $rateLimitEntry);
    expect($mapped429['status'])->toBe(429)
        ->and($policy->assess(OperationPurpose::Generate, $mapped429['status'], $mapped429['body'])->outcome)
        ->toBe(ReceiptOutcome::NonbillableRetry);

    // 503 UNAVAILABLE -> 503 -> NonbillableRetry
    $unavailEntry = json_decode(json_encode([
        'error' => ['code' => 503, 'message' => 'Service unavailable', 'status' => 'UNAVAILABLE'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    $mapped503 = $mapper->map('gemini', $unavailEntry);
    expect($mapped503['status'])->toBe(503)
        ->and($policy->assess(OperationPurpose::Generate, $mapped503['status'], $mapped503['body'])->outcome)
        ->toBe(ReceiptOutcome::NonbillableRetry);

    // 400 INVALID_ARGUMENT / 402 FAILED_PRECONDITION -> BilledError (cost 0)
    $badReqEntry = json_decode(json_encode([
        'error' => ['code' => 400, 'message' => 'Invalid prompt', 'status' => 'INVALID_ARGUMENT'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    $mapped400 = $mapper->map('gemini', $badReqEntry);
    expect($mapped400['status'])->toBe(400)
        ->and($policy->assess(OperationPurpose::Generate, $mapped400['status'], $mapped400['body'])->outcome)
        ->toBe(ReceiptOutcome::BilledError);

    $prepay402Entry = json_decode(json_encode([
        'error' => ['code' => 402, 'message' => 'Prepay balance exhausted', 'status' => 'FAILED_PRECONDITION'],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    $mapped402 = $mapper->map('gemini', $prepay402Entry);
    expect($mapped402['status'])->toBe(402)
        ->and($policy->assess(OperationPurpose::Generate, $mapped402['status'], $mapped402['body'])->outcome)
        ->toBe(ReceiptOutcome::BilledError);

    // Неструктурированный или неоднозначный error (gRPC code 8, 500, нет status, противоречивый status) -> fail-closed 500 -> Unknown
    foreach ([
        ['code' => 8, 'message' => 'Raw gRPC code', 'status' => 'RESOURCE_EXHAUSTED'],
        ['code' => 500, 'message' => 'Internal error', 'status' => 'INTERNAL'],
        ['code' => 429, 'message' => 'Missing status'],
        ['code' => 429, 'message' => 'Contradictory status', 'status' => 'INTERNAL'],
    ] as $ambiguous) {
        $entry = json_decode(json_encode(['error' => $ambiguous], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $mapped = $mapper->map('gemini', $entry);
        expect($mapped['status'])->toBe(500)
            ->and($policy->assess(OperationPurpose::Generate, $mapped['status'], $mapped['body'])->outcome)
            ->toBe(ReceiptOutcome::Unknown);
    }
});
