<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use ControLlm\Application\Schema\CanonicalJson;

test('#600 четыре раздела и итог без позиций отклоняются даже без ожидаемого количества', function (): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'ta' => '16436442.21',
        'pp' => ['et' => 'local_estimate'],
        'r' => array_map(static fn (int $i): array => ['t' => 'section_header', 'n' => "Раздел {$i}"], range(1, 4)),
    ]]]);
    $estimate = $contract->validateStructure($raw, $contract::schema())['estimates'][0];
    $result = $contract->verifyEstimate($estimate);

    expect($result->status)->toBe(EstimateValidationStatus::Invalid)
        ->and($result->hasCode('no_item_rows'))->toBeTrue()
        ->and(fn () => $contract->validateStructure($raw, $contract::schema(), requireNonEmptyRows: true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $contract->validate($raw, $contract::schema()))->toThrow(InvalidArgumentException::class);
});

test('#599 ведомость без цен с двумя позициями из 129 не проходит проверку', function (): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'pp' => ['et' => 'vor', 're' => 129],
        'r' => [['n' => 'Демонтаж', 'q' => '3'], ['n' => 'Монтаж', 'q' => '4']],
    ]]]);
    $estimate = $contract->validateStructure($raw, $contract::schema())['estimates'][0];
    $result = $contract->verifyEstimate($estimate);
    $failure = $result->diagnosticsByCode('completeness_mismatch')[0];

    expect($result->status)->toBe(EstimateValidationStatus::Invalid)
        ->and((new ReaskPolicy)->decide($result, new ReaskBudgetContext(1, null, null))->terminalStatus)->toBe(EstimateValidationStatus::Invalid)
        ->and($failure->expected)->toBe('129')
        ->and($failure->actual)->toBe('2')
        ->and($result->hasCode('missing_prices'))->toBeFalse();
});

test('#602 независимый манифест выявляет две позиции из 118 вопреки паспорту модели', function (): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'pp' => ['et' => 'local_estimate', 're' => 2],
        'sh' => 'ЛСР',
        'ta' => '52756334.52',
        'r' => [['n' => 'Земляные работы', 'ct' => '3000000.00'], ['n' => 'Перевозка', 'ct' => '316693.88']],
    ]]]);
    $payload = $contract->validateStructure($raw, $contract::schema());
    $checked = $contract::withSourceRowCounts($payload, ['workbook_manifest' => ['candidate_row_candidates' => [
        'total_candidate_rows' => 118,
        'sheets' => [['sheet' => 'ЛСР', 'candidate_rows' => 118]],
    ]]]);
    $result = $contract->verifyEstimate($checked['estimates'][0]);

    expect($result->status)->toBe(EstimateValidationStatus::Invalid)
        ->and($result->diagnosticsByCode('completeness_mismatch')[0]->expected)->toBe('118')
        ->and($result->diagnosticsByCode('cost_coverage_shortfall')[0]->delta)->toBe('49439640.64');
});

test('порог потери стоимости работает без манифеста при наличии строки НДС', function (string $sum, bool $shortfall): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'ta' => '122.00',
        'r' => [['n' => 'Работы', 'ct' => $sum]],
        'tt' => [['k' => 'vat', 'l' => 'НДС 22%', 'v' => '22.00']],
    ]]]);
    $estimate = $contract->validateStructure($raw, $contract::schema())['estimates'][0];
    $result = $contract->verifyEstimate($estimate);

    expect($result->hasCode('cost_coverage_shortfall'))->toBe($shortfall);
    if ($shortfall) {
        expect($result->status)->toBe(EstimateValidationStatus::Suspicious);
    }
})->with([['84.99', true], ['85.00', false], ['100.00', false]]);

test('манифест выявляет потерю позиций при совпадении денежного итога', function (): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'ta' => '100.00',
        'r' => [['n' => 'Работы', 'ct' => '100.00']],
    ]]]);
    $payload = $contract->validateStructure($raw, $contract::schema());
    $checked = $contract::withSourceRowCounts($payload, ['workbook_manifest' => ['candidate_row_candidates' => ['total_candidate_rows' => 118]]]);
    $result = $contract->verifyEstimate($checked['estimates'][0]);

    expect($result->status)->toBe(EstimateValidationStatus::Invalid)
        ->and($result->hasCode('cost_coverage_shortfall'))->toBeFalse()
        ->and($result->diagnosticsByCode('completeness_mismatch')[0]->expected)->toBe('118');
});

test('для нескольких смет кандидаты считаются по листу и диапазону каждой сметы', function (): void {
    $contract = new AttachedEstimateContract;
    $item = ['r' => [['n' => 'Работы', 'ct' => '100.00']]];
    $raw = CanonicalJson::encode(['e' => [
        ['sh' => 'ЛСР', 'rs' => 1, 're' => 4, ...$item],
        ['sh' => 'ЛСР', 'rs' => 5, 're' => 9, ...$item],
        ['sh' => 'Расчёт', ...$item],
    ]]);
    $payload = $contract->validateStructure($raw, $contract::schema());
    $checked = $contract::withSourceRowCounts($payload, ['workbook_manifest' => ['candidate_row_candidates' => [
        'total_candidate_rows' => 6,
        'sheets' => [
            ['sheet' => 'ЛСР', 'candidate_rows' => 4, 'excel_rows' => [3, 5, 6, 8]],
            ['sheet' => 'Расчёт', 'candidate_rows' => 2],
        ],
    ]]]);

    expect($contract->verifyEstimate($checked['estimates'][0])->status)->toBe(EstimateValidationStatus::Valid)
        ->and($checked['estimates'][1]['passport']['rows_expected'] ?? null)->toBe(3)
        ->and($checked['estimates'][2]['passport']['rows_expected'] ?? null)->toBe(2);
});

test('совпадение с промежуточным итогом не скрывает потерю стоимости относительно общего итога', function (): void {
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [[
        'ta' => '52756334.52',
        'r' => [['n' => 'Работы', 'ct' => '3316693.88']],
        'tt' => [
            ['k' => 'snv', 'l' => 'Итого без НДС', 'v' => '3316693.88'],
            ['k' => 'gt', 'l' => 'Всего по смете', 'v' => '52756334.52'],
        ],
    ]]]);
    $estimate = $contract->validateStructure($raw, $contract::schema())['estimates'][0];
    $result = $contract->verifyEstimate($estimate);

    expect($result->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($result->hasCode('cost_coverage_shortfall'))->toBeTrue();
});
