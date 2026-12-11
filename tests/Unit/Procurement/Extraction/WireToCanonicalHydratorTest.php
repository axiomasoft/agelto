<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Extraction;

use App\Enums\Llm\ProviderErrorCode;
use App\Enums\Llm\ProviderErrorKind;
use App\Services\Llm\Providers\AgentHubReceiptPolicy;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use Tests\TestCase;

final class WireToCanonicalHydratorTest extends TestCase
{
    public function test_hydrates_compact_wire_format_into_valid_canonical_estimate(): void
    {
        $compact = json_encode([
            'e' => [[
                'o' => 1,
                'en' => 'ЛСР-01',
                'cur' => 'RUB',
                'pg' => 1,
                'ta' => '26755.84',
                'rn' => 'source_author_discrepancy',
                'pp' => [
                    'et' => 'local_estimate',
                    'fv' => 'rim_421_12col',
                    'cm' => 'resource_index',
                    'tr' => 'osno_vat_22',
                    'vr' => '22',
                    'us' => 1,
                ],
                'r' => [
                    [
                        'i' => 1,
                        't' => 'S',
                        'n' => 'Раздел 1. Демонтаж',
                        'ln' => 10,
                    ],
                    [
                        'i' => 2,
                        't' => 'P',
                        'p' => '1',
                        'c' => 'ГЭСНр53-1-1',
                        'n' => 'Разборка кирпичных стен',
                        'u' => '100 м2',
                        'q' => '1.45',
                        'cu' => '18452.30',
                        'ct' => '26755.84',
                        'ft' => '24120.50',
                        'nr' => '85',
                        'nt' => '20502.43',
                        'sr' => '50',
                        'st' => '12060.25',
                        'ln' => 14,
                        'sid' => 'Раздел 1. Демонтаж',
                        'bb' => [100, 200, 900, 240],
                        'rs' => [['M', '91.05.05-015', 'Краны 16 т', 'маш.-ч', '2.18', '1208.87']],
                        'md' => [['п.58.6', '1.15', 'price']],
                    ],
                ],
                'tt' => [[
                    'id' => 'gt1',
                    'pid' => null,
                    'l' => 'Всего по смете',
                    'k' => 'gt',
                    'v' => '26755.84',
                    'ln' => 45,
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $contract = new AttachedEstimateContract;
        $schema = AttachedEstimateContract::schema();
        $validated = $contract->validateStructure($compact, $schema);

        self::assertCount(1, $validated['estimates']);
        $est = $validated['estimates'][0];
        self::assertSame('ЛСР-01', $est['estimate_number'] ?? null);
        self::assertSame('26755.84', $est['total_amount'] ?? null);
        self::assertCount(2, $est['rows']);
        self::assertSame('section_header', $est['rows'][0]['row_type']);
        self::assertSame('page:1:line:10', $est['rows'][0]['source_location']);
        self::assertSame('item', $est['rows'][1]['row_type']);
        self::assertSame('page:1:line:14', $est['rows'][1]['source_location']);
        self::assertSame('machine', ($est['rows'][1]['resources'] ?? [])[0]['resource_type'] ?? null);
        self::assertSame('grand_total', $est['totals'][0]['kind'] ?? null);
    }

    public function test_agenthub_receipt_policy_classifies_hub_error_codes_strictly(): void
    {
        $policy = new AgentHubReceiptPolicy;

        $budget = $policy->classifyHttpError(402, json_encode(['error_code' => 'quota_budget_exceeded'], JSON_THROW_ON_ERROR));
        self::assertSame(ProviderErrorKind::BalanceExhausted, $budget->kind);
        self::assertSame(ProviderErrorCode::BillingHardLimitReached, $budget->errorCode);

        $rate = $policy->classifyHttpError(429, json_encode(['attempts' => [['error_code' => 'quota_exhausted']]], JSON_THROW_ON_ERROR), ['Retry-After' => '45']);
        self::assertSame(ProviderErrorCode::RateLimitExceeded->kind(), $rate->kind);
        self::assertSame(ProviderErrorCode::RateLimitExceeded, $rate->errorCode);
        self::assertSame(45, $rate->retryAfterSeconds);

        $auth = $policy->classifyHttpError(401, json_encode(['error' => ['code' => 'auth_required']], JSON_THROW_ON_ERROR));
        self::assertSame(ProviderErrorKind::AuthExpired, $auth->kind);
        self::assertSame(ProviderErrorCode::AuthExpired, $auth->errorCode);
    }

    public function test_doc_kit_runner_validates_compact_json_when_binary_built(): void
    {
        $runner = new DocKitRunner;
        if (! $runner->isAvailable()) {
            // In containerized test rigs where `tools/doc-kit/target` is not mounted,
            // verify graceful null return without skipping the test case.
            self::assertNull($runner->validateEstimateJson('/nonexistent.json'));

            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dockit_val_');
        self::assertIsString($tmp);
        try {
            file_put_contents($tmp, json_encode([
                'e' => [[
                    'o' => 1,
                    'ta' => '200.00',
                    'r' => [
                        ['i' => 1, 't' => 'P', 'n' => 'Позиция 1', 'q' => '2', 'cu' => '100.00', 'ct' => '200.00'],
                    ],
                    'tt' => [['id' => 't1', 'l' => 'Итого', 'k' => 'gt', 'v' => '200.00']],
                ]],
            ], JSON_THROW_ON_ERROR));

            $report = $runner->validateEstimateJson($tmp);
            self::assertIsArray($report);
            self::assertTrue($report['ok']);
            self::assertSame('compact_v3', $report['detected_format']);
            self::assertSame(1, $report['total_rows']);
        } finally {
            @unlink($tmp);
        }
    }
}
