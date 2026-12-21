<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Analyzers\Estimate\EstimatePassport;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\PassportResponse;
use App\Dto\Procurement\Analyzers\Estimate\RowAttributes;
use App\Dto\Procurement\Analyzers\Estimate\RowResource;
use App\Dto\Procurement\Analyzers\Estimate\TotalsResponse;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Filament\Support\AdminPresentation;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAttributes;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\ComplexityTier;
use Illuminate\Validation\ValidationException;
use Tests\Support\Procurement\ExtractionFixture;
use Webmozart\Assert\Assert;

test('обновлённые и новые PHP Enums 2026 содержат все ожидаемые кейсы и подписи', function (): void {
    expect(array_column(CalcMethod::cases(), 'value'))->toBe([
        'base_index',
        'resource_index',
        'resource',
    ]);
    foreach (CalcMethod::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(ResourceType::cases(), 'value'))->toBe([
        'labor',
        'machine',
        'material',
        'equipment',
        'overhead',
        'other',
    ]);
    foreach (ResourceType::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(EstimateType::cases(), 'value'))->toBe([
        'local_estimate',
        'act',
        'ks3',
        'vor',
        'market_analysis',
        'resource_calculation',
        'defect_list',
        'object_estimate',
        'summary_estimate',
        'commercial',
    ])->and(EstimateType::cases())->toHaveCount(10)
        ->and(EstimateType::BillOfQuantities->hasCostTotals())->toBeFalse()
        ->and(EstimateType::DefectList->hasCostTotals())->toBeFalse()
        ->and(EstimateType::LocalEstimate->hasCostTotals())->toBeTrue();
    foreach (EstimateType::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(TotalKind::cases(), 'value'))->toBe([
        'direct_costs',
        'labor',
        'machinist_salary',
        'materials',
        'machines',
        'equipment',
        'overhead',
        'profit',
        'limited',
        'contingency_reserve',
        'subtotal_no_vat',
        'input_vat_compensation',
        'subtotal_with_compensation',
        'vat',
        'grand_total',
        'returnable_informational',
        'total',
        'additional',
        'other',
    ])->and(TotalKind::cases())->toHaveCount(19);
    foreach (TotalKind::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(EstimateValidationStatus::cases(), 'value'))->toBe([
        'valid',
        'suspicious',
        'invalid',
        'arithmetic_discrepancy_flagged',
    ]);
    foreach (EstimateValidationStatus::cases() as $case) {
        expect($case->label())->not->toBe('')
            ->and(AdminPresentation::label(EstimateValidationStatus::class, $case))->not->toBe($case->value)
            ->and(AdminPresentation::color(EstimateValidationStatus::class, $case))->not->toBe('gray');
    }

    expect(array_column(TaskPurpose::cases(), 'value'))->toBe([
        'screening',
        'discovery',
        'rows',
        'repair',
        'column_mapper',
        'attached_full',
        'extract_tech_spec_proposal',
        'extract_contract_draft',
    ]);
    foreach (TaskPurpose::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(ComplexityTier::cases(), 'value'))->toBe([
        'triage',
        'low',
        'medium',
        'high',
        'any',
    ]);
    foreach (ComplexityTier::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(TaxRegime::cases(), 'value'))->toBe([
        'osno_vat_22',
        'transitional_vat_20',
        'reduced_vat_10',
        'usn_no_vat_compensation',
        'usn_vat_5',
        'usn_vat_7',
        'vat_exempt_no_compensation',
    ])->and(TaxRegime::OsnoVat22->vatRate())->toBe('22')
        ->and(TaxRegime::UsnVat5->vatRate())->toBe('5')
        ->and(TaxRegime::UsnVat7->vatRate())->toBe('7')
        ->and(TaxRegime::UsnNoVatCompensation->vatRate())->toBeNull()
        ->and(TaxRegime::UsnNoVatCompensation->hasInputVatCompensation())->toBeTrue()
        ->and(TaxRegime::UsnVat5->hasInputVatCompensation())->toBeTrue()
        ->and(TaxRegime::UsnVat7->hasInputVatCompensation())->toBeTrue()
        ->and(TaxRegime::VatExemptNoCompensation->hasInputVatCompensation())->toBeFalse();
    foreach (TaxRegime::cases() as $case) {
        expect($case->label())->not->toBe('');
    }

    expect(array_column(EstimateFormVariant::cases(), 'value'))->toBe([
        'bim_421_12col',
        'rim_421_12col',
        'mds_81_35_11col',
        'resource_421_10col',
        'ks2_okud_0322005',
        'ks3_okud_0322001',
        'vor_3_01',
        'market_analysis_4_02',
        'object_estimate_3_01',
        'summary_estimate_3_01',
        'commercial_freeform',
        'other',
    ]);
    foreach (EstimateFormVariant::cases() as $case) {
        expect($case->label())->not->toBe('');
    }
});

test('EstimatePromptStep содержит 3 новых шага 2026 и корректные цепочки композиции', function (): void {
    expect(array_column(EstimatePromptStep::cases(), 'value'))->toBe([
        'extraction:global',
        'extraction:discovery',
        'extraction:rows',
        'extraction:column_mapper',
        'extraction:attached_full',
        'extraction:repair',
    ])->and(EstimatePromptStep::ExtractionColumnMapper->compositionChain())->toBe([
        CorePromptStep::Global,
        EstimatePromptStep::ExtractionColumnMapper,
    ])->and(EstimatePromptStep::ExtractionAttachedFull->compositionChain())->toBe([
        CorePromptStep::Global,
        EstimatePromptStep::ExtractionGlobal,
        EstimatePromptStep::ExtractionAttachedFull,
    ])->and(EstimatePromptStep::ExtractionRepair->compositionChain())->toBe([
        CorePromptStep::Global,
        EstimatePromptStep::ExtractionGlobal,
        EstimatePromptStep::ExtractionRepair,
    ]);

    foreach (EstimatePromptStep::cases() as $step) {
        expect($step->documentTypeScope())->toBe(AiDocumentType::Estimate);
    }
});

test('RowQualityReason пускает в wire-схему только unreadable', function (): void {
    expect(RowQualityReason::Unreadable->isModelOrigin())->toBeTrue()
        ->and(RowQualityReason::ArithmeticMismatch->isModelOrigin())->toBeFalse()
        ->and(RowQualityReason::NumberingGap->isModelOrigin())->toBeFalse()
        ->and(RowQualityReason::RequiredFieldMissing->isModelOrigin())->toBeFalse();
});

test('DTO 2026 сериализуются и валидируются с новыми полями', function (): void {
    $passport = EstimatePassport::from([
        'type' => 'vor',
        'form_variant' => 'vor_3_01',
        'tax_regime' => 'usn_vat_5',
        'vat_rate' => '5',
        'input_vat_compensation_amount' => '626331.20',
        'frsn_date' => '2026-01-15',
        'estimate_guid' => 'a1b2c3d4-0000-4000-8000-000000000001',
        'unit_scale_rub' => 1000,
    ]);

    expect($passport->type)->toBe(EstimateType::BillOfQuantities)
        ->and($passport->form_variant)->toBe(EstimateFormVariant::Vor301)
        ->and($passport->tax_regime)->toBe(TaxRegime::UsnVat5)
        ->and($passport->vat_rate)->toBe('5')
        ->and($passport->input_vat_compensation_amount)->toBe('626331.20')
        ->and($passport->frsn_date)->toBe('2026-01-15')
        ->and($passport->estimate_guid)->toBe('a1b2c3d4-0000-4000-8000-000000000001')
        ->and($passport->unit_scale_rub)->toBe(1000);

    expect(RowAttributes::ALLOWED_KEYS)->toBe([
        'modifiers',
        'amount_since_start',
        'amount_since_year_start',
        'amount_reporting_period',
        'is_deductible',
        'vor_formula',
        'vor_project_link',
        'equipment_transport_cost',
        'equipment_zsr_cost',
    ]);

    $row = EstimateRow::validateAndCreate([
        'row_index' => 1,
        'row_type' => 'item',
        'name' => 'Оборудование насосное',
        'resources' => [
            [
                'resource_type' => 'equipment',
                'name' => 'Насос ЦНС',
                'is_deductible' => true,
                'transport_cost' => '1200.00',
                'zsr_cost' => '340.50',
            ],
        ],
        'attributes' => [
            'is_deductible' => true,
            'vor_formula' => '2*3.5',
            'vor_project_link' => 'Лист КЖ-4',
            'equipment_transport_cost' => '1200.00',
            'equipment_zsr_cost' => '340.50',
        ],
    ]);

    $resource = $row->resources[0] ?? throw new RuntimeException('Нет ресурса');
    expect($resource)->toBeInstanceOf(RowResource::class)
        ->and($resource->resource_type)->toBe(ResourceType::Equipment)
        ->and($resource->is_deductible)->toBeTrue()
        ->and($resource->transport_cost)->toBe('1200.00')
        ->and($resource->zsr_cost)->toBe('340.50')
        ->and($row->attributes?->is_deductible)->toBeTrue()
        ->and($row->attributes?->vor_formula)->toBe('2*3.5')
        ->and($row->attributes?->vor_project_link)->toBe('Лист КЖ-4')
        ->and($row->attributes?->equipment_transport_cost)->toBe('1200.00')
        ->and($row->attributes?->equipment_zsr_cost)->toBe('340.50');

    $node = FlatTotalNode::from([
        'estimate_ordinal' => 1,
        'node_id' => 't_comp',
        'parent_id' => null,
        'source_anchor' => 'p1:r10',
        'label' => 'Компенсация НДС при УСН',
        'value' => '626331.20',
        'kind' => 'input_vat_compensation',
        'rate' => '22.00',
        'chapter_number' => 2,
    ]);

    expect($node->kind)->toBe(TotalKind::InputVatCompensation)
        ->and($node->rate)->toBe('22.00')
        ->and($node->chapter_number)->toBe(2);
});

test('CanonicalEstimateDocument::fromAttached сохраняет equipment без тихой замены и отклоняет неизвестный resource_type', function (): void {
    $v2Schema = new CanonicalSchema(CanonicalJson::decodeObject(
        Assert::string(file_get_contents(resource_path('ai/schemas/agelto_attached_estimate_result.v2.schema.json'))),
    ));
    $recipe = new AnalysisRecipe(
        preparationHash: new ContentHash(str_repeat('a', 64)),
        analyzerVersion: 'v2',
        tasks: new TaskManifest([new TaskSnapshot(TaskPurpose::Rows, new PromptSnapshot('sys', 1), $v2Schema)]),
        llm: new PinnedLlmContext('openai', 'acc', 'v1', 'gpt-6-luna', 'p1', [], []),
        coverage: new CoverageStrategy(10, 2),
        currency: 'RUB',
        locale: 'ru-RU',
    );
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: 10,
        representationId: 1,
        representationHash: new ContentHash(str_repeat('d', 64)),
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: 1,
        expectedAnalysisGeneration: 1,
        requestedReason: 'test',
    );

    $doc = CanonicalEstimateDocument::fromAttached(
        $run,
        [
            'ordinal' => 1,
            'currency' => 'RUB',
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'item',
                'name' => 'Позиция',
                'source_location' => 'p1:r1',
                'resources' => [['resource_type' => 'equipment', 'name' => 'Щит']],
            ]],
            'totals' => [],
        ],
        ['source_blob_sha256' => str_repeat('e', 64), 'remote_job_id' => 'job-1', 'output_hash' => str_repeat('f', 64)],
        1,
        1,
    );

    expect($doc->resources[0]['resource_type'] ?? null)->toBe('equipment');

    expect(fn () => CanonicalEstimateDocument::fromAttached(
        $run,
        [
            'ordinal' => 1,
            'currency' => 'RUB',
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'item',
                'name' => 'Позиция',
                'source_location' => 'p1:r1',
                'resources' => [['resource_type' => 'invalid_type', 'name' => 'Щит']],
            ]],
            'totals' => [],
        ],
        ['source_blob_sha256' => str_repeat('e', 64), 'remote_job_id' => 'job-1', 'output_hash' => str_repeat('f', 64)],
        1,
        1,
    ))->toThrow(InvalidArgumentException::class, 'Unsupported resource_type');
});

test('agelto_attached_estimate_result.v2.schema.json проходит авто-аудит FSM (< 14 KiB, глубина <= 10, 0 запрещённых ключей, CanonicalSchemaValidator)', function (): void {
    $raw = file_get_contents(resource_path('ai/schemas/agelto_attached_estimate_result.v2.schema.json'));
    if ($raw === false) {
        throw new RuntimeException('Не удалось прочитать схему v2.');
    }
    expect(strlen($raw))->toBeLessThan(14_336);

    $definition = CanonicalJson::decodeAssocObject($raw);
    $canonical = new CanonicalSchema($definition);
    $validator = new CanonicalSchemaValidator;
    $validator->assertSchema($canonical);

    $compiler = new OpenAiStrictSchemaCompiler;
    $strict = $compiler->strictify($definition);
    $metrics = $compiler->audit($strict, 14_336);

    expect($metrics['bytes'])->toBeLessThan(14_336)
        ->and($metrics['depth'])->toBe(7)
        ->and($metrics['depth'])->toBeLessThanOrEqual(10);

    // Проверка на запрещённые ключевые слова на всех уровнях исходной v2-схемы.
    $checkNoForbidden = static function (mixed $node) use (&$checkNoForbidden): void {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            expect(in_array((string) $key, OpenAiStrictSchemaCompiler::FORBIDDEN_WIRE_KEYWORDS, true))
                ->toBeFalse("Запрещённое ключевое слово '{$key}' в v2.schema.json");
            $checkNoForbidden($value);
        }
    };
    $checkNoForbidden($definition);

    // Валидация боевого 2026 payload через CanonicalSchemaValidator.
    $samplePayload = CanonicalJson::encode([
        'estimates' => [[
            'ordinal' => 1,
            'estimate_number' => 'ЛСР-02-01-01',
            'currency' => 'RUB',
            'source_sheet_name' => 'ЛСР',
            'source_row_start' => 1,
            'source_row_end' => 45,
            'source_page_start' => 1,
            'source_page_end' => 3,
            'total_amount' => '2846960.00',
            'passport' => [
                'estimate_type' => 'local_estimate',
                'reference' => 'Проект 123',
                'target' => 'construction',
                'form_variant' => 'rim_421_12col',
                'calc_method' => 'resource_index',
                'tax_regime' => 'usn_vat_5',
                'vat_rate' => '5',
                'input_vat_compensation_amount' => '626331.20',
                'base_year' => null,
                'price_level' => 'I кв. 2026 г.',
                'regulatory_base' => 'ФСНБ-2022',
                'regulatory_amendments' => 'Приказ № 55/пр',
                'frsn_date' => '2026-01-10',
                'index_letter' => 'Письмо Минстроя № 100',
                'estimate_guid' => 'guid-123',
                'object_name' => 'Школа № 1',
                'address' => 'г. Москва',
                'software' => 'Гранд-Смета',
                'document_number' => null,
                'document_date' => '2026-02-01',
                'period_start' => null,
                'period_end' => null,
                'contract_number' => null,
                'contract_date' => null,
                'labor_hours_workers' => '120.5',
                'labor_hours_machinists' => '15.0',
                'unit_scale_rub' => 1,
                'rows_expected' => 1,
            ],
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'item',
                'source_position_number' => '1',
                'code' => 'ГЭСН01-01-001-01',
                'name' => 'Монтаж оборудования',
                'unit' => 'шт',
                'quantity' => '1.000',
                'is_deductible' => false,
                'unit_price_base' => null,
                'unit_price_curr' => '1000.00',
                'index_code' => null,
                'index_value' => null,
                'total_price_base' => null,
                'total_price_curr' => '1000.00',
                'work_type_name' => 'Монтаж',
                'vor_formula' => null,
                'vor_project_link' => null,
                'equipment_costs' => ['transport_cost' => '50.00', 'zsr_cost' => '20.00'],
                'modifiers' => [['code' => 'К=1.15', 'value' => '1.15', 'kind' => 'winter']],
                'ks3_amounts' => null,
                'quality' => ['reason' => 'unreadable', 'fields' => ['code']],
                'source_location' => 'ЛСР!A12',
                'resources' => [[
                    'resource_type' => 'equipment',
                    'code' => 'ФССЦ-01',
                    'name' => 'Насос',
                    'unit' => 'шт',
                    'quantity' => '1.000',
                    'is_deductible' => false,
                    'price_base' => null,
                    'price_curr' => '1000.00',
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => '50.00',
                    'zsr_cost' => '20.00',
                ]],
            ]],
            'totals' => [[
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Компенсация входного НДС при УСН',
                'kind' => 'input_vat_compensation',
                'rate' => '22',
                'value' => '626331.20',
                'chapter_number' => null,
                'source_location' => 'ЛСР!F40',
            ]],
        ]],
    ]);

    $validation = $validator->validate($samplePayload, $canonical);
    expect($validation->errors)->toBe([]);
});

test('unit_scale_rub строго ограничен {1, 1000} в DTO и JSON Schema, а TotalKind::Total исключён только из provider-схем', function (): void {
    expect(fn () => EstimatePassport::validateAndCreate(['unit_scale_rub' => 500]))
        ->toThrow(ValidationException::class)
        ->and(fn () => PassportResponse::validateAndCreate(['passport' => ['unit_scale_rub' => 500]]))
        ->toThrow(ValidationException::class)
        ->and(fn () => EstimatePassport::from(['unit_scale_rub' => 500]))
        ->toThrow(InvalidArgumentException::class);

    foreach (['1000', 1.5, true, 500] as $invalidScale) {
        expect(fn () => EstimatePassport::from(['unit_scale_rub' => $invalidScale]))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => EstimatePassport::validateAndCreate(['unit_scale_rub' => $invalidScale]))
            ->toThrow(ValidationException::class)
            ->and(fn () => PassportResponse::from(['passport' => ['unit_scale_rub' => $invalidScale]]))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => PassportResponse::validateAndCreate(['passport' => ['unit_scale_rub' => $invalidScale]]))
            ->toThrow(ValidationException::class);
    }

    $generator = new JsonSchemaGenerator;
    $validator = new CanonicalSchemaValidator;

    foreach ([false, true] as $canonicalFlag) {
        $passportSchema = $generator->generate(EstimatePassport::class, canonical: $canonicalFlag);
        expect(ExtractionFixture::field($passportSchema, 'properties.unit_scale_rub.enum'))->toBe([1, 1000]);

        $schemaObj = new CanonicalSchema($passportSchema);
        expect($validator->validate('{"unit_scale_rub":1}', $schemaObj)->valid())->toBeTrue()
            ->and($validator->validate('{"unit_scale_rub":1000}', $schemaObj)->valid())->toBeTrue()
            ->and($validator->validate('{"unit_scale_rub":500}', $schemaObj)->valid())->toBeFalse();
    }

    $totalsSchema = $generator->generate(TotalsResponse::class, canonical: true);
    $nodeDef = ExtractionFixture::field($totalsSchema, '$defs.App_Dto_Procurement_Analyzers_Estimate_TotalLine');
    expect(ExtractionFixture::field($nodeDef, 'properties.kind.anyOf.0.enum'))->not->toContain('total')
        ->and(TotalKind::tryFrom('total'))->toBe(TotalKind::Total);
});

test('CanonicalEstimateDocument::fromAttached сохраняет KS-3 summary_row и все 3 периода ks3_amounts (rows_extracted = 1)', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();

    $payload = [
        'estimates' => [[
            'ordinal' => 1,
            'estimate_number' => 'КС-3-01',
            'currency' => 'RUB',
            'source_sheet_name' => 'КС-3',
            'source_row_start' => 1,
            'source_row_end' => 20,
            'source_page_start' => 1,
            'source_page_end' => 1,
            'total_amount' => '150000.00',
            'passport' => [
                'estimate_type' => 'ks3',
                'reference' => 'Договор № 17',
                'target' => 'construction',
                'form_variant' => 'ks3_okud_0322001',
                'calc_method' => null,
                'tax_regime' => 'osno_vat_22',
                'vat_rate' => '22',
                'input_vat_compensation_amount' => null,
                'base_year' => null,
                'price_level' => null,
                'regulatory_base' => null,
                'regulatory_amendments' => null,
                'frsn_date' => null,
                'index_letter' => null,
                'estimate_guid' => null,
                'object_name' => 'Корпус А',
                'address' => null,
                'software' => '1С:Смета',
                'document_number' => '1',
                'document_date' => '2026-03-31',
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-31',
                'contract_number' => '17-СМ',
                'contract_date' => '2026-01-10',
                'labor_hours_workers' => null,
                'labor_hours_machinists' => null,
                'unit_scale_rub' => 1,
                'rows_expected' => 1,
            ],
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'summary_row',
                'source_position_number' => '1',
                'code' => null,
                'name' => 'Всего работ и затрат, включаемых в стоимость работ',
                'unit' => null,
                'quantity' => null,
                'is_deductible' => false,
                'unit_price_base' => null,
                'unit_price_curr' => null,
                'index_code' => null,
                'index_value' => null,
                'total_price_base' => null,
                'total_price_curr' => '150000.00',
                'work_type_name' => null,
                'vor_formula' => null,
                'vor_project_link' => null,
                'equipment_costs' => null,
                'modifiers' => [],
                'ks3_amounts' => [
                    'since_start' => '500000.00',
                    'since_year_start' => '320000.00',
                    'reporting_period' => '150000.00',
                ],
                'quality' => null,
                'source_location' => 'КС-3!A15',
                'resources' => [],
            ]],
            'totals' => [],
        ]],
    ];

    $validated = $contract->validate(CanonicalJson::encode($payload), $schema);

    $recipe = new AnalysisRecipe(
        preparationHash: new ContentHash(str_repeat('a', 64)),
        analyzerVersion: 'v2',
        tasks: new TaskManifest([new TaskSnapshot(TaskPurpose::Rows, new PromptSnapshot('sys', 1), $schema)]),
        llm: new PinnedLlmContext('openai', 'acc', 'v1', 'gpt-6-luna', 'p1', [], []),
        coverage: new CoverageStrategy(10, 2),
        currency: 'RUB',
        locale: 'ru-RU',
    );
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: 11,
        representationId: 1,
        representationHash: new ContentHash(str_repeat('d', 64)),
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: 1,
        expectedAnalysisGeneration: 1,
        requestedReason: 'ks3-test',
    );

    $doc = CanonicalEstimateDocument::fromAttached(
        $run,
        $validated['estimates'][0],
        ['source_blob_sha256' => str_repeat('e', 64), 'remote_job_id' => 'job-ks3', 'output_hash' => str_repeat('f', 64)],
        1,
        1,
    );

    expect($doc->header['rows_extracted'] ?? null)->toBe(1)
        ->and($doc->items)->toHaveCount(1)
        ->and(CanonicalJson::decodeAssocObject(Assert::string($doc->items[0]['columns']['attributes'] ?? null)))->toBe([
            'amount_reporting_period' => '150000.00',
            'amount_since_start' => '500000.00',
            'amount_since_year_start' => '320000.00',
        ]);
});

test('EstimateRow и RowAttributes мапят quantity_formula в vor_formula на границе контракта', function (): void {
    $fromDto = EstimateRow::from([
        'row_index' => 1,
        'row_type' => 'item',
        'name' => 'Земляные работы',
        'quantity_formula' => '10*2.5',
    ]);
    $validatedDto = EstimateRow::validateAndCreate([
        'row_index' => 1,
        'row_type' => 'item',
        'name' => 'Земляные работы',
        'quantity_formula' => '10*2.5',
    ]);

    expect($fromDto->attributes?->vor_formula)->toBe('10*2.5')
        ->and($validatedDto->attributes?->vor_formula)->toBe('10*2.5')
        ->and(EstimateAttributes::rowAttributes($validatedDto->attributes))
        ->toBe(['vor_formula' => '10*2.5']);
});
