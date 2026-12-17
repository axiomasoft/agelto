<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Settings\EstimateParsingSettings;
use ControLlm\Domain\Enums\ComplexityTier;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function makeGuardSettings(
    bool $deterministicNative = true,
    bool $hybridExcel = true,
    float $confidenceHigh = 0.75,
    float $ocrThreshold = 0.50,
): EstimateParsingSettings {
    // Значения заданы сценарием. Присваивание после пустого конструктора
    // лениво читает настройки из БД ещё до первого вызова ComplexityGuard.
    config(['settings.cache.enabled' => false]);

    return new EstimateParsingSettings([
        'deterministic_native_enabled' => $deterministicNative,
        'hybrid_excel_mapper_enabled' => $hybridExcel,
        'screening_confidence_high' => $confidenceHigh,
        'pdf_vision_ocr_ratio_threshold' => $ocrThreshold,
    ]);
}

function makeGuardScreening(
    ScreeningComplexityTier $tier = ScreeningComplexityTier::Low,
    AiDocumentType $docType = AiDocumentType::Estimate,
    EstimateCardinality $cardinality = EstimateCardinality::Single,
    float $confidence = 0.95,
    bool $twoLevel = false,
    bool $multiRowHeaders = false,
    bool $multipleEstimates = false,
    bool $ocrDegraded = false,
    bool $rawVision = false,
    EstimatedPositionsBucket $bucket = EstimatedPositionsBucket::Small,
): ScreeningResult {
    return new ScreeningResult(
        document_type: $docType,
        confidence: $confidence,
        summary: 'Локальная смета',
        estimate_cardinality: $cardinality,
        tags: [],
        complexity_tier: $tier,
        complexity_signals: new ScreeningComplexitySignals(
            has_two_level_pricing: $twoLevel,
            has_multi_row_headers: $multiRowHeaders,
            has_multiple_estimates: $multipleEstimates,
            ocr_degraded: $ocrDegraded,
            requires_raw_pdf_vision: $rawVision,
            estimated_positions_bucket: $bucket,
        ),
        estimate_subtype: $docType === AiDocumentType::Estimate ? EstimateSubtype::LsrBim : null,
    );
}

test('ComplexityGuard сигнал 1: PDF OCR ratio / low_confidence / ocr_degraded монотонно повышают до high/medium и включают requires_raw_pdf_vision', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());

    // >= 0.50 OCR -> High + requires_raw_pdf_vision
    $resHigh = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 10, ocrPageRatio: 0.50),
    );
    expect($resHigh->complexityTier)->toBe(ComplexityTier::High)
        ->and($resHigh->requiresRawPdfVision)->toBeTrue()
        ->and($resHigh->analysisTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($resHigh->triggeredSignals)->toContain('ocr_high_or_degraded');

    // 0.15 <= OCR < 0.50 -> Medium + requires_raw_pdf_vision
    $resMed = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 10, ocrPageRatio: 0.25),
    );
    expect($resMed->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($resMed->requiresRawPdfVision)->toBeTrue()
        ->and($resMed->triggeredSignals)->toContain('ocr_partial_scan');
});

test('ComplexityGuard сигнал 2: масштаб повышает сложность PDF, но не типовой таблицы', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());

    $byPages = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 80),
    );
    $byRows = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text_grid', extension: 'xlsx', excelTotalRows: 1600, excelVisibleSheets: 1),
    );
    $byBucket = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Medium, bucket: EstimatedPositionsBucket::Huge),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 12),
    );

    expect($byPages->complexityTier)->toBe(ComplexityTier::High)
        ->and($byRows->complexityTier)->toBe(ComplexityTier::Low)
        ->and($byRows->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL)
        ->and($byBucket->complexityTier)->toBe(ComplexityTier::High);
});

test('ComplexityGuard сигнал 3 и 4: множественные сметы/листы/секции и двухуровневые/смешанные цены повышают до medium (и не понижают high)', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());

    $multiSheet = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text_grid', extension: 'xlsx', excelTotalRows: 200, excelVisibleSheets: 5),
    );
    $multiSection = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', sectionCount: 12),
    );
    $mixedPricing = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low, twoLevel: true),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', mixedTaxOrMethodSignals: true),
    );
    $noDowngrade = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::High),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 3),
    );

    expect($multiSheet->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($multiSheet->triggeredSignals)->toContain('multi_structure')
        ->and($multiSection->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($mixedPricing->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($mixedPricing->triggeredSignals)->toContain('pricing_two_level_or_mixed')
        ->and($noDowngrade->complexityTier)->toBe(ComplexityTier::High);
});

test('ComplexityGuard сигнал 5: низкая уверенность или плотная многострочная таблица повышают минимум до medium', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());

    $lowConf = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low, confidence: 0.62),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'pdf', pageCount: 5),
    );
    $denseTable = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low, multiRowHeaders: true),
        new PrepareRoutingMetrics(representationKind: 'text_grid', extension: 'xlsx', excelTotalRows: 120, excelVisibleSheets: 1, excelMaxCols: 18),
    );

    expect($lowConf->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($lowConf->triggeredSignals)->toContain('low_confidence_or_dense_table')
        ->and($denseTable->complexityTier)->toBe(ComplexityTier::Medium);
});

test('ComplexityGuard сигнал 6: маршрутизация Track 1 (structured_xml), Track 2a (Hybrid Excel и Smeta.ru hidden) и Track 3 + TargetSelectionRequest', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());

    // Track 1 Native XML
    $native = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::High),
        new PrepareRoutingMetrics(representationKind: 'structured_xml', extension: 'gsfx'),
    );
    expect($native->complexityTier)->toBe(ComplexityTier::Low)
        ->and($native->analysisTrack)->toBe(ComplexityGuard::TRACK_1_NATIVE);

    // Track 2a Hybrid Excel
    $excelMetrics = new PrepareRoutingMetrics(representationKind: 'text_grid', extension: 'xlsx', pageCount: 1, excelTotalRows: 250, excelVisibleSheets: 1, excelMaxCols: 12, estimatedInputTokens: 4200);
    $excel = $guard->evaluate(makeGuardScreening(tier: ScreeningComplexityTier::Low), $excelMetrics);
    expect($excel->complexityTier)->toBe(ComplexityTier::Low)
        ->and($excel->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL);

    $colMapperReq = $guard->buildExtractionTargetRequest(makeGuardScreening(tier: ScreeningComplexityTier::Low), $excel, $excelMetrics, 42);
    expect($colMapperReq->purpose)->toBe(TaskPurpose::ColumnMapper)
        ->and($colMapperReq->tier)->toBe(ComplexityTier::Low)
        ->and($colMapperReq->docType)->toBe('estimate');

    // Track 2a Smeta.ru structured hidden sheets
    $smetaRu = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low),
        new PrepareRoutingMetrics(representationKind: 'text_grid', extension: 'xlsx', excelVisibleSheets: 0, hasSmetaRuSourceSheets: true),
    );
    expect($smetaRu->complexityTier)->toBe(ComplexityTier::Low)
        ->and($smetaRu->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED);

    // Non-estimate
    $nonEst = $guard->evaluate(
        makeGuardScreening(tier: ScreeningComplexityTier::Low, docType: AiDocumentType::ContractDraft, cardinality: EstimateCardinality::None),
        new PrepareRoutingMetrics(representationKind: 'text', extension: 'docx', pageCount: 12),
    );
    expect($nonEst->analysisTrack)->toBe(ComplexityGuard::TRACK_NON_ESTIMATE);
});

test('PrepareRoutingMetrics не считает строки 100-строчного text_grid как 100 страниц PDF (остаётся ниже >60)', function (): void {
    $metrics = PrepareRoutingMetrics::fromRepresentationArray([
        'kind' => 'text_grid',
        'page_count' => null,
        'token_estimate' => 4500,
        'size_bytes' => 18000,
        'filename' => 'smeta-100rows.xlsx',
        'meta' => json_encode([
            'tool' => 'phpspreadsheet',
            'sheets' => 1,
            'rows' => 100,
            'workbook_manifest' => [
                'visible_sheets' => [['name' => 'Смета', 'rows' => 100, 'cols' => 10, 'sheet_state' => 'visible']],
                'hidden_structured_sheets' => [],
                'filtered_service_sheets' => [],
                'has_smeta_ru_source_sheets' => false,
                'preserved_smeta_ru_fallback' => false,
            ],
        ], JSON_THROW_ON_ERROR),
        'coverage_manifest' => json_encode([
            'unit' => 'row',
            'source_units' => 100,
            'covered' => [[0, 100]],
            'missing' => [],
        ], JSON_THROW_ON_ERROR),
    ]);
    $guard = (new ComplexityGuard(makeGuardSettings()))->evaluate(makeGuardScreening(tier: ScreeningComplexityTier::Low), $metrics);

    expect($metrics->pageCount)->toBe(1)
        ->and($metrics->excelTotalRows)->toBe(100)
        ->and($guard->complexityTier)->toBe(ComplexityTier::Low)
        ->and($guard->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL)
        ->and($guard->triggeredSignals)->not->toContain('scale_huge');
});

test('PrepareRoutingMetrics распознаёт книгу только со скрытыми Smeta.ru листами через TextGridRenderer и направляет в track_2a_smeta_ru_structured', function (): void {
    $spreadsheet = new Spreadsheet;
    $visibleEmpty = $spreadsheet->getActiveSheet();
    $visibleEmpty->setTitle('Титул');
    $visibleEmpty->setCellValue('A1', 'Титульный лист');

    $hiddenSource = new Worksheet($spreadsheet, 'Source');
    $spreadsheet->addSheet($hiddenSource);
    $hiddenSource->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hiddenSource->setCellValue('A1', '1');
    $hiddenSource->setCellValue('B1', 'ФЕР01-01-001');
    $hiddenSource->setCellValue('C1', 'Разработка грунта');
    $hiddenSource->setCellValue('D1', '1000.00');

    $tmpPath = tempnam(sys_get_temp_dir(), 'smeta_hidden_').'.xlsx';
    (new Xlsx($spreadsheet))->save($tmpPath);
    $spreadsheet->disconnectWorksheets();

    try {
        $filter = new SpreadsheetSheetFilter(['Титул', 'Source'], [], ['Source']);
        $rendered = app(TextGridRenderer::class, ['sheetFilter' => $filter])->render($tmpPath, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['workbook_manifest']['preserved_smeta_ru_fallback'])->toBeTrue();

        $metrics = PrepareRoutingMetrics::fromRepresentationArray([
            'kind' => 'text_grid',
            'page_count' => null,
            'token_estimate' => 500,
            'size_bytes' => strlen($rendered['text']),
            'filename' => 'hidden-smeta.xlsx',
            'meta' => json_encode([
                'tool' => 'phpspreadsheet',
                'sheets' => $rendered['sheets'],
                'rows' => $rendered['rows'],
                'hidden_structured_sheets' => $rendered['hidden_structured_sheets'],
                'has_smeta_ru_source_sheets' => $rendered['hidden_structured_sheets'] !== [],
                'workbook_manifest' => $rendered['workbook_manifest'],
            ], JSON_THROW_ON_ERROR),
            'coverage_manifest' => json_encode([
                'unit' => 'row',
                'source_units' => max(1, $rendered['rows']),
                'covered' => [[0, max(1, $rendered['rows'])]],
                'missing' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        $guard = (new ComplexityGuard(makeGuardSettings()))->evaluate(makeGuardScreening(tier: ScreeningComplexityTier::Low), $metrics);

        expect($metrics->excelVisibleSheets)->toBe(0)
            ->and($metrics->hasSmetaRuSourceSheets)->toBeTrue()
            ->and($guard->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED)
            ->and($guard->triggeredSignals)->toContain('smeta_ru_hidden_structured');
    } finally {
        @unlink($tmpPath);
    }
});

test('PrepareRoutingMetrics детерминированно выводит mixed_tax_or_method из подготовленного текста/превью для ComplexityGuard', function (): void {
    // Normal OSNO 22% with "Итого без НДС" + "НДС 22%" is NOT mixed
    expect(PrepareRoutingMetrics::detectMixedTaxOrMethod("Итого без НДС: 1000.00\nНДС 22%: 220.00\nВсего с НДС: 1220.00"))
        ->toBeFalse();

    // Normal USN 2026 with "УСН" + "НДС 5%" is NOT mixed
    expect(PrepareRoutingMetrics::detectMixedTaxOrMethod("Режим УСН\nКомпенсация входного НДС: 500.00\nНДС 5%: 525.00"))
        ->toBeFalse();

    // Mixed BIM + RIM OR multiple VAT rates ARE mixed
    expect(PrepareRoutingMetrics::detectMixedTaxOrMethod("Раздел 1 (БИМ, базисно-индексный метод)\nРаздел 2 (РИМ, ресурсно-индексный метод)"))
        ->toBeTrue()
        ->and(PrepareRoutingMetrics::detectMixedTaxOrMethod("Раздел 1: НДС 20%\nРаздел 2: НДС 22%"))
        ->toBeTrue();

    // Real evidence from workbook_manifest previews -> PrepareRoutingMetrics -> ComplexityGuard
    $metrics = PrepareRoutingMetrics::fromRepresentationArray([
        'kind' => 'text_grid',
        'page_count' => null,
        'token_estimate' => 1200,
        'size_bytes' => 4800,
        'filename' => 'mixed-bim-rim.xlsx',
        'meta' => json_encode([
            'sheets' => 1,
            'rows' => 15,
            'workbook_manifest' => [
                'visible_sheets' => [['name' => 'Смета', 'rows' => 15, 'cols' => 8, 'sheet_state' => 'visible']],
                'previews' => [[
                    'sheet' => 'Смета БИМ и РИМ',
                    'head_rows' => ['1\tРасчёт базисно-индексным методом (БИМ) с переходом на РИМ'],
                    'tail_rows' => ['15\tНДС 20%: 200.00', '16\tНДС 22%: 220.00'],
                ]],
            ],
        ], JSON_THROW_ON_ERROR),
        'coverage_manifest' => json_encode(['unit' => 'row', 'source_units' => 15], JSON_THROW_ON_ERROR),
    ]);
    $guard = (new ComplexityGuard(makeGuardSettings()))->evaluate(makeGuardScreening(tier: ScreeningComplexityTier::Low), $metrics);

    expect($metrics->mixedTaxOrMethodSignals)->toBeTrue()
        ->and($guard->complexityTier)->toBe(ComplexityTier::Medium)
        ->and($guard->triggeredSignals)->toContain('pricing_two_level_or_mixed');
});

test('ComplexityGuard направляет типовые Excel-сметы уровня Medium в Track 2a, а нетиповые формы — в Track 2b', function (): void {
    $guard = new ComplexityGuard(makeGuardSettings());
    $excelMetrics = new PrepareRoutingMetrics(
        representationKind: 'text_grid',
        extension: 'xlsx',
        pageCount: 1,
        excelTotalRows: 320,
        excelVisibleSheets: 2,
        excelMaxCols: 12,
        estimatedInputTokens: 6400,
    );

    foreach ([
        EstimateSubtype::LsrBim,
        EstimateSubtype::LsrRim,
        EstimateSubtype::LsrResource,
        EstimateSubtype::Ks2,
        EstimateSubtype::Ks3,
        EstimateSubtype::Vor,
        EstimateSubtype::OsSsrss,
    ] as $typicalSubtype) {
        $mediumTypical = new ScreeningResult(
            document_type: AiDocumentType::Estimate,
            confidence: 0.92,
            summary: 'Типовая Excel-смета',
            estimate_cardinality: EstimateCardinality::Single,
            tags: [],
            complexity_tier: ScreeningComplexityTier::Medium,
            complexity_signals: new ScreeningComplexitySignals(
                has_two_level_pricing: true,
                has_multi_row_headers: true,
                has_multiple_estimates: false,
                ocr_degraded: false,
                requires_raw_pdf_vision: false,
                estimated_positions_bucket: EstimatedPositionsBucket::Medium,
            ),
            estimate_subtype: $typicalSubtype,
        );
        $res = $guard->evaluate($mediumTypical, $excelMetrics);
        expect($res->complexityTier)->toBe(ComplexityTier::Medium)
            ->and($res->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL)
            ->and($res->triggeredSignals)->toContain('hybrid_excel_eligible');
    }

    $mediumTargetReq = $guard->buildExtractionTargetRequest(
        makeGuardScreening(tier: ScreeningComplexityTier::Medium, twoLevel: true),
        $guard->evaluate(makeGuardScreening(tier: ScreeningComplexityTier::Medium, twoLevel: true), $excelMetrics),
        $excelMetrics,
        101,
    );
    expect($mediumTargetReq->purpose)->toBe(TaskPurpose::ColumnMapper)
        ->and($mediumTargetReq->tier)->toBe(ComplexityTier::Medium);

    foreach ([EstimateSubtype::Commercial, EstimateSubtype::MarketAnalysis, EstimateSubtype::Other] as $nonTypicalSubtype) {
        $nonTypical = new ScreeningResult(
            document_type: AiDocumentType::Estimate,
            confidence: 0.90,
            summary: 'Нетиповая форма',
            estimate_cardinality: EstimateCardinality::Single,
            tags: [],
            complexity_tier: ScreeningComplexityTier::Medium,
            complexity_signals: new ScreeningComplexitySignals(false, false, false, false, false, EstimatedPositionsBucket::Small),
            estimate_subtype: $nonTypicalSubtype,
        );
        expect($guard->evaluate($nonTypical, $excelMetrics)->analysisTrack)
            ->toBe(ComplexityGuard::TRACK_2B_EXCEL_LLM);
    }

    $v2CommercialForm = new ScreeningOutputV2(
        document_type: AiDocumentType::Estimate,
        confidence: 0.92,
        summary: 'Коммерческая таблица в свободной форме',
        estimate_cardinality: EstimateCardinality::Single,
        tags: [],
        complexity_tier: ScreeningComplexityTier::Medium,
        complexity_signals: new ScreeningComplexitySignals(false, false, false, false, false, EstimatedPositionsBucket::Small),
        is_estimate_candidate: true,
        detected_signals: [],
        estimate_subtype: EstimateSubtype::LsrBim,
        estimate_form_variant: EstimateFormVariant::CommercialFreeform,
    );
    expect($guard->evaluate($v2CommercialForm, $excelMetrics)->analysisTrack)
        ->toBe(ComplexityGuard::TRACK_2B_EXCEL_LLM);
});

test('типовой TextGrid независимо от размера доступен Track 2a', function (string $extension): void {
    $guard = (new ComplexityGuard(makeGuardSettings()))->evaluate(makeGuardScreening(bucket: EstimatedPositionsBucket::Huge),
        new PrepareRoutingMetrics(representationKind: 'text_grid', extension: $extension, excelTotalRows: 20000, excelVisibleSheets: 1));
    expect($guard->analysisTrack)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL);
})->with(['xlsb', 'xls', 'xlsx', 'ods']);

test('PDF с 25% OCR допускает текстовые окна только при надёжном покрытии всех страниц', function (
    bool $degraded, bool $vision, string $status, int $lowConfidence, bool $needsVision,
): void {
    $guard = new ComplexityGuard(makeGuardSettings());
    $screening = makeGuardScreening(ocrDegraded: $degraded, rawVision: $vision);
    $metrics = PrepareRoutingMetrics::fromRepresentationArray([
        'kind' => 'text',
        'filename' => 'ССР.pdf',
        'meta' => json_encode(['ocr_page_ratio' => 0.25, 'low_confidence_pages' => $lowConfidence], JSON_THROW_ON_ERROR),
        'coverage_manifest' => json_encode([
            'unit' => 'page', 'source_units' => 4, 'quality_label' => 'complete', 'complete' => true,
            'pages' => array_map(static fn (int $page): array => [
                'page' => $page, 'status' => $page === 1 ? $status : 'native_text',
            ], range(1, 4)),
        ], JSON_THROW_ON_ERROR),
    ]);
    $result = $guard->evaluate($screening, $metrics);
    $request = $guard->buildExtractionTargetRequest($screening, $result, $metrics, 42);

    expect($result->requiresRawPdfVision)->toBe($needsVision)
        ->and($request->requiresRawPdfVision)->toBe($needsVision)
        ->and($request->isScanned)->toBeTrue()
        ->and($request->tier)->toBe($degraded || $lowConfidence > 0 ? ComplexityTier::High : ComplexityTier::Medium)
        ->and($request->preferredMode)->toBe($needsVision ? null : 'windowed_structured');
})->with([
    'распознанный текст' => [false, false, 'ocr_text', 0, false],
    'деградация OCR' => [true, false, 'ocr_text', 0, true],
    'явное требование vision' => [false, true, 'ocr_text', 0, true],
    'пропущенная страница' => [false, false, 'not_attempted', 0, true],
    'низкая уверенность' => [false, false, 'ocr_text', 1, true],
]);
