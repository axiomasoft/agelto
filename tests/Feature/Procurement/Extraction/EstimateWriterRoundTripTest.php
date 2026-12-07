<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\RowAttributes;
use App\Dto\Procurement\Analyzers\Estimate\RowModifier;
use App\Dto\Procurement\Analyzers\Estimate\RowResource;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource;
use App\Models\Procurement\Estimate\Total;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Publication\EstimateWriter;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;

function createPersistedRunForWriterTest(int $ordinal): AnalysisRunSnapshot
{
    $version = DocumentVersion::factory()->create()->refresh();
    $document = $version->document()->firstOrFail();
    $document->forceFill(['current_version_id' => $version->id, 'head_generation' => 1])->save();
    $recipe = AiFixtures::recipe();
    $repHash = ContentHash::of('writer-roundtrip-rep-'.$ordinal);
    $domainId = ProcessUuid::random()->value;
    $blobId = ProcessUuid::random()->value;
    $objectKey = 'roundtrip/'.$ordinal.'.txt';

    DB::statement(
        'INSERT INTO prc_storage_domains (id, domain_key, capacity_bytes, high_watermark_bytes, accounted_durable_bytes, policy_version)
         VALUES (?::uuid, ?, 1048576, 900000, 128, 1)',
        [$domainId, 'roundtrip-domain-'.$ordinal],
    );

    DB::statement(
        "INSERT INTO prc_document_blobs (id, storage_domain_id, content_hash, disk, object_key, size_bytes, verified_at)
         VALUES (?::uuid, ?::uuid, decode(?, 'hex'), 'local', ?, 128, clock_timestamp())",
        [$blobId, $domainId, $repHash->hex, $objectKey],
    );

    $repId = (int) DB::selectOne(
        "INSERT INTO prc_document_representations
            (document_version_id, kind, blob_id, preparation_recipe_hash, content_hash, range_key, tool_version,
             coverage_manifest, coverage_manifest_schema_version, storage_path, disk, size_bytes, mime, generated_at, created_at, updated_at)
         VALUES (?, 'text', ?::uuid, decode(?, 'hex'), decode(?, 'hex'), 'full', 'fixture/1', '{}'::jsonb, 1,
                 ?, 'local', 128, 'text/plain', clock_timestamp(), clock_timestamp(), clock_timestamp())
         RETURNING id",
        [$version->id, $blobId, $recipe->preparationHash->hex, $repHash->hex, $objectKey],
    )->id;

    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $repHash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: 1,
        expectedAnalysisGeneration: (int) ($version->analysis_generation ?? 0) + 1,
        requestedReason: 'writer-roundtrip-'.$ordinal,
    );

    app(ProcessTransaction::class)->run(static function () use ($run): void {
        app(AnalysisRepository::class)->storeRunLocked($run);
    });

    return $run;
}

test('EstimateWriter сохраняет в PostgreSQL 19 все 2026-поля из attached и stitched контрактов без потерь', function (): void {
    $run = createPersistedRunForWriterTest(1);
    $writer = app(EstimateWriter::class);

    $attachedEstimate = [
        'ordinal' => 1,
        'estimate_number' => 'ЛСР-2026-01',
        'currency' => 'RUB',
        'source_sheet_name' => 'ЛСР',
        'source_row_start' => 1,
        'source_row_end' => 45,
        'source_page_start' => 1,
        'source_page_end' => 3,
        'total_amount' => '2846960.00',
        'passport' => [
            'estimate_type' => 'local_estimate',
            'form_variant' => 'rim_421_12col',
            'calc_method' => 'resource_index',
            'tax_regime' => 'usn_vat_5',
            'vat_rate' => '5',
            'input_vat_compensation_amount' => '626331.20',
            'base_year' => 2022,
            'price_level' => 'I кв. 2026 г.',
            'regulatory_base' => 'ФСНБ-2022',
            'regulatory_amendments' => 'Приказ № 55/пр',
            'frsn_date' => '2026-01-10',
            'index_letter' => 'Письмо Минстроя № 100',
            'estimate_guid' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'object_name' => 'Школа № 1',
            'address' => 'г. Москва',
            'software' => 'Гранд-Смета',
            'document_number' => 'КС-2-1',
            'document_date' => '2026-02-01',
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'contract_number' => '17-СМ-0042',
            'contract_date' => '2026-01-15',
            'labor_hours_workers' => '120.5',
            'labor_hours_machinists' => '15.0',
            'unit_scale_rub' => 1000,
            'rows_expected' => 1,
        ],
        'rows' => [
            [
                'row_index' => 1,
                'row_type' => 'section_header',
                'source_position_number' => null,
                'code' => null,
                'name' => 'Раздел 1',
                'unit' => null,
                'quantity' => null,
                'is_deductible' => false,
                'unit_price_base' => null,
                'unit_price_curr' => null,
                'index_code' => null,
                'index_value' => null,
                'total_price_base' => null,
                'total_price_curr' => null,
                'work_type_name' => null,
                'vor_formula' => null,
                'vor_project_link' => null,
                'equipment_costs' => null,
                'modifiers' => [],
                'ks3_amounts' => null,
                'quality' => null,
                'source_location' => 'ЛСР!A1',
                'resources' => [],
            ],
            [
                'row_index' => 2,
                'row_type' => 'item',
                'source_position_number' => '1.1',
                'code' => 'ФССЦ-01',
                'name' => 'Демонтаж насосного оборудования',
                'unit' => 'шт',
                'quantity' => '2.000',
                'is_deductible' => true,
                'unit_price_base' => '500.00',
                'unit_price_curr' => '1000.00',
                'index_code' => 'ИПР-69',
                'index_value' => '2.000000',
                'total_price_base' => '1000.00',
                'total_price_curr' => '2000.00',
                'work_type_name' => 'Монтажные работы',
                'vor_formula' => '2*1.0',
                'vor_project_link' => 'Лист ОВ-12',
                'equipment_costs' => ['transport_cost' => '150.25', 'zsr_cost' => '45.50'],
                'modifiers' => [['code' => 'К=1.15', 'value' => '1.15', 'kind' => 'winter']],
                'ks3_amounts' => null,
                'quality' => ['reason' => 'unreadable', 'fields' => ['code']],
                'source_location' => 'ЛСР!A12',
                'resources' => [
                    [
                        'resource_type' => 'equipment',
                        'code' => 'ОБ-10',
                        'name' => 'Насос ЦНС',
                        'unit' => 'шт',
                        'quantity' => '2.000',
                        'is_deductible' => true,
                        'price_base' => '400.00',
                        'price_curr' => '800.00',
                        'index_code' => 'ИПР-69',
                        'index_value' => '2.000000',
                        'transport_cost' => '150.25',
                        'zsr_cost' => '45.50',
                    ],
                ],
            ],
        ],
        'totals' => [
            [
                'node_id' => 't_comp',
                'parent_id' => null,
                'label' => 'Компенсация входного НДС при УСН',
                'kind' => 'input_vat_compensation',
                'rate' => '22.000000',
                'value' => '626331.20',
                'chapter_number' => 2,
                'source_location' => 'ЛСР!F40',
            ],
        ],
    ];

    $attachedDoc = CanonicalEstimateDocument::fromAttached(
        $run,
        $attachedEstimate,
        ['source_blob_sha256' => str_repeat('a', 64), 'remote_job_id' => 'job-rt-1', 'output_hash' => str_repeat('b', 64)],
        null,
        null,
    );

    app(ProcessTransaction::class)->run(static function () use ($writer, $attachedDoc): void {
        $writer->writeEstimate($attachedDoc);
    });

    $savedEstimate = Estimate::query()->where('analysis_run_id', $run->id->value)->where('ordinal', 1)->sole();
    expect($savedEstimate->tax_regime)->toBe(TaxRegime::UsnVat5)
        ->and($savedEstimate->calc_method)->toBe(CalcMethod::ResourceIndex)
        ->and($savedEstimate->base_year)->toBe(2022)
        ->and($savedEstimate->regulatory_base)->toBe('ФСНБ-2022')
        ->and($savedEstimate->rows_expected)->toBeNull()
        ->and($savedEstimate->source_row_start)->toBe(1)
        ->and($savedEstimate->source_row_end)->toBe(45)
        ->and($savedEstimate->passport?->toArray())->toMatchArray([
            'type' => 'local_estimate',
            'form_variant' => 'rim_421_12col',
            'tax_regime' => 'usn_vat_5',
            'vat_rate' => '5',
            'input_vat_compensation_amount' => '626331.20',
            'frsn_date' => '2026-01-10',
            'estimate_guid' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'regulatory_amendments' => 'Приказ № 55/пр',
            'index_letter' => 'Письмо Минстроя № 100',
            'unit_scale_rub' => 1000,
        ]);

    $savedItem = Item::query()->where('estimate_id', $savedEstimate->id)->sole();
    expect($savedItem->workType?->title)->toBe('Монтажные работы')
        ->and($savedItem->index_code)->toBe('ИПР-69')
        ->and($savedItem->index_value)->toBe('2.000000')
        ->and($savedItem->attributes?->toArray())->toMatchArray([
            'is_deductible' => true,
            'vor_formula' => '2*1.0',
            'vor_project_link' => 'Лист ОВ-12',
            'equipment_transport_cost' => '150.25',
            'equipment_zsr_cost' => '45.50',
        ])
        ->and($savedItem->quality?->toArray())->toBe(['model' => ['fields' => ['code'], 'reason' => 'unreadable']]);

    $savedResource = Resource::query()->where('item_id', $savedItem->id)->sole();
    expect($savedResource->resource_type)->toBe(ResourceType::Equipment)
        ->and($savedResource->is_deductible)->toBeTrue()
        ->and($savedResource->transport_cost)->toBe('150.2500')
        ->and($savedResource->zsr_cost)->toBe('45.5000');

    $savedTotal = Total::query()->where('estimate_id', $savedEstimate->id)->sole();
    expect($savedTotal->kind)->toBe(TotalKind::InputVatCompensation)
        ->and($savedTotal->rate)->toBe('22.000000')
        ->and($savedTotal->chapter_number)->toBe(2)
        ->and($savedTotal->amount)->toBe('626331.20');

    // Также проверяем путь fromStitched -> EstimateWriter (ordinal 2).
    $stitchedRun = createPersistedRunForWriterTest(2);
    $range = new RowRange(0, 1);
    $window = new AnalysisWindowSnapshot(ProcessUuid::random(), $stitchedRun, 'rows:0:1', $range, 2, ['p0:r0' => 0]);
    $plan = new AnalysisWindowPlan($stitchedRun, 2, $range, [$window]);
    $chunkId = ProcessUuid::random();

    $stitchedEstimate = new StitchedEstimate(
        plan: $plan,
        rows: [
            new AnchoredEstimateRow(
                estimate_ordinal: 2,
                source_anchor: 'p0:r0',
                page_index: 0,
                row: new EstimateRow(
                    row_index: 0,
                    row_type: RowType::Item,
                    name: 'ВОР позиция с вычитанием',
                    unit: 'шт',
                    quantity: '3.000',
                    resources: [
                        new RowResource(
                            resource_type: ResourceType::Equipment,
                            name: 'Трансформатор',
                            is_deductible: true,
                            transport_cost: '99.10',
                            zsr_cost: '12.30',
                        ),
                    ],
                    attributes: new RowAttributes(
                        modifiers: [new RowModifier(name: 'К=1.2', kind: ModifierKind::Correction, value: '1.2')],
                        is_deductible: true,
                        vor_formula: '3*1',
                        vor_project_link: 'Лист ЭС-2',
                        equipment_transport_cost: '99.10',
                        equipment_zsr_cost: '12.30',
                    ),
                ),
            ),
        ],
        totals: [
            new FlatTotalNode(
                estimate_ordinal: 2,
                node_id: 'n_grand',
                parent_id: null,
                source_anchor: 'p0:r0',
                label: 'Всего с НДС',
                value: '5000.00',
                kind: TotalKind::GrandTotal,
                rate: '22.000000',
                chapter_number: 4,
            ),
        ],
        rowChunks: ['p0:r0' => [$chunkId]],
        totalChunks: ['n_grand' => [$chunkId]],
    );

    $stitchedDoc = CanonicalEstimateDocument::fromStitched($stitchedEstimate, null, null);
    app(ProcessTransaction::class)->run(static function () use ($writer, $stitchedDoc): void {
        $writer->writeEstimate($stitchedDoc);
    });

    $stitchedSaved = Estimate::query()->where('analysis_run_id', $stitchedRun->id->value)->sole();
    $stitchedItem = Item::query()->where('estimate_id', $stitchedSaved->id)->sole();
    $stitchedResource = Resource::query()->where('item_id', $stitchedItem->id)->sole();
    $stitchedTotal = Total::query()->where('estimate_id', $stitchedSaved->id)->sole();

    expect($stitchedItem->attributes?->toArray())->toMatchArray([
        'is_deductible' => true,
        'vor_formula' => '3*1',
        'vor_project_link' => 'Лист ЭС-2',
        'equipment_transport_cost' => '99.10',
        'equipment_zsr_cost' => '12.30',
    ])->and($stitchedResource->is_deductible)->toBeTrue()
        ->and($stitchedResource->transport_cost)->toBe('99.1000')
        ->and($stitchedResource->zsr_cost)->toBe('12.3000')
        ->and($stitchedTotal->kind)->toBe(TotalKind::GrandTotal)
        ->and($stitchedTotal->rate)->toBe('22.000000')
        ->and($stitchedTotal->chapter_number)->toBe(4);
});
