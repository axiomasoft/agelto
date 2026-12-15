<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\LlmModel;

function makeTerraPricingSnapshot(
    int $inputMaxTokens = 200_000,
    int $outputMaxTokens = 16_384,
    string $tierMultiplier = '1.0',
    string $regionalMultiplier = '1.0',
    string $plannedCacheTtl = 'none',
): PricingSnapshot {
    return new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: $inputMaxTokens,
        outputMaxTokens: $outputMaxTokens,
        thinkingMaxTokens: $outputMaxTokens,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 5_000_000,
        thinkingPerMillion: 5_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:gpt-6.1-terra',
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 50_000,
        schemaVersion: 2,
        cacheWrite30mPerMillion: 1_250_000,
        cacheWrite12hPerMillion: 2_500_000,
        longContextThresholdTokens: 272_000,
        longContextInputMultiplier: '2.0',
        longContextOutputMultiplier: '1.5',
        tierMultiplier: $tierMultiplier,
        regionalMultiplier: $regionalMultiplier,
        plannedCacheTtl: $plannedCacheTtl,
    );
}

function makeGemini4HydrogenSnapshot(
    int $inputMaxTokens = 800_000,
    int $outputMaxTokens = 65_536,
    int $thinkingMaxTokens = 32_768,
    string $tierMultiplier = '1.0',
): PricingSnapshot {
    return new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: $inputMaxTokens,
        outputMaxTokens: $outputMaxTokens,
        thinkingMaxTokens: $thinkingMaxTokens,
        thinkingIncludedInOutput: false,
        inputPerMillion: 1_500_000,
        outputPerMillion: 7_500_000,
        thinkingPerMillion: 7_500_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:gemini-4-hydrogen',
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 75_000,
        schemaVersion: 2,
        cacheWrite30mPerMillion: 0,
        cacheWrite12hPerMillion: 0,
        longContextThresholdTokens: null,
        longContextInputMultiplier: '1.0',
        longContextOutputMultiplier: '1.0',
        tierMultiplier: $tierMultiplier,
        regionalMultiplier: '1.0',
        plannedCacheTtl: 'none',
    );
}

test('CostMath::divideHalfEvenInt выполняет точное банковское округление PHP_ROUND_HALF_EVEN без float', function (
    string $numerator,
    string $denominator,
    int $expected,
): void {
    expect(CostMath::divideHalfEvenInt($numerator, $denominator))->toBe($expected);
})->with([
    '0 / 1M -> 0' => ['0', '1000000', 0],
    'exact tie 0.5 -> 0 (even)' => ['500000', '1000000', 0],
    'exact tie 1.5 -> 2 (even)' => ['1500000', '1000000', 2],
    'exact tie 2.5 -> 2 (even)' => ['2500000', '1000000', 2],
    'exact tie 3.5 -> 4 (even)' => ['3500000', '1000000', 4],
    'exact tie 4.5 -> 4 (even)' => ['4500000', '1000000', 4],
    'fractional tie slightly above 2.5 -> 3' => ['2500000.00000001', '1000000', 3],
    'fractional tie slightly below 2.5 -> 2' => ['2499999.99999999', '1000000', 2],
    'half even 1/2 -> 0' => ['1', '2', 0],
    'half even 3/2 -> 2' => ['3', '2', 2],
    'half even 5/2 -> 2' => ['5', '2', 2],
    'non-power-of-10 1/3 -> 0' => ['1', '3', 0],
    'non-power-of-10 2/3 -> 1' => ['2', '3', 1],
]);

test('CostMath::divideHalfEvenInt отвергает отрицательные, нулевой делитель и переполнение int64', function (): void {
    expect(fn () => CostMath::divideHalfEvenInt('-1', '1000000'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideHalfEvenInt('10', '0'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideHalfEvenInt('999999999999999999999999999999', '1'))->toThrow(OverflowException::class);
});

test('OpenAI GPT-6 считает <=272K и >272K с 2.0x input (plain+cached+w30+w12), 1.5x output и без двойного учёта reasoning', function (): void {
    $pricing = makeTerraPricingSnapshot(inputMaxTokens: 300_000, outputMaxTokens: 20_000, plannedCacheTtl: '12h');

    // Exactly at threshold 272_000 -> standard 1.0x / 1.0x (NOT long-context).
    // plain=100_000 @ $1.00 = 100_000 micros
    // cached=100_000 @ $0.05 = 5_000 micros
    // write30m=50_000 @ $1.25 = 62_500 micros
    // write12h=22_000 @ $2.50 = 55_000 micros
    // output=8_000 + thinking=2_000 = 10_000 @ $5.00 = 50_000 micros (thinkingIncludedInOutput=true, billed once!)
    // Total = 272_500 micros ($0.27250000)
    $atThreshold = new ProviderUsage(
        uncachedInput: 100_000,
        cachedInput: 100_000,
        output: 8_000,
        thinking: 2_000,
        cacheStorageTokenHours: 0,
        unknown: false,
        cacheWrite30m: 50_000,
        cacheWrite12h: 22_000,
    );
    expect(CostMath::actualCostMicros($pricing, $atThreshold))->toBe(272_500)
        ->and($pricing->calculateActualCost($atThreshold))->toBe('0.27250000')
        ->and(bccomp($pricing->calculateActualCost($atThreshold), $pricing->upperBound, 8))->toBeLessThanOrEqual(0);

    // 272_001 tokens -> triggers 2.0x on ALL input buckets AND 1.5x on output!
    // plain=100_001 @ $1.00 * 2.0 = 200_002 micros
    // cached=100_000 @ $0.05 * 2.0 = 10_000 micros
    // write30m=50_000 @ $1.25 * 2.0 = 125_000 micros
    // write12h=22_000 @ $2.50 * 2.0 = 110_000 micros
    // output(8_000 + 2_000) @ $5.00 * 1.5 = 75_000 micros
    // Total = 520_002 micros ($0.52000200)
    $overThreshold = new ProviderUsage(
        uncachedInput: 100_001,
        cachedInput: 100_000,
        output: 8_000,
        thinking: 2_000,
        cacheStorageTokenHours: 0,
        unknown: false,
        cacheWrite30m: 50_000,
        cacheWrite12h: 22_000,
    );
    expect(CostMath::actualCostMicros($pricing, $overThreshold))->toBe(520_002)
        ->and($pricing->calculateActualCost($overThreshold))->toBe('0.52000200')
        ->and(bccomp($pricing->calculateActualCost($overThreshold), $pricing->upperBound, 8))->toBeLessThanOrEqual(0);
});

test('OpenAI тиры (Batch 0.5x, Bg2h 0.7x, Bg8h 0.6x, Priority 2.0x) и Data Residency 1.1x считаются точно без float-дрейфа', function (
    string $tier,
    string $regional,
    int $expectedMicros,
): void {
    // 1_000 uncached @ 1_000_000 = 1_000_000_000 pico (1000 micros)
    // 1_000 output @ 5_000_000 = 5_000_000_000 pico (5000 micros)
    // Base = 6_000 micros; multiplied by tier * regional.
    $pricing = makeTerraPricingSnapshot(
        inputMaxTokens: 10_000,
        outputMaxTokens: 5_000,
        tierMultiplier: $tier,
        regionalMultiplier: $regional,
    );
    $usage = new ProviderUsage(1_000, 0, 1_000, 0, 0, false);

    expect(CostMath::actualCostMicros($pricing, $usage))->toBe($expectedMicros)
        ->and(bccomp($pricing->calculateActualCost($usage), $pricing->upperBound, 8))->toBeLessThanOrEqual(0);
})->with([
    'Standard + Standard' => ['1.0', '1.0', 6_000],
    'Batch 0.5x' => ['0.5', '1.0', 3_000],
    'Bg 2h 0.7x + Data Residency 1.1x (0.77x exact)' => ['0.7', '1.1', 4_620],
    'Bg 8h 0.6x + Data Residency 1.1x (0.66x exact)' => ['0.6', '1.1', 3_960],
    'Priority 2.0x + Data Residency 1.1x (2.20x exact)' => ['2.0', '1.1', 13_200],
]);

test('Gemini 4 держит плоский тариф на 800K токенах, суммирует candidates+thoughts раздельно и гарантирует settled <= upper_bound', function (): void {
    $pricing = makeGemini4HydrogenSnapshot(inputMaxTokens: 800_000, outputMaxTokens: 65_536, thinkingMaxTokens: 32_768);

    // 100_000 uncached @ $1.50 = 150_000 micros
    // 700_000 cached @ $0.075 = 52_500 micros
    // 2_000 output @ $7.50 = 15_000 micros
    // 4_000 thinking @ $7.50 = 30_000 micros (thinkingIncludedInOutput=false -> separate!)
    // Cache write / storage = $0
    // Total = 247_500 micros ($0.24750000)
    $usage = new ProviderUsage(
        uncachedInput: 100_000,
        cachedInput: 700_000,
        output: 2_000,
        thinking: 4_000,
        cacheStorageTokenHours: 0,
        unknown: false,
        cacheWrite30m: 0,
        cacheWrite12h: 0,
    );

    expect(CostMath::actualCostMicros($pricing, $usage))->toBe(247_500)
        ->and($pricing->calculateActualCost($usage))->toBe('0.24750000')
        ->and(bccomp($pricing->calculateActualCost($usage), $pricing->upperBound, 8))->toBeLessThanOrEqual(0);

    // Worst-case full-capacity request MUST still satisfy settled_amount <= upper_bound
    $maxUsage = new ProviderUsage(800_000, 0, 65_536, 32_768, 0, false);
    expect(bccomp($pricing->calculateActualCost($maxUsage), $pricing->upperBound, 8))->toBeLessThanOrEqual(0);
});

test('upperBound консервативно учитывает plannedCacheTtl (30m/12h) и порог >272K', function (): void {
    $none = makeTerraPricingSnapshot(inputMaxTokens: 300_000, outputMaxTokens: 10_000, plannedCacheTtl: 'none');
    $ttl30m = makeTerraPricingSnapshot(inputMaxTokens: 300_000, outputMaxTokens: 10_000, plannedCacheTtl: '30m');
    $ttl12h = makeTerraPricingSnapshot(inputMaxTokens: 300_000, outputMaxTokens: 10_000, plannedCacheTtl: '12h');

    // none: 300_000 * 1.0 * 2.0 + 10_000 * 5.0 * 1.5 = 600_000 + 75_000 = 675_000 micros ($0.67500000)
    // 30m:  300_000 * 1.25 * 2.0 + 75_000 = 750_000 + 75_000 = 825_000 micros ($0.82500000)
    // 12h:  300_000 * 2.50 * 2.0 + 75_000 = 1_500_000 + 75_000 = 1_575_000 micros ($1.57500000)
    expect($none->upperBound)->toBe('0.67500000')
        ->and($ttl30m->upperBound)->toBe('0.82500000')
        ->and($ttl12h->upperBound)->toBe('1.57500000');

    // Worst-case 100% 12h cache write + max output above 272K still fits inside upper_bound
    $worst12h = new ProviderUsage(0, 0, 10_000, 0, 0, false, cacheWrite30m: 0, cacheWrite12h: 300_000);
    expect($ttl12h->calculateActualCost($worst12h))->toBe('1.57500000')
        ->and(bccomp($ttl12h->calculateActualCost($worst12h), $ttl12h->upperBound, 8))->toBe(0);
});

test('PricingSnapshot и ProviderUsage полностью обратно совместимы с сохранёнными v1 JSON-снимками', function (): void {
    $legacyPricingV1Json = json_encode([
        'bound_evidence' => 'legacy:gpt-4.1-mini',
        'cache_create_charge' => 0,
        'cached_input_per_million' => 100_000,
        'currency' => 'USD',
        'fixed_charge' => 0,
        'input_max_tokens' => 128_000,
        'input_per_million' => 400_000,
        'output_max_tokens' => 16_384,
        'output_per_million' => 1_600_000,
        'purpose' => 'generate',
        'storage_per_token_hour' => 0,
        'storage_token_hours_max' => 0,
        'thinking_included_in_output' => true,
        'thinking_max_tokens' => 16_384,
        'thinking_per_million' => 1_600_000,
        'units' => 'microcurrency_per_million_tokens',
        'upper_bound' => '0.07741440',
        'valid_until' => '2027-12-31T23:59:59Z',
        'version' => 'catalog/1',
    ], JSON_THROW_ON_ERROR);

    $restoredPricing = PricingSnapshot::restore($legacyPricingV1Json);
    expect($restoredPricing->schemaVersion)->toBe(1)
        ->and($restoredPricing->longContextThresholdTokens)->toBeNull()
        ->and($restoredPricing->longContextInputMultiplier)->toBe('1.0')
        ->and($restoredPricing->longContextOutputMultiplier)->toBe('1.0')
        ->and($restoredPricing->tierMultiplier)->toBe('1.0')
        ->and($restoredPricing->regionalMultiplier)->toBe('1.0')
        ->and($restoredPricing->plannedCacheTtl)->toBe('none');

    // Legacy 6-field ProviderUsage v1 JSON restores with cacheWrite30m=0, cacheWrite12h=0
    $legacyUsageV1Json = json_encode([
        'uncached_input' => 10_000,
        'cached_input' => 5_000,
        'output' => 1_000,
        'thinking' => 500,
        'cache_storage_token_hours' => 0,
        'unknown' => false,
    ], JSON_THROW_ON_ERROR);

    $restoredUsage = ProviderUsage::restore($legacyUsageV1Json);
    expect($restoredUsage->cacheWrite30m)->toBe(0)
        ->and($restoredUsage->cacheWrite12h)->toBe(0)
        ->and($restoredPricing->calculateActualCost($restoredUsage))->toBe('0.00690000');

    // v2 roundtrip preserves all v2 fields cleanly
    $v2Pricing = makeTerraPricingSnapshot(inputMaxTokens: 300_000, tierMultiplier: '0.7', regionalMultiplier: '1.1', plannedCacheTtl: '30m');
    expect(PricingSnapshot::restore($v2Pricing->json))->toEqual($v2Pricing);

    $v2Usage = new ProviderUsage(100, 200, 300, 400, 0, false, cacheWrite30m: 500, cacheWrite12h: 600);
    expect(ProviderUsage::restore($v2Usage->json()))->toEqual($v2Usage);
});

test('PricingSnapshot::fromModel собирает v2 snapshot прямо из модели каталога LlmModel', function (): void {
    $model = new LlmModel([
        'model_key' => 'gpt-6.1-terra',
        'vendor' => 'openai',
        'long_context_threshold_tokens' => 272_000,
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'USD',
            'input_per_1m' => 1_000_000,
            'cached_input_per_1m' => 50_000,
            'cache_write_30m_per_1m' => 1_250_000,
            'cache_write_12h_per_1m' => 2_500_000,
            'output_per_1m' => 5_000_000,
            'thinking_per_1m' => 5_000_000,
            'thinking_included_in_output' => true,
            'long_context_input_multiplier' => '2.0',
            'long_context_output_multiplier' => '1.5',
        ],
    ]);

    $snapshot = PricingSnapshot::fromModel(
        model: $model,
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 100_000,
        outputMaxTokens: 16_384,
        thinkingMaxTokens: 16_384,
        boundEvidence: 'catalog:gpt-6.1-terra',
        validUntil: '2027-12-31T23:59:59Z',
        tierMultiplier: '0.6',
        plannedCacheTtl: '30m',
    );

    expect($snapshot->schemaVersion)->toBe(2)
        ->and($snapshot->cacheWrite30mPerMillion)->toBe(1_250_000)
        ->and($snapshot->cacheWrite12hPerMillion)->toBe(2_500_000)
        ->and($snapshot->longContextThresholdTokens)->toBe(272_000)
        ->and($snapshot->tierMultiplier)->toBe('0.6')
        ->and($snapshot->plannedCacheTtl)->toBe('30m');
});

test('PricingSnapshot v1 сохраняет округление вверх (0.5 microUSD -> 1 microUSD), а v2 использует HALF_EVEN (0.5 -> 0, 1.5 -> 2)', function (): void {
    $v1Json = json_encode([
        'bound_evidence' => 'legacy:v1',
        'cache_create_charge' => 0,
        'currency' => 'USD',
        'fixed_charge' => 0,
        'input_max_tokens' => 10_000,
        'input_per_million' => 500_000,
        'output_max_tokens' => 1_000,
        'output_per_million' => 0,
        'purpose' => 'generate',
        'storage_per_token_hour' => 0,
        'storage_token_hours_max' => 0,
        'thinking_included_in_output' => true,
        'thinking_max_tokens' => 0,
        'thinking_per_million' => 0,
        'units' => 'microcurrency_per_million_tokens',
        'upper_bound' => '0.00500000',
        'valid_until' => '2027-12-31T23:59:59Z',
        'version' => 'catalog/1',
    ], JSON_THROW_ON_ERROR);

    $v1 = PricingSnapshot::restore($v1Json);
    $v2 = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 10_000,
        outputMaxTokens: 1_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 500_000,
        outputPerMillion: 0,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:v2',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
    );

    // 1 token * 500_000 / 1M = 0.5 microUSD
    $halfMicroUsage = new ProviderUsage(1, 0, 0, 0, 0, false);
    // 3 tokens * 500_000 / 1M = 1.5 microUSD
    $onePointFiveMicroUsage = new ProviderUsage(3, 0, 0, 0, 0, false);
    // 5 tokens * 500_000 / 1M = 2.5 microUSD
    $twoPointFiveMicroUsage = new ProviderUsage(5, 0, 0, 0, 0, false);

    expect($v1->calculateActualCostMicros($halfMicroUsage))->toBe(1)
        ->and($v1->calculateActualCost($halfMicroUsage))->toBe('0.00000100')
        ->and($v1->calculateActualCostMicros($onePointFiveMicroUsage))->toBe(2)
        ->and($v1->calculateActualCostMicros($twoPointFiveMicroUsage))->toBe(3)
        ->and($v2->calculateActualCostMicros($halfMicroUsage))->toBe(0)
        ->and($v2->calculateActualCost($halfMicroUsage))->toBe('0.00000000')
        ->and($v2->calculateActualCostMicros($onePointFiveMicroUsage))->toBe(2)
        ->and($v2->calculateActualCostMicros($twoPointFiveMicroUsage))->toBe(2);
});

test('ProviderUsage round-trip с нулевыми cache-write счётчиками строго согласован с schema_version', function (): void {
    $zeroCacheWrite = new ProviderUsage(100, 50, 20, 10, 0, false);
    $zeroJson = $zeroCacheWrite->json();

    expect(ProviderUsage::schemaVersionForJson($zeroJson))->toBe(1)
        ->and(ProviderUsage::restore($zeroJson))->toEqual($zeroCacheWrite);

    $withCacheWrite = new ProviderUsage(100, 50, 20, 10, 0, false, cacheWrite30m: 25);
    $v2Json = $withCacheWrite->json();

    expect(ProviderUsage::schemaVersionForJson($v2Json))->toBe(2)
        ->and(ProviderUsage::restore($v2Json))->toEqual($withCacheWrite);
});

test('CostMath отклоняет 30m/12h plannedCacheTtl при отсутствии cache_write_*_per_1m ставки (без fallback к input rate)', function (): void {
    expect(fn () => new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 100_000,
        outputMaxTokens: 4_096,
        thinkingMaxTokens: 4_096,
        thinkingIncludedInOutput: true,
        inputPerMillion: 100_000,
        outputPerMillion: 500_000,
        thinkingPerMillion: 500_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'missing:12h',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        cacheWrite30mPerMillion: 125_000,
        cacheWrite12hPerMillion: null,
        plannedCacheTtl: '12h',
    ))->toThrow(InvalidArgumentException::class, 'cache_write_12h_per_million');

    expect(fn () => new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 100_000,
        outputMaxTokens: 4_096,
        thinkingMaxTokens: 4_096,
        thinkingIncludedInOutput: true,
        inputPerMillion: 100_000,
        outputPerMillion: 500_000,
        thinkingPerMillion: 500_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'missing:30m',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        cacheWrite30mPerMillion: null,
        cacheWrite12hPerMillion: 250_000,
        plannedCacheTtl: '30m',
    ))->toThrow(InvalidArgumentException::class, 'cache_write_30m_per_million');

    $noneSnapshot = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 100_000,
        outputMaxTokens: 4_096,
        thinkingMaxTokens: 4_096,
        thinkingIncludedInOutput: true,
        inputPerMillion: 100_000,
        outputPerMillion: 500_000,
        thinkingPerMillion: 500_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'none:only',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        plannedCacheTtl: 'none',
    );
    expect(fn () => CostMath::upperBoundMicros($noneSnapshot, '12h'))
        ->toThrow(InvalidArgumentException::class, 'cache_write_12h_per_million');
});

test('PricingSnapshot отклоняет v2-поля при schema_version === 1 и гарантирует идентичную стоимость memory vs restore', function (): void {
    foreach ([
        'long_context_threshold_tokens' => ['longContextThresholdTokens' => 272_000],
        'long_context_input_multiplier' => ['longContextInputMultiplier' => '2.0'],
        'long_context_output_multiplier' => ['longContextOutputMultiplier' => '1.5'],
        'cache_write_30m_per_million' => ['cacheWrite30mPerMillion' => 125_000],
        'cache_write_12h_per_million' => ['cacheWrite12hPerMillion' => 250_000],
        'tier_multiplier' => ['tierMultiplier' => '0.5'],
        'regional_multiplier' => ['regionalMultiplier' => '1.1'],
        'planned_cache_ttl' => ['plannedCacheTtl' => '30m', 'cacheWrite30mPerMillion' => 125_000],
    ] as $overrides) {
        $args = [
            'currency' => 'USD',
            'version' => 'catalog/1',
            'purpose' => OperationPurpose::Generate,
            'inputMaxTokens' => 300_000,
            'outputMaxTokens' => 4_096,
            'thinkingMaxTokens' => 4_096,
            'thinkingIncludedInOutput' => true,
            'inputPerMillion' => 1_000_000,
            'outputPerMillion' => 5_000_000,
            'thinkingPerMillion' => 5_000_000,
            'fixedCharge' => 0,
            'cacheCreateCharge' => 0,
            'storageTokenHoursMax' => 0,
            'storagePerTokenHour' => 0,
            'boundEvidence' => 'v1-guard',
            'validUntil' => '2027-12-31T23:59:59Z',
            'schemaVersion' => 1,
            ...$overrides,
        ];
        expect(fn () => new PricingSnapshot(...$args))
            ->toThrow(InvalidArgumentException::class, 'schema_version === 1');
    }

    $memory = makeTerraPricingSnapshot(inputMaxTokens: 350_000, tierMultiplier: '0.7', regionalMultiplier: '1.1', plannedCacheTtl: '12h');
    $restored = PricingSnapshot::restore($memory->json);
    $usage = new ProviderUsage(280_000, 10_000, 2_000, 500, 0, false, cacheWrite30m: 5_000, cacheWrite12h: 10_000);

    expect($restored->calculateActualCostMicros($usage))->toBe($memory->calculateActualCostMicros($usage))
        ->and($restored->calculateActualCost($usage))->toBe($memory->calculateActualCost($usage))
        ->and($restored->upperBound)->toBe($memory->upperBound);
});

test('CostMath::divideCeilStr, usdStringToMicros, exactAdd и границы int64 проверяются точно', function (): void {
    // divideCeilStr: точное деление (без .0!), округление вверх с разными десятичными масштабами
    expect(CostMath::divideCeilStr('4', '2'))->toBe('2')
        ->and(CostMath::divideCeilStr('3', '2'))->toBe('2')
        ->and(CostMath::divideCeilStr('0', '1'))->toBe('0')
        ->and(CostMath::divideCeilStr('1.25', '0.5'))->toBe('3')
        ->and(CostMath::divideCeilStr('1.5', '0.25'))->toBe('6')
        ->and(CostMath::divideCeilStr('1.51', '0.25'))->toBe('7')
        ->and(CostMath::divideCeilStr('1', '0.001'))->toBe('1000');

    expect(fn () => CostMath::divideCeilStr('-1', '1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideCeilStr('abc', '1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideCeilStr('1', '0'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideCeilStr('1', '-1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideCeilStr('1', '1e2'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideHalfEvenInt('1', '-1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideHalfEvenInt('1', '1e2'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::divideHalfEvenInt('1', '0.000'))->toThrow(InvalidArgumentException::class);

    // Дробный знаменатель и проверка минимальной положительной десятичной дроби
    expect(CostMath::divideHalfEvenInt('1', '0.001'))->toBe(1_000)
        ->and(CostMath::divideHalfEvenInt('0.25', '0.5'))->toBe(0)
        ->and(CostMath::divideHalfEvenInt('0.75', '0.5'))->toBe(2);

    // Граница PHP_INT_MAX vs PHP_INT_MAX + 1 в toIntChecked
    $maxIntStr = (string) PHP_INT_MAX;
    $overMaxIntStr = bcadd($maxIntStr, '1', 0);
    expect(CostMath::divideHalfEvenInt($maxIntStr, '1'))->toBe(PHP_INT_MAX)
        ->and(fn () => CostMath::divideHalfEvenInt($overMaxIntStr, '1'))->toThrow(OverflowException::class);

    // usdStringToMicros
    expect(CostMath::usdStringToMicros('0'))->toBe(0)
        ->and(CostMath::usdStringToMicros('0.0000005'))->toBe(0)
        ->and(CostMath::usdStringToMicros('0.0000015'))->toBe(2)
        ->and(CostMath::usdStringToMicros('0.0000025'))->toBe(2)
        ->and(CostMath::usdStringToMicros('1.2345678'))->toBe(1_234_568)
        ->and(fn () => CostMath::usdStringToMicros('-0.01'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CostMath::usdStringToMicros('invalid'))->toThrow(InvalidArgumentException::class);
});

test('CostMath учитывает fixedCharge, cacheCreateCharge, storage, разный thinking rate, null/дорогой cachedInput и разный масштаб множителей', function (): void {
    // 1. fixedCharge > 0, cacheCreateCharge > 0, storagePerTokenHour > 0, cacheStorageTokenHours > 0,
    //    thinkingPerMillion !== outputPerMillion, cachedInputPerMillion === null, разный scale в exactAdd (1.25 vs 1.5)
    $snapshot = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000,
        outputMaxTokens: 1_000,
        thinkingMaxTokens: 500,
        thinkingIncludedInOutput: false,
        inputPerMillion: 1_000,
        outputPerMillion: 2_000,
        thinkingPerMillion: 4_000,
        fixedCharge: 100,
        cacheCreateCharge: 200,
        storageTokenHoursMax: 10,
        storagePerTokenHour: 5,
        boundEvidence: 'fixed-and-storage',
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: null,
        schemaVersion: 2,
        longContextThresholdTokens: 500,
        longContextInputMultiplier: '1.25',
        longContextOutputMultiplier: '1.5',
    );
    // upperBoundMicros: inputMax=1000 > 500 -> inPico=1000*1000*1.25=1_250_000; outPico=(1000*2000 + 500*4000)*1.5=6_000_000
    // totalPico=7_250_000 -> ceil(/1e6)=8 + fixed(100+200) + storage(10*5=50) = 358 micros
    expect($snapshot->upperBound)->toBe('0.00035800')
        ->and(CostMath::upperBoundMicros($snapshot))->toBe('358');

    // Fractional scale difference in exactAdd: input=1*1*1.25=1.25, out=1*1*1.5=1.5 -> 2.75? Using 1_000_000 tokens -> exact fractional pico!
    $scaleSnap = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000,
        outputMaxTokens: 1_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1,
        outputPerMillion: 1,
        thinkingPerMillion: 1,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'scale-diff',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        longContextThresholdTokens: 1,
        longContextInputMultiplier: '1.25',
        longContextOutputMultiplier: '1.5',
    );
    // inPico = 2 * 1 * 1.25 = 2.50; outPico = 1 * 1 * 1.5 = 1.5; exactAdd = 4.00; if min scale used: would still work, so use 3 tokens:
    // 3 * 1 * 1.25 = 3.75 (scale 2), 1 * 1 * 1.5 = 1.5 (scale 1), * 1_000_000? Use 1_000_000 inputPerMillion? Wait: 100_000 * 1 = 100_000 * 1.25 = 125_000 (0 decimals!).
    // To preserve 2 decimal places in pico, use 1 token * 1 * 1.25 = 1.25 pico, 1 token * 1 * 1.5 = 1.5 pico? Divide by 1e6 -> need ~1e6 pico!
    // Use 400_001 tokens @ rate=1 * 1.25 = 500_001.25 pico, and 1 token @ rate=1 * 1.5 = 1.5 pico? Total = 500_002.75 -> /1e6 = 0.50000275 -> rounds to 1 vs 499_999 * 1 * 1.25 = 624_998.75?
    // Even simpler: 399_999 * 1 * 1.25 = 499_998.75, + 1 * 1 * 1.5 = 500_000.25 -> /1e6 = 0.50000025 -> HALF_EVEN rounds UP to 1!
    // Whereas if min(2, 1) truncated 499_998.75 to 499_998.7: 499_998.7 + 1.5 = 500_000.2 -> still > 500_000; try 399_999 * 1 * 1.25 = 499_998.75 + 1 * 1 * 1.2?
    // With 399_999 * 1.25 = 499_998.75 and out = 1 * 1.2 = 1.20 -> sum = 499_999.95 (< 0.5 -> 0), wait:
    // Use 399_999 * 1.25 = 499_998.75 + 1 * 1.26? No, scale 1 vs scale 2:
    // 399_998 * 1 * 1.25 (wait 399_999 * 1.25 = 499_998.75) + 2 * 1 * 1.5? No, 399_998 * 1.25 = 499_997.50 -> try rate 3:
    // 399_999 * 1 * 1.25 = 499_998.75, out = 1 * 1 * 1.3 (rate 1, mult 1.3) = 1.3 -> sum = 500_000.05 -> 1; if truncated 499_998.7 + 1.3 = 500_000.0 (EXACT TIE -> rounds to 0!!).
    $scaleSnapExact = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 500_000,
        outputMaxTokens: 500_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1,
        outputPerMillion: 1,
        thinkingPerMillion: 1,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'scale-diff-exact',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        longContextThresholdTokens: 1,
        longContextInputMultiplier: '1.25',
        longContextOutputMultiplier: '1.3',
    );
    // 399_999 * 1 * 1.25 = 499_998.75; 1 * 1 * 1.3 = 1.3; exact sum = 500_000.05 -> /1e6 = 0.50000005 -> 1!
    // If min(2,1)=1 truncated .75 to .7: 499_998.7 + 1.3 = 500_000.0 -> 0.5 -> HALF_EVEN -> 0!
    expect(CostMath::actualCostMicros($scaleSnapExact, new ProviderUsage(399_999, 0, 1, 0, 0, false)))->toBe(1);
    // Symmetric: input mult 1.3 (scale 1), output mult 1.25 (scale 2)
    $scaleSnapSym = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 500_000,
        outputMaxTokens: 500_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1,
        outputPerMillion: 1,
        thinkingPerMillion: 1,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'scale-diff-sym',
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 0,
        schemaVersion: 2,
        longContextThresholdTokens: 1,
        longContextInputMultiplier: '1.3',
        longContextOutputMultiplier: '1.25',
    );
    expect(CostMath::actualCostMicros($scaleSnapSym, new ProviderUsage(1, 1, 399_999, 0, 0, false)))->toBe(1);

    // actualCostMicros with fixedCharge, cacheCreateCharge, storage, separate thinking rate, null cached rate
    $actualUsage = new ProviderUsage(uncachedInput: 400, cachedInput: 200, output: 100, thinking: 50, cacheStorageTokenHours: 3, unknown: false);
    // totalInput = 600 > 500 -> longInMult=1.25, longOutMult=1.5
    // inPico = (400*1000 + 200*1000) * 1.25 = 750_000; outPico = (100*2000 + 50*4000) * 1.5 = 600_000
    // tokensPico = 1_350_000 -> /1e6 = 1.35 -> HALF_EVEN = 1; + fixed(100+200) + storage(3*5=15) = 316
    expect(CostMath::actualCostMicros($snapshot, $actualUsage))->toBe(316);

    // upperBoundMicros:
    // a) longContextThresholdTokens === null with non-1.0 multipliers MUST NOT multiply
    $nullThreshold = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000,
        outputMaxTokens: 1_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 1_000_000,
        thinkingPerMillion: 1_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'null-threshold',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        longContextThresholdTokens: null,
        longContextInputMultiplier: '2.0',
        longContextOutputMultiplier: '1.5',
    );
    expect($nullThreshold->upperBound)->toBe('0.00200000');

    // b) inputMaxTokens === longContextThresholdTokens MUST NOT trigger long-context multiplier (> not >=)
    $atThresholdBound = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 272_000,
        outputMaxTokens: 1_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 1_000_000,
        thinkingPerMillion: 1_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'at-threshold',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        longContextThresholdTokens: 272_000,
        longContextInputMultiplier: '2.0',
        longContextOutputMultiplier: '1.5',
    );
    expect($atThresholdBound->upperBound)->toBe('0.27300000');

    // c) cachedInputPerMillion > inputPerMillion dominates worstInputRate
    $expensiveCache = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000_000,
        outputMaxTokens: 0,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 100,
        outputPerMillion: 0,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'expensive-cached',
        validUntil: '2027-12-31T23:59:59Z',
        cachedInputPerMillion: 300,
        schemaVersion: 2,
    );
    expect($expensiveCache->upperBound)->toBe('0.00030000');

    // d) plannedCacheTtl = '12h' when cacheWrite30mPerMillion > cacheWrite12hPerMillion
    $higher30m = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000_000,
        outputMaxTokens: 0,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 100,
        outputPerMillion: 0,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: '30m-higher-than-12h',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        cacheWrite30mPerMillion: 500,
        cacheWrite12hPerMillion: 200,
        plannedCacheTtl: '12h',
    );
    expect($higher30m->upperBound)->toBe('0.00050000');

    // e) zero rates with 12h/30m plannedCacheTtl and null cacheWrite30mPerMillion (tests ?? 0 fallback boundary)
    $zeroRates = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1_000_000,
        outputMaxTokens: 0,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 0,
        outputPerMillion: 0,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'zero-12h',
        validUntil: '2027-12-31T23:59:59Z',
        schemaVersion: 2,
        cacheWrite30mPerMillion: null,
        cacheWrite12hPerMillion: 0,
        plannedCacheTtl: '12h',
    );
    expect($zeroRates->upperBound)->toBe('0.00000000')
        ->and(CostMath::upperBoundMicros($zeroRates))->toBe('0');
});

test('PricingSnapshot валидирует каждое поле конструктора, границы, сериализацию JSON и fromModel', function (): void {
    $baseArgs = static fn (array $overrides = []): array => [
        'currency' => 'USD',
        'version' => 'catalog/2',
        'purpose' => OperationPurpose::Generate,
        'inputMaxTokens' => 1_000,
        'outputMaxTokens' => 500,
        'thinkingMaxTokens' => 500,
        'thinkingIncludedInOutput' => true,
        'inputPerMillion' => 1_000,
        'outputPerMillion' => 2_000,
        'thinkingPerMillion' => 2_000,
        'fixedCharge' => 0,
        'cacheCreateCharge' => 0,
        'storageTokenHoursMax' => 0,
        'storagePerTokenHour' => 0,
        'boundEvidence' => 'evidence:test',
        'validUntil' => '2027-12-31T23:59:59Z',
        'cachedInputPerMillion' => null,
        'schemaVersion' => 2,
        'cacheWrite30mPerMillion' => null,
        'cacheWrite12hPerMillion' => null,
        'longContextThresholdTokens' => null,
        'longContextInputMultiplier' => null,
        'longContextOutputMultiplier' => null,
        'serviceTier' => null,
        'tierMultiplier' => null,
        'regionalMultiplier' => null,
        'plannedCacheTtl' => null,
        ...$overrides,
    ];

    // Базовые обязательные проверки заголовка
    foreach ([
        ['currency' => 'US'],
        ['currency' => 'usd'],
        ['version' => ''],
        ['boundEvidence' => ''],
        ['validUntil' => 'not-a-valid-date'],
        ['schemaVersion' => 0],
        ['schemaVersion' => 3],
        ['plannedCacheTtl' => '24h'],
    ] as $bad) {
        expect(fn () => new PricingSnapshot(...$baseArgs($bad)))->toThrow(InvalidArgumentException::class);
    }

    // Границы каждого из 13 bounded-полей (< 0 и > 1_000_000_000_000) + успешный ноль/максимум при нулевых ставках
    $boundedFields = [
        'inputMaxTokens',
        'outputMaxTokens',
        'thinkingMaxTokens',
        'inputPerMillion',
        'outputPerMillion',
        'thinkingPerMillion',
        'fixedCharge',
        'cacheCreateCharge',
        'storageTokenHoursMax',
        'storagePerTokenHour',
        'cachedInputPerMillion',
        'cacheWrite30mPerMillion',
        'cacheWrite12hPerMillion',
    ];
    foreach ($boundedFields as $field) {
        expect(fn () => new PricingSnapshot(...$baseArgs([$field => -1])))->toThrow(InvalidArgumentException::class, 'Unbounded pricing.')
            ->and(fn () => new PricingSnapshot(...$baseArgs([$field => 1_000_000_000_001])))->toThrow(InvalidArgumentException::class, 'Unbounded pricing.');

        $maxSnap = new PricingSnapshot(...$baseArgs([
            'inputMaxTokens' => 0,
            'outputMaxTokens' => 0,
            'thinkingMaxTokens' => 0,
            'inputPerMillion' => 0,
            'outputPerMillion' => 0,
            'thinkingPerMillion' => 0,
            'storageTokenHoursMax' => 0,
            'storagePerTokenHour' => 0,
            $field => 1_000_000_000_000,
        ]));
        expect($maxSnap)->toBeInstanceOf(PricingSnapshot::class);
    }

    // Границы longContextThresholdTokens: [1 .. 1_000_000_000_000]
    expect(fn () => new PricingSnapshot(...$baseArgs(['longContextThresholdTokens' => 0])))->toThrow(InvalidArgumentException::class, 'Unbounded pricing.')
        ->and(fn () => new PricingSnapshot(...$baseArgs(['longContextThresholdTokens' => 1_000_000_000_001])))->toThrow(InvalidArgumentException::class, 'Unbounded pricing.')
        ->and((new PricingSnapshot(...$baseArgs(['longContextThresholdTokens' => 1])))->longContextThresholdTokens)->toBe(1)
        ->and((new PricingSnapshot(...$baseArgs(['longContextThresholdTokens' => 1_000_000_000_000])))->longContextThresholdTokens)->toBe(1_000_000_000_000);

    // Границы serviceTier: непустая строка <= 32 байт; попадает в JSON и restore()
    expect(fn () => new PricingSnapshot(...$baseArgs(['serviceTier' => ''])))->toThrow(InvalidArgumentException::class, 'Invalid service tier.')
        ->and(fn () => new PricingSnapshot(...$baseArgs(['serviceTier' => str_repeat('a', 33)])))->toThrow(InvalidArgumentException::class, 'Invalid service tier.');
    $tierSnap = new PricingSnapshot(...$baseArgs(['serviceTier' => str_repeat('a', 32)]));
    $tierDecoded = json_decode($tierSnap->json, true, flags: JSON_THROW_ON_ERROR);
    expect($tierDecoded['service_tier'] ?? null)->toBe(str_repeat('a', 32))
        ->and(PricingSnapshot::restore($tierSnap->json)->serviceTier)->toBe(str_repeat('a', 32))
        ->and($tierDecoded['units'] ?? null)->toBe('microcurrency_per_million_tokens')
        ->and($tierDecoded['upper_bound'] ?? null)->toBe($tierSnap->upperBound);

    $nullTierDecoded = json_decode((new PricingSnapshot(...$baseArgs(['serviceTier' => null])))->json, true, flags: JSON_THROW_ON_ERROR);
    expect($nullTierDecoded)->not->toHaveKey('service_tier');

    // v1 JSON не должен содержать schema_version
    $v1Snap = new PricingSnapshot(...$baseArgs(['schemaVersion' => 1]));
    expect(json_decode($v1Snap->json, true, flags: JSON_THROW_ON_ERROR))->not->toHaveKey('schema_version');

    // schemaVersion === 1 отвергает даже 6-й знак отличия от 1.0 (точность bccomp(..., 6))
    foreach (['longContextInputMultiplier', 'longContextOutputMultiplier', 'tierMultiplier', 'regionalMultiplier'] as $multField) {
        expect(fn () => new PricingSnapshot(...$baseArgs(['schemaVersion' => 1, $multField => '1.000001'])))
            ->toThrow(InvalidArgumentException::class, 'schema_version === 1');
    }

    // Валидация validatedMultiplier: формат, 0, >100, допустимые границы 0.000001 и 100
    foreach (['0', '0.000000', '100.000001', '1e1', '+1.0', '01.0', '1.', '1.1234567', 'abc'] as $badMult) {
        expect(fn () => new PricingSnapshot(...$baseArgs(['tierMultiplier' => $badMult])))
            ->toThrow(InvalidArgumentException::class, 'Invalid pricing multiplier field: tier_multiplier');
    }
    expect((new PricingSnapshot(...$baseArgs(['tierMultiplier' => '0.000001'])))->tierMultiplier)->toBe('0.000001')
        ->and((new PricingSnapshot(...$baseArgs(['tierMultiplier' => '100'])))->tierMultiplier)->toBe('100');

    // Потолок upperBoundMicros: 1000000000000000 допускается, 1000000000000001 отвергается
    $atCap = new PricingSnapshot(...$baseArgs([
        'inputMaxTokens' => 1_000_000_000_000,
        'outputMaxTokens' => 0,
        'thinkingMaxTokens' => 0,
        'inputPerMillion' => 1_000_000_000,
        'outputPerMillion' => 0,
        'thinkingPerMillion' => 0,
    ]));
    expect($atCap->upperBound)->toBe('1000000000.00000000');

    expect(fn () => new PricingSnapshot(...$baseArgs([
        'inputMaxTokens' => 1_000_000_000_000,
        'outputMaxTokens' => 0,
        'thinkingMaxTokens' => 0,
        'inputPerMillion' => 1_000_000_000,
        'outputPerMillion' => 0,
        'thinkingPerMillion' => 0,
        'fixedCharge' => 1,
    ])))->toThrow(InvalidArgumentException::class, 'Unbounded pricing.');

    // fromModel: явная валюта vs fallback 'USD' и нулевые fixed/cacheCreate/storage поля
    $eurModel = new LlmModel([
        'model_key' => 'm-eur',
        'vendor' => 'openai',
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'EUR',
            'input_per_1m' => 1_000,
            'output_per_1m' => 2_000,
            'thinking_per_1m' => 2_000,
            'thinking_included_in_output' => true,
        ],
    ]);
    $eurSnap = PricingSnapshot::fromModel($eurModel, OperationPurpose::Generate, 100, 50, 50, 'ev:eur', '2027-12-31T23:59:59Z');
    expect($eurSnap->currency)->toBe('EUR')
        ->and($eurSnap->fixedCharge)->toBe(0)
        ->and($eurSnap->cacheCreateCharge)->toBe(0)
        ->and($eurSnap->storageTokenHoursMax)->toBe(0)
        ->and($eurSnap->storagePerTokenHour)->toBe(0);

    $fallbackModel = new LlmModel([
        'model_key' => 'm-default',
        'vendor' => 'openai',
        'pricing' => [
            'schema_version' => 2,
            'currency' => 123,
            'input_per_1m' => 1_000,
            'output_per_1m' => 2_000,
            'thinking_per_1m' => 2_000,
            'thinking_included_in_output' => true,
        ],
    ]);
    expect(PricingSnapshot::fromModel($fallbackModel, OperationPurpose::Generate, 100, 50, 50, 'ev:def', '2027-12-31T23:59:59Z')->currency)->toBe('USD');
});
