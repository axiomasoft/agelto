<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\SecondOpinionExtractionReconciler;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Tests\Support\Procurement\ExtractionFixture;

beforeEach(function (): void {
    // Здесь сравниваем два извлечения одного файла без связанных документов.
    DB::shouldReceive('selectOne')->withArgs(static fn (string $sql, array $bindings): bool => str_contains($sql, 'FROM prc_document_versions') && $bindings === [1])->andReturnNull();
});

/** @phpstan-import-type AttachedEstimate from AttachedEstimateContract */
final class ReconcilerFixture
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $totals
     * @param  array<string, mixed>  $passportOverrides
     * @return AttachedEstimate
     */
    public static function estimate(
        int $ordinal,
        ?string $totalAmount,
        array $rows,
        array $totals = [],
        array $passportOverrides = [],
    ): array {
        return ExtractionFixture::estimate([
            'ordinal' => $ordinal,
            'estimate_number' => "ЛСР-{$ordinal}",
            'currency' => 'RUB',
            'source_sheet_name' => 'Смета',
            'source_row_start' => 1,
            'source_row_end' => 50,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $totalAmount,
            'passport' => [
                'estimate_type' => EstimateType::LocalEstimate->value,
                'reference' => null,
                'target' => null,
                'form_variant' => null,
                'calc_method' => CalcMethod::ResourceIndex->value,
                'tax_regime' => TaxRegime::VatExemptNoCompensation->value,
                'vat_rate' => null,
                'input_vat_compensation_amount' => null,
                'base_year' => null,
                'price_level' => null,
                'regulatory_base' => null,
                'regulatory_amendments' => null,
                'frsn_date' => null,
                'index_letter' => null,
                'estimate_guid' => null,
                'object_name' => null,
                'address' => null,
                'software' => null,
                'document_number' => null,
                'document_date' => null,
                'period_start' => null,
                'period_end' => null,
                'contract_number' => null,
                'contract_date' => null,
                'labor_hours_workers' => null,
                'labor_hours_machinists' => null,
                'unit_scale_rub' => 1,
                'rows_expected' => count($rows),
                ...$passportOverrides,
            ],
            'rows' => $rows,
            'totals' => $totals,
        ]);
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reconcilerItem(int $index, string $name, string $qty, ?string $unitPriceCurr, ?string $totalCurr, array $overrides = []): array
{
    return [
        'row_index' => $index,
        'row_type' => RowType::Item->value,
        'source_position_number' => (string) $index,
        'code' => null,
        'name' => $name,
        'unit' => 'шт',
        'quantity' => $qty,
        'is_deductible' => false,
        'unit_price_base' => null,
        'unit_price_curr' => $unitPriceCurr,
        'index_code' => null,
        'index_value' => null,
        'total_price_base' => null,
        'total_price_curr' => $totalCurr,
        'work_type_name' => null,
        'vor_formula' => null,
        'vor_project_link' => null,
        'equipment_costs' => null,
        'modifiers' => [],
        'ks3_amounts' => null,
        'quality' => null,
        'source_location' => "Смета!A{$index}",
        'resources' => [],
        ...$overrides,
    ];
}

test('SecondOpinionExtractionReconciler запрещает null == null без подтверждённого ВОР без цен', function (): void {
    $contract = new AttachedEstimateContract;
    $reconciler = new SecondOpinionExtractionReconciler;
    $contextBuilder = app(VerificationContextBuilder::class);

    $row = reconcilerItem(1, 'Монтаж кабеля', '2.000', null, null);
    $noPriceEstimate = ['estimates' => [ReconcilerFixture::estimate(1, null, [$row], [], ['rows_expected' => 1])]];

    $res = $reconciler->reconcile(
        primary: $noPriceEstimate,
        secondOpinion: $noPriceEstimate,
        contract: $contract,
        contextBuilder: $contextBuilder,
        documentVersionId: 1,
        arithmetic: new ExtractionArithmeticPolicy('0.05', '0.05'),
        analysisTrack: null,
        primaryModel: 'gemini-4-neon',
        secondModel: 'gpt-6.1-terra',
    );

    expect($res['second_opinion']['agreed'])->toBeFalse()
        ->and($res['needs_review'])->toBeTrue()
        ->and($res['branch_reason'])->toBe('second_opinion_conflict');
});

test('SecondOpinionExtractionReconciler для ВОР без цен соглашается только при совпадении строк и объёмов', function (): void {
    $contract = new AttachedEstimateContract;
    $reconciler = new SecondOpinionExtractionReconciler;
    $contextBuilder = app(VerificationContextBuilder::class);

    $vorPrimary = ['estimates' => [ReconcilerFixture::estimate(
        1,
        null,
        [reconcilerItem(1, 'Разработка грунта', '10.000', null, null)],
        [],
        ['estimate_type' => EstimateType::BillOfQuantities->value, 'calc_method' => null, 'tax_regime' => null],
    )]];
    $vorMatching = $vorPrimary;
    $vorQtyMismatch = ['estimates' => [ReconcilerFixture::estimate(
        1,
        null,
        [reconcilerItem(1, 'Разработка грунта', '15.000', null, null)],
        [],
        ['estimate_type' => EstimateType::BillOfQuantities->value, 'calc_method' => null, 'tax_regime' => null],
    )]];

    $ok = $reconciler->reconcile($vorPrimary, $vorMatching, $contract, $contextBuilder, 1, null, null, 'm1', 'm2');
    expect($ok['second_opinion']['agreed'])->toBeTrue()
        ->and($ok['needs_review'])->toBeFalse();

    $differentOrdinal = $vorMatching;
    $differentOrdinal['estimates'][0]['ordinal'] = 2;
    $ordinalMismatch = $reconciler->reconcile($vorPrimary, $differentOrdinal, $contract, $contextBuilder, 1, null, null, 'm1', 'm2');
    expect($ordinalMismatch['needs_review'])->toBeTrue()
        ->and($ordinalMismatch['second_opinion']['agreement_reason'])->toBe('estimate_ordinal_mismatch');

    $mismatch = $reconciler->reconcile($vorPrimary, $vorQtyMismatch, $contract, $contextBuilder, 1, null, null, 'm1', 'm2');
    expect($mismatch['second_opinion']['agreed'])->toBeFalse()
        ->and($mismatch['needs_review'])->toBeTrue()
        ->and($mismatch['second_opinion']['agreement_reason'])->toBe('row_content_mismatch');
});

test('SecondOpinionExtractionReconciler проверяет все сметы, количество позиций и базисные итоги БИМ/РИМ', function (): void {
    $contract = new AttachedEstimateContract;
    $reconciler = new SecondOpinionExtractionReconciler;
    $contextBuilder = app(VerificationContextBuilder::class);

    // 1. Multi-estimate: 1st matches (100.00), 2nd differs (200.00 vs 250.00)
    $est1 = ReconcilerFixture::estimate(
        1,
        '100.00',
        [reconcilerItem(1, 'Поз 1', '1', '100.00', '100.00')],
        [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '100.00', 'chapter_number' => null, 'source_location' => 'Смета!F5']],
    );
    $est2Primary = ReconcilerFixture::estimate(
        2,
        '200.00',
        [reconcilerItem(1, 'Поз 2', '1', '200.00', '200.00')],
        [['node_id' => 't2', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '200.00', 'chapter_number' => null, 'source_location' => 'Смета!F6']],
    );
    $est2Second = ReconcilerFixture::estimate(
        2,
        '250.00',
        [reconcilerItem(1, 'Поз 2', '1', '250.00', '250.00')],
        [['node_id' => 't2', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '250.00', 'chapter_number' => null, 'source_location' => 'Смета!F6']],
    );

    $multiMismatch = $reconciler->reconcile(
        ['estimates' => [$est1, $est2Primary]],
        ['estimates' => [$est1, $est2Second]],
        $contract,
        $contextBuilder,
        1,
        null,
        null,
        'm1',
        'm2',
    );
    expect($multiMismatch['second_opinion']['agreed'])->toBeFalse()
        ->and($multiMismatch['needs_review'])->toBeTrue();

    // 2. Same grand_total (100.00), different row count (1 row vs 2 rows)
    $singleTwoRows = ReconcilerFixture::estimate(
        1,
        '100.00',
        [
            reconcilerItem(1, 'Поз 1а', '1', '60.00', '60.00'),
            reconcilerItem(2, 'Поз 1б', '1', '40.00', '40.00'),
        ],
        [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '100.00', 'chapter_number' => null, 'source_location' => 'Смета!F5']],
    );
    $rowCountConflict = $reconciler->reconcile(
        ['estimates' => [$est1]],
        ['estimates' => [$singleTwoRows]],
        $contract,
        $contextBuilder,
        1,
        null,
        null,
        'm1',
        'm2',
    );
    expect($rowCountConflict['second_opinion']['agreed'])->toBeFalse()
        ->and($rowCountConflict['needs_review'])->toBeTrue()
        ->and($rowCountConflict['second_opinion']['agreement_reason'])->toBe('row_count_mismatch');

    // 3. BIM/RIM swap or base total mismatch with identical current total
    $bimPrimary = ReconcilerFixture::estimate(
        1,
        '100.00',
        [reconcilerItem(1, 'Поз БИМ', '1', '100.00', '100.00', ['unit_price_base' => '10.00', 'total_price_base' => '10.00', 'index_value' => '10.000000'])],
        [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '100.00', 'chapter_number' => null, 'source_location' => 'Смета!F5']],
        ['calc_method' => CalcMethod::BaseIndex->value],
    );
    $rimSecond = ReconcilerFixture::estimate(
        1,
        '100.00',
        [reconcilerItem(1, 'Поз БИМ', '1', '100.00', '100.00')],
        [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'value' => '100.00', 'chapter_number' => null, 'source_location' => 'Смета!F5']],
        ['calc_method' => CalcMethod::ResourceIndex->value],
    );
    $methodMismatch = $reconciler->reconcile(
        ['estimates' => [$bimPrimary]],
        ['estimates' => [$rimSecond]],
        $contract,
        $contextBuilder,
        1,
        null,
        null,
        'm1',
        'm2',
    );
    expect($methodMismatch['second_opinion']['agreed'])->toBeFalse()
        ->and($methodMismatch['needs_review'])->toBeTrue();
});

test('второе мнение без сметы не выигрывает из-за меньшего числа ошибок', function (): void {
    $contract = new AttachedEstimateContract;
    $first = ['ta' => '100', 'r' => [['n' => 'Монтаж', 'ct' => '100']]];
    $second = ['ta' => '50', 'r' => [['n' => 'Окраска', 'q' => '2', 'cu' => '10', 'ct' => '50']]];
    $full = $contract->validateStructure(CanonicalJson::encode(['e' => [$first, $second]]), $contract::schema());
    $partial = $contract->validateStructure(CanonicalJson::encode(['e' => [$first]]), $contract::schema());
    $reconciler = new SecondOpinionExtractionReconciler;
    foreach ([[$full, $partial, 'primary'], [$partial, $full, 'second']] as [$a, $b, $chosen]) {
        $result = $reconciler->reconcile($a, $b, $contract, new VerificationContextBuilder, 1, null, null, 'm1', 'm2');
        expect($result['adopted'])->toBe($chosen)
            ->and($result['second_opinion']['agreement_reason'])->toBe('estimate_count_mismatch')
            ->and($result['needs_review'])->toBeTrue();
    }
});

test('для ВОР с одинаковыми объёмами сверяются денежные итоги', function (bool $hasTotal, string $reason): void {
    $contract = new AttachedEstimateContract;
    $vor = static fn (string $amount) => $contract->validateStructure(CanonicalJson::encode(['e' => [[
        'pp' => ['et' => 'vor'], 'ta' => $hasTotal ? $amount : null, 'r' => [['n' => 'Монтаж', 'q' => '1', 'ct' => $amount]],
    ]]]), $contract::schema());
    $result = (new SecondOpinionExtractionReconciler)->reconcile($vor('100'), $vor('120'), $contract, new VerificationContextBuilder, 1, null, null, 'm1', 'm2');
    expect($result['second_opinion']['agreement_reason'])->toBe($reason)
        ->and($result['needs_review'])->toBeTrue();
})->with([[true, 'grand_total_mismatch'], [false, 'missing_totals']]);
