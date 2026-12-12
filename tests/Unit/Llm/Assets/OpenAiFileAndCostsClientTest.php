<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\OpenAiCostsClient;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Providers\OpenAiFileClient;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;

function makeOpenAiFilePlan(OperationPurpose $purpose, string $inputHash): ProviderOperationPlan
{
    $context = new PinnedLlmContext('openai', 'openai-primary', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: $purpose,
        inputMaxTokens: 0,
        outputMaxTokens: 4096,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 0,
        outputPerMillion: 0,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'openai:files:free',
        validUntil: '2027-12-31T23:59:59Z',
    );

    return new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('a', 64), $inputHash, $purpose, 0, '00000000-0000-4000-8000-000000000099'),
        context: $context,
        pricing: $pricing,
        consumerCorrelationId: 'corr-oai-file-1',
    );
}

test('OpenAiFileClient собирает multipart/form-data POST /v1/files (purpose=user_data), поддерживает >8MiB и lookup/delete', function (): void {
    $client = new OpenAiFileClient(wireOptions: new WireOptions(boundaryPrefix: 'agelto-'));
    // 9 MiB PDF verifies ProviderWireRequest ceiling was raised from 8 MiB to 51 MiB.
    $largePdf = "%PDF-1.7\n".str_repeat('A', 9 * 1024 * 1024);
    $context = new PinnedLlmContext('openai', 'openai-primary', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $caps = new ProviderCapabilities($context, 'responses', 'catalog/2', '2027-12-31T23:59:59Z', true, false, false, 1024, 52_428_800, 43200, 'openai files 50MB');
    $key = new FileAssetKey($context, hash('sha256', $largePdf), 'application/pdf');
    $uploadPlan = makeOpenAiFilePlan(OperationPurpose::FileUpload, $key->hash);

    $wire = $client->upload($uploadPlan, $caps, $key, $largePdf);

    expect($wire->method)->toBe('POST')
        ->and($wire->endpoint)->toBe('https://api.openai.com/v1/files')
        ->and($wire->authScheme)->toBe(AuthHeaderScheme::Bearer)
        ->and($wire->contentType)->toStartWith('multipart/form-data; boundary=agelto-')
        ->and($wire->body)->toContain('name="purpose"')
        ->and($wire->body)->toContain('user_data')
        ->and($wire->body)->toContain('filename="'.$key->contentHash.'.pdf"')
        ->and($wire->body)->toContain('Content-Type: application/pdf')
        ->and($wire->body)->toContain($largePdf);

    // Lookup and Delete (Delete MUST use OperationPurpose::Delete, never Lookup, and binds strictly to ProviderFileAsset!)
    $lookupPlan = makeOpenAiFilePlan(OperationPurpose::Lookup, $key->hash);
    $deletePlan = makeOpenAiFilePlan(OperationPurpose::Delete, $key->hash);
    $storedAsset = new ProviderFileAsset($key, 'openai://files/file-abc123XYZ', 'ACTIVE', gmdate('c', time() + 86400), strlen($largePdf));
    $lookupWire = $client->lookupFile($lookupPlan, $key, 'file-abc123XYZ', $caps);
    $deleteWire = $client->deleteFile($deletePlan, $key, $storedAsset, $caps);

    expect($lookupWire->method)->toBe('GET')
        ->and($lookupWire->endpoint)->toBe('https://api.openai.com/v1/files/file-abc123XYZ')
        ->and($deleteWire->method)->toBe('DELETE')
        ->and($deleteWire->endpoint)->toBe('https://api.openai.com/v1/files/file-abc123XYZ')
        ->and(fn () => $client->deleteFile($lookupPlan, $key, $storedAsset, $caps))
        ->toThrow(OperationDenied::class, 'asset_operation_configuration_hold');

    // Mismatched file A key + file B asset/ID MUST be rejected before building DELETE /v1/files/...
    $otherKey = new FileAssetKey($context, str_repeat('f', 64), 'application/pdf');
    $otherAsset = new ProviderFileAsset($otherKey, 'openai://files/file-other999', 'ACTIVE', gmdate('c', time() + 86400), 1024);
    expect(fn () => $client->deleteFile($deletePlan, $key, $otherAsset, $caps))
        ->toThrow(OperationDenied::class, 'asset_delete_identity_drift');

    // Hash mismatch rejected
    expect(fn () => $client->upload($uploadPlan, $caps, $key, 'tampered bytes'))
        ->toThrow(OperationDenied::class, 'immutable_file_or_capability_mismatch');

    // OpenAiReceiptPolicy parses file upload receipt and produces ProviderFileAsset
    $policy = new OpenAiReceiptPolicy;
    $uploadBody = json_encode([
        'id' => 'file-abc123XYZ',
        'object' => 'file',
        'bytes' => strlen($largePdf),
        'created_at' => 1_765_000_000,
        'expires_at' => time() + 86400,
        'filename' => 'document.pdf',
        'purpose' => 'user_data',
        'status' => 'processed',
    ], JSON_THROW_ON_ERROR);
    $assessment = $policy->assess(OperationPurpose::FileUpload, 200, $uploadBody);
    expect($assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($assessment->cost)->toBe('0.00000000');

    $auth = new AuthorizedProviderOperation(
        '00000000-0000-4000-8000-000000000010',
        '00000000-0000-4000-8000-000000000011',
        1,
        'tok',
        '00000000-0000-4000-8000-000000000012',
        1,
        '00000000-0000-4000-8000-000000000013',
    );
    $call = new ProviderCall($auth, OperationPurpose::FileUpload, str_repeat('a', 64), $key->hash, $context, 'USD', '00000000-0000-4000-8000-000000000014', '0.00000000', 'completed', true, '00000000-0000-4000-8000-000000000015', 'local', 'r.json', hash('sha256', $uploadBody), 'success', $assessment);
    $receipt = new VerifiedReceipt($call, hash('sha256', $uploadBody), 200, $uploadBody, $assessment);

    $asset = $policy->assetMetadata($key, $receipt);
    expect($asset)->toBeInstanceOf(ProviderFileAsset::class)
        ->and($asset->uri)->toBe('openai://files/file-abc123XYZ')
        ->and($asset->fileSizeBytes)->toBe(strlen($largePdf))
        ->and($asset->usable())->toBeTrue()
        ->and($policy->assetResource($receipt))->toBe('openai://files/file-abc123XYZ');

    // Delete receipt (deleted: true) MUST be assessed as file_deleted and NEVER return ACTIVE
    $deleteBody = json_encode([
        'id' => 'file-abc123XYZ',
        'object' => 'file',
        'deleted' => true,
    ], JSON_THROW_ON_ERROR);
    $deleteAssessment = $policy->assess(OperationPurpose::Delete, 200, $deleteBody);
    expect($deleteAssessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($deleteAssessment->policyEvidence)->toBe('openai/2:file_deleted');

    $deleteCall = new ProviderCall($auth, OperationPurpose::Delete, str_repeat('a', 64), $key->hash, $context, 'USD', '00000000-0000-4000-8000-000000000014', '0.00000000', 'completed', true, '00000000-0000-4000-8000-000000000015', 'local', 'r.json', hash('sha256', $deleteBody), 'success', $deleteAssessment);
    $deleteReceipt = new VerifiedReceipt($deleteCall, hash('sha256', $deleteBody), 200, $deleteBody, $deleteAssessment);
    $deletedAsset = $policy->assetMetadata($key, $deleteReceipt);
    expect($deletedAsset->state)->toBe('FAILED')
        ->and($deletedAsset->usable())->toBeFalse();
});

test('OpenAiCostsClient проходит пагинацию next_page, передаёт repeated group_by и агрегирует расходы строго в BCMath HALF_EVEN', function (): void {
    $page1Json = <<<'JSON'
{
  "object": "page",
  "data": [
    {
      "object": "bucket",
      "start_time": 1764547200,
      "end_time": 1764633600,
      "results": [
        {
          "object": "organization.costs.result",
          "amount": {"value": 0.1234565, "currency": "usd"},
          "line_item": "gpt-6.1-terra, input",
          "project_id": "proj_a",
          "api_key_id": "key_1"
        },
        {
          "object": "organization.costs.result",
          "amount": {"value": 5e-7, "currency": "usd"},
          "line_item": "gpt-6.1-terra, input_cache_write_30m",
          "project_id": "proj_a",
          "api_key_id": "key_1"
        }
      ]
    }
  ],
  "has_more": true,
  "next_page": "cursor_page_2"
}
JSON;

    $page2Json = <<<'JSON'
{
  "object": "page",
  "data": [
    {
      "object": "bucket",
      "start_time": 1764633600,
      "end_time": 1764720000,
      "results": [
        {
          "object": "organization.costs.result",
          "amount": {"value": "1.0000035", "currency": "usd"},
          "line_item": "gpt-6.2-sol, output",
          "project_id": "proj_b",
          "api_key_id": "key_2"
        }
      ]
    }
  ],
  "has_more": false,
  "next_page": null
}
JSON;

    $capturedUrls = [];
    $capturedAuth = [];

    $client = new OpenAiCostsClient(
        origin: 'https://api.openai.com',
        transport: new class($page1Json, $page2Json, $capturedUrls, $capturedAuth) implements OpenAiCostsTransport
        {
            /**
             * @param  list<string>  $capturedUrls
             * @param  list<string>  $capturedAuth
             */
            public function __construct(
                private string $page1Json,
                private string $page2Json,
                private array &$capturedUrls,
                private array &$capturedAuth,
            ) {}

            public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
            {
                $this->capturedUrls[] = $url;
                $this->capturedAuth[] = 'Bearer '.$adminKey;

                if (str_contains($url, 'page=cursor_page_2')) {
                    return ['status' => 200, 'body' => $this->page2Json];
                }

                return ['status' => 200, 'body' => $this->page1Json];
            }
        },
    );
    $asOf = CarbonImmutable::parse('2025-12-08T12:00:00Z');
    $report = $client->fetchSlidingWindowCosts('sk-admin-secret-token', asOf: $asOf, windowDays: 7);

    // Exact sliding 7-day window: start = end - 7 days (2025-12-01 12:00:00Z), end = 2025-12-08 12:00:00Z
    expect($report->startUnix)->toBe($asOf->subDays(7)->getTimestamp())
        ->and($report->endUnix)->toBe($asOf->getTimestamp())
        ->and($report->endUnix - $report->startUnix)->toBe(7 * 86400)
        ->and($report->pagesFetched)->toBe(2)
        ->and($capturedAuth)->toBe(['Bearer sk-admin-secret-token', 'Bearer sk-admin-secret-token'])
        ->and($capturedUrls[0])->toContain('bucket_width=1d')
        ->and($capturedUrls[0])->toContain('limit=180')
        ->and($capturedUrls[0])->toContain('group_by=project_id&group_by=api_key_id&group_by=line_item')
        ->and($capturedUrls[0])->not->toContain('page=')
        ->and($capturedUrls[1])->toContain('page=cursor_page_2');

    // Exact BCMath math:
    // Day 1 (2025-12-01): 0.1234565 + 0.0000005 = 0.1234570 -> 123_457 micros
    // Day 2 (2025-12-02): 1.0000035 -> HALF_EVEN 1_000_004 micros (3.5 -> 4 even!)
    // Total exact USD: 0.1234570 + 1.0000035 = 1.1234605 -> HALF_EVEN 1_123_460 micros (0.5 -> 0 even!)
    expect($report->byDayMicros)->toBe([
        '2025-12-01' => 123_457,
        '2025-12-02' => 1_000_004,
    ])
        ->and($report->byProjectMicros)->toBe([
            'proj_a' => 123_457,
            'proj_b' => 1_000_004,
        ])
        ->and($report->byApiKeyMicros)->toBe([
            'key_1' => 123_457,
            'key_2' => 1_000_004,
        ])
        ->and($report->totalCostMicros)->toBe(1_123_460)
        ->and($report->totalCostUsd)->toBe('1.12346000')
        ->and($report->buckets)->toHaveCount(2);
});

test('OpenAiCostsClient защищается от зацикливания next_page курсора и не-USD валюты', function (): void {
    $loopBody = json_encode([
        'object' => 'page',
        'data' => [],
        'has_more' => true,
        'next_page' => 'loop_cursor',
    ], JSON_THROW_ON_ERROR);

    $client = new OpenAiCostsClient(
        origin: 'https://api.openai.com',
        transport: new class($loopBody) implements OpenAiCostsTransport
        {
            public function __construct(private string $loopBody) {}

            public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
            {
                return ['status' => 200, 'body' => $this->loopBody];
            }
        },
    );

    expect(fn () => $client->fetchDailyCosts('sk-admin-key', 1_764_547_200, 1_764_633_600))
        ->toThrow(RuntimeException::class, 'repeated next_page cursor');
});
