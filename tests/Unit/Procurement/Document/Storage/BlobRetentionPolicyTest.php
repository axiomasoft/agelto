<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RetentionMode;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use Carbon\CarbonImmutable;

it('protects unfinished analyses and never evicts estimates under any policy', function (RetentionMode $mode): void {
    $policy = new BlobRetentionPolicy($mode);
    $then = CarbonImmutable::parse('2026-01-31 13:15:00Z');
    $now = $then->addMonths(3);
    expect($policy->allows(true, false, 'completed', $then, $now))->toBeTrue()
        ->and($policy->allows(true, true, 'completed', $then, $now))->toBeFalse()
        ->and($policy->allows(true, true, 'cancelled', $then, $then->addWeek()))->toBeFalse()
        ->and($policy->allows(false, true, 'cancelled', $then, $now))->toBeFalse()
        ->and($policy->allows(false, false, 'cancelled', $then, $now))->toBeFalse();
})->with(RetentionMode::cases());

it('measures a strict calendar month from a confirmed closure without overflowing February', function (string $status): void {
    $policy = new BlobRetentionPolicy(RetentionMode::AfterClosure);
    $then = CarbonImmutable::parse('2026-01-31 13:15:00Z');
    $boundary = CarbonImmutable::parse('2026-02-28 13:15:00Z');
    expect($policy->allows(true, false, $status, $then, $boundary))->toBeFalse()
        ->and($policy->allows(true, false, $status, $then, $boundary->addMicrosecond()))->toBeTrue()
        ->and($policy->allows(true, false, $status, null, $boundary))->toBeFalse()
        ->and($policy->allows(true, false, 'active', $then, $then->addYear()))->toBeFalse();
})->with(['completed', 'cancelled']);

it('can discard a finished non-estimate before the procurement closes', function (): void {
    expect((new BlobRetentionPolicy(RetentionMode::AfterProcessing))
        ->allows(true, false, 'active', null, CarbonImmutable::parse('2026-01-01Z')))->toBeTrue();
});

it('берёт только согласованные скрининги без сметных сигналов, включая V1 без нового флага', function (): void {
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $source = ['document_type' => 'protocol', 'estimate_cardinality' => 'none'];
    $row = [
        'id' => 'active', 'current' => true, 'active' => true, 'schema' => 1,
        'type' => 'protocol', 'disposition' => 'ignore', 'source' => $source,
        'projection' => ['schema_version' => 2, 'screening' => ['estimate_cardinality' => 'none'],
            'decision' => ['disposition' => 'ignore', 'reason' => 'ignore_rule', 'extraction_dispatched' => false]],
    ];
    $valid = json_encode([$row], JSON_THROW_ON_ERROR);
    expect($policy->confirmedNonEstimate('Протокол заседания.pdf', $valid))->toBeTrue()
        ->and($policy->confirmedNonEstimate('Оферта_2026.pdf', $valid))->toBeTrue()
        ->and($policy->releasesArchiveMember('prepared', true, 'Протокол', $valid))->toBeTrue()
        ->and($policy->releasesArchiveMember('prepared', false, 'Протокол', $valid))->toBeFalse()
        ->and($policy->releasesArchiveMember('prepared', true, 'ЛСР', $valid))->toBeFalse()
        ->and($policy->releasesArchiveMember('prepared', true, 'Протокол', null))->toBeFalse()
        ->and($policy->releasesArchiveMember('downloaded', true, 'Протокол', $valid))->toBeFalse()
        ->and($policy->releasesArchiveMember('unprocessable', false, 'Файл', null))->toBeFalse()
        ->and($policy->releasesArchiveMember('unprocessable', true, 'Файл', null))->toBeTrue();
    foreach (['СМЕТА_2.xlsx', 'Приложение_ЛСР02', 'Расчёт ГЭСН-2022', 'КС-2', 'Сводный сметный расчёт', 'Пакет.gsfx'] as $name) {
        expect($policy->confirmedNonEstimate($name, $valid))->toBeFalse();
    }
    foreach ([
        ['estimate_subtype' => 'lsr_bim'], ['is_estimate_candidate' => null],
        ['estimate_form_variant' => '421'], ['recommended_track' => 'track_1_native'],
        ['detected_signals' => ['ЛСР']], ['tags' => ['смета']],
        ['complexity_signals' => ['has_two_level_pricing' => true]],
        ['complexity_signals' => ['ocr_degraded' => true]],
        ['complexity_signals' => ['requires_raw_pdf_vision' => true]],
        ['screening' => ['document_type' => 'tech_spec']],
        ['decision' => ['disposition' => 'retain', 'extraction_dispatched' => false]],
    ] as $signal) {
        $other = [...$row, 'id' => 'previous', 'current' => false, 'active' => false, 'source' => [...$source, ...$signal]];
        expect($policy->confirmedNonEstimate('Протокол', json_encode([$row, $other], JSON_THROW_ON_ERROR)))->toBeFalse();
    }
    $uncertain = $row;
    $uncertain['projection']['decision']['reason'] = 'low_confidence';
    expect($policy->confirmedNonEstimate('Протокол', json_encode([$uncertain], JSON_THROW_ON_ERROR)))->toBeFalse()
        ->and($policy->confirmedNonEstimate('Протокол', json_encode([[...$row, 'schema' => 2]], JSON_THROW_ON_ERROR)))->toBeFalse();
});

test('combined отсчитывает срок только для необрабатываемых документов', function (): void {
    $policy = new BlobRetentionPolicy(RetentionMode::Combined);
    $now = CarbonImmutable::parse('2026-01-31 13:15:00Z');
    expect($policy->due('prepared', RetentionMode::AfterProcessing, 'active', null, $now, 24, $now))->toBeTrue()
        ->and($policy->due('prepared', null, 'active', null, null, 24, $now))->toBeFalse()
        ->and($policy->due('expanded', null, 'active', null, null, 24, $now))->toBeTrue()
        ->and($policy->due('downloaded', null, 'active', null, null, 24, $now))->toBeFalse()
        ->and($policy->due('unprocessable', null, 'active', null, null, 24, $now))->toBeFalse()
        ->and($policy->due('unprocessable', null, 'active', null, $now->subHours(23), 24, $now))->toBeFalse()
        ->and($policy->due('unprocessable', null, 'active', null, $now->subHours(25), 24, $now))->toBeTrue();
});
