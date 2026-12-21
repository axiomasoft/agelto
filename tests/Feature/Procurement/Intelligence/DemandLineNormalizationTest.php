<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateItemRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateResourceRecord;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource as EstimateResourceModel;
use App\Models\Procurement\Estimate\Section;
use App\Models\Procurement\Estimate\WorkType;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Services\Procurement\Intelligence\Demand\DemandLedgerBuilder;
use App\Services\Procurement\Intelligence\Demand\DemandRegistryExporter;
use App\Services\Procurement\Intelligence\Demand\EstimateDuplicateClusterBuilder;
use App\Services\Procurement\Intelligence\Demand\QuantityNormalizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\ProcessCore\AiUiFixtures;

use function Pest\Laravel\actingAs;

/**
 * Создаёт валидный опубликованный `prc_analysis_runs` и representation для версии документа,
 * чтобы проверить вывод `source_format` и `estimate_level` из реальных колонок БД.
 *
 * @param  array<string, mixed>|null  $reprMeta
 * @param  array<string, mixed>|null  $screeningResult
 */
function attachPublishedRunWithMeta(
    string $seedRunId,
    DocumentVersion $version,
    string $reprKind = 'text_grid',
    ?array $reprMeta = null,
    ?string $analysisTrack = null,
    ?array $screeningResult = null,
): string {
    $runTpl = DB::table('prc_analysis_runs as r')
        ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
        ->where('r.id', $seedRunId)
        ->selectRaw("r.representation_id, encode(r.representation_hash, 'hex') AS rep_hash_hex, d.recipe_json")
        ->sole();
    $repr = DB::table('prc_document_representations')
        ->where('id', $runTpl->representation_id)
        ->selectRaw("blob_id, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest")
        ->sole();

    $reprId = (int) DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $version->id,
        'blob_id' => $repr->blob_id,
        'kind' => $reprKind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$repr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$repr->content_hex}', 'hex')"),
        'size_bytes' => $repr->size_bytes,
        'mime' => $repr->mime,
        'disk' => $repr->disk,
        'storage_path' => $repr->storage_path,
        'tool_version' => $repr->tool_version,
        'coverage_manifest' => $repr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => $reprMeta !== null ? json_encode($reprMeta, JSON_THROW_ON_ERROR) : null,
        'generated_at' => now(),
        'created_at' => now(),
    ]);

    $runId = (string) Str::uuid7();
    $recipeHashHex = hash('sha256', 'demand-run-'.$runId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'recipe_json' => $runTpl->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $runId,
        'document_version_id' => $version->id,
        'representation_id' => $reprId,
        'representation_hash' => DB::raw("decode('{$runTpl->rep_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'demand_test',
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode('".hash('sha256', 'demand-pub-'.$runId)."', 'hex')"),
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
        'analysis_track' => $analysisTrack,
        'screening_result' => $screeningResult !== null ? json_encode($screeningResult, JSON_THROW_ON_ERROR) : null,
        'screening_result_schema_version' => $screeningResult !== null ? 1 : null,
        'screening_disposition' => $screeningResult !== null ? 'extract' : null,
    ]);

    DB::table('prc_document_versions')
        ->where('id', $version->id)
        ->update([
            'current_analysis_run_id' => $runId,
            'published_analysis_run_id' => $runId,
        ]);

    return $runId;
}

test('AC-1: QuantityNormalizer детерминированно нормализует через CanonicalUnit, предотвращает двойное умножение, исключает is_deductible и запрещает сложение несовместимых единиц', function (): void {
    $normalizer = new QuantityNormalizer;

    // 1. Классический пример S05: 0,04 × 100 шт = 4 шт (множитель применяется ровно один раз, не 400!)
    $scaled = $normalizer->normalize(
        quantity: '0,04',
        unitRaw: '100 шт',
        unitBase: 'шт',
        unitMultiplier: '100',
    );
    expect($scaled->canonicalUnitCode)->toBe('796')
        ->and($scaled->declaredMultiplier)->toBe('100')
        ->and($scaled->appliedMultiplier)->toBe('100')
        ->and($scaled->valueInCanonicalUnit)->toBe('4')
        ->and($scaled->valueSi)->toBe('4')
        ->and($scaled->basis)->toBe(QuantityBasis::ScaledUnit)
        ->and($scaled->isSummable)->toBeTrue()
        ->and($scaled->isDeductible)->toBeFalse();

    // Повторная нормализация уже приведённого результата идемпотентна (4, а не 400).
    $reNormalized = $normalizer->reNormalize($scaled);
    expect($reNormalized->valueInCanonicalUnit)->toBe('4')
        ->and($reNormalized->appliedMultiplier)->toBe('1')
        ->and($reNormalized->alreadyNormalizedToBase)->toBeTrue();

    // 2. Негатив: уже приведённое quantity к unit_base (explicit flag и validator unit_multiplier_mismatch) НЕ умножается повторно.
    $alreadyBase = $normalizer->normalize(
        quantity: '4',
        unitRaw: '100 шт',
        unitBase: 'шт',
        unitMultiplier: '100',
        alreadyNormalizedToBase: true,
    );
    expect($alreadyBase->valueInCanonicalUnit)->toBe('4')
        ->and($alreadyBase->appliedMultiplier)->toBe('1')
        ->and($alreadyBase->basis)->toBe(QuantityBasis::Physical);

    $mismatchItem = new DemandEstimateItemRecord(
        id: 10,
        estimateId: 1,
        sectionId: null,
        sectionTitle: null,
        workTypeId: null,
        workTypeTitle: null,
        rowIndex: 1,
        sourcePositionNumber: '1',
        code: 'ФССЦ-01',
        name: 'Насос',
        unit: '100 шт',
        unitBase: 'шт',
        unitMultiplier: '100',
        quantity: '4',
        unitPriceBase: null,
        unitPriceCurr: null,
        totalPriceBase: null,
        totalPriceCurr: null,
        quality: ['validator' => ['reasons' => ['unit_multiplier_mismatch'], 'notes' => []]],
    );
    $mismatchQty = $normalizer->normalizeItem($mismatchItem);
    expect($mismatchQty->valueInCanonicalUnit)->toBe('4')
        ->and($mismatchQty->appliedMultiplier)->toBe('1')
        ->and($mismatchQty->alreadyNormalizedToBase)->toBeTrue();

    // 3. Негатив: норма расхода ресурса без доказательства итога НЕ умножается вслепую на объём работы.
    $unprovenRate = $normalizer->normalize(
        quantity: '0.025',
        unitRaw: 'т',
        basis: QuantityBasis::PerWorkUnitRate,
        parentWorkQuantity: '100',
        rateBasisProven: false,
    );
    expect($unprovenRate->isSummable)->toBeFalse()
        ->and($unprovenRate->valueInCanonicalUnit)->toBeNull()
        ->and($unprovenRate->valueSi)->toBeNull()
        ->and($unprovenRate->exclusionReason)->toBe('unproven_consumption_rate');

    // С явным доказательством базы расхода расчёт выполняется точно в BCMath (0.025 * 100 = 2.5 т = 2500 кг).
    $provenRate = $normalizer->normalize(
        quantity: '0.025',
        unitRaw: 'т',
        basis: QuantityBasis::PerWorkUnitRate,
        parentWorkQuantity: '100',
        rateBasisProven: true,
    );
    expect($provenRate->isSummable)->toBeTrue()
        ->and($provenRate->valueInCanonicalUnit)->toBe('2.5')
        ->and($provenRate->valueSi)->toBe('2500');

    // 4. Негатив: несовместимые единицы (м² vs м³, шт vs компл) не складываются.
    $areaM2 = $normalizer->normalize('10', 'м²');
    $volumeM3 = $normalizer->normalize('5', 'м³');
    $pcs = $normalizer->normalize('4', 'шт');
    $sets = $normalizer->normalize('2', 'компл');

    expect($normalizer->canAdd($areaM2, $volumeM3))->toBeFalse()
        ->and($normalizer->tryAdd($areaM2, $volumeM3))->toBeNull()
        ->and($normalizer->canAdd($pcs, $sets))->toBeFalse()
        ->and($normalizer->tryAdd($pcs, $sets))->toBeNull();

    expect(fn () => $normalizer->add($areaM2, $volumeM3))->toThrow(InvalidArgumentException::class);
    expect(fn () => $normalizer->add($pcs, $sets))->toThrow(InvalidArgumentException::class);

    // Совместимые единицы одной размерности (кг + т) складываются точно через SI (500 кг + 1.5 т = 2000 кг).
    $kg = $normalizer->normalize('500', 'кг');
    $ton = $normalizer->normalize('1.5', 'т');
    $massSum = $normalizer->add($kg, $ton);
    expect($massSum->valueInCanonicalUnit)->toBe('2000')
        ->and($massSum->valueSi)->toBe('2000')
        ->and($massSum->baseSiUnit)->toBe('kg');

    // 5. Негатив: is_deductible=true (и на ресурсе, и в item.attributes->>'is_deductible') исключён из положительной поставки.
    $deductibleItem = new DemandEstimateItemRecord(
        id: 20,
        estimateId: 1,
        sectionId: null,
        sectionTitle: null,
        workTypeId: null,
        workTypeTitle: null,
        rowIndex: 2,
        sourcePositionNumber: '2',
        code: 'ФССЦ-02',
        name: 'Вычитаемый кабель',
        unit: 'м',
        unitBase: 'м',
        unitMultiplier: '1',
        quantity: '30',
        unitPriceBase: null,
        unitPriceCurr: null,
        totalPriceBase: null,
        totalPriceCurr: null,
        attributes: ['is_deductible' => true],
    );
    $deductibleItemQty = $normalizer->normalizeItem($deductibleItem);
    expect($deductibleItemQty->isDeductible)->toBeTrue()
        ->and($deductibleItemQty->isSummable)->toBeFalse()
        ->and($deductibleItemQty->exclusionReason)->toBe('deductible')
        ->and($normalizer->canAdd($pcs, $deductibleItemQty))->toBeFalse();

    $deductibleResource = new DemandEstimateResourceRecord(
        id: 30,
        itemId: 10,
        resourceType: ResourceType::Material,
        isDeductible: true,
        code: 'МАТ-1',
        name: 'Исключаемый материал',
        unit: 'шт',
        unitBase: 'шт',
        unitMultiplier: '1',
        quantity: '12',
        priceBase: null,
        priceCurr: null,
        transportCost: null,
        zsrCost: null,
    );
    $deductibleResQty = $normalizer->normalizeResource($deductibleResource);
    expect($deductibleResQty->isDeductible)->toBeTrue()
        ->and($deductibleResQty->isSummable)->toBeFalse()
        ->and($deductibleResQty->exclusionReason)->toBe('deductible')
        ->and($normalizer->canAdd($pcs, $deductibleResQty))->toBeFalse();
});

test('AC-2: кластер дублей выбирает канон по приоритету форматов, выносит осиротевший duplicate_of_estimate_id в disputed и не складывает ССР/ОС/ЛСР/ВОР/дефектовку/offer_example', function (): void {
    [, $seedRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['currency' => 'RUB']);

    // 1. Кластер дублей одной ЛСР: pdf_ocr, pdf_text, xlsx, gsfx, gge (победить обязан gge!)
    $docPdfOcr = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01-скан.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verPdfOcr = DocumentVersion::factory()->for($docPdfOcr)->create();
    $runPdfOcr = attachPublishedRunWithMeta($seedRun->id, $verPdfOcr, 'text', ['ocr_page_ratio' => 0.9], 'track_2b_vision');
    $estPdfOcr = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $runPdfOcr,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verPdfOcr->id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '100000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate', 'form_variant' => 'rim_421_12col'],
    ]);

    $docGge = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01.gge',
        'extension' => 'gge',
        'status' => DocumentStatus::Prepared,
    ]);
    $verGge = DocumentVersion::factory()->for($docGge)->create();
    $runGge = attachPublishedRunWithMeta($seedRun->id, $verGge, 'structured_xml', [], 'track_1_native');
    $estGge = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $runGge,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verGge->id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '100000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate', 'form_variant' => 'rim_421_12col'],
    ]);

    $docXlsx = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verXlsx = DocumentVersion::factory()->for($docXlsx)->create();
    $runXlsx = attachPublishedRunWithMeta($seedRun->id, $verXlsx, 'text_grid', [], 'track_2a_hybrid_excel');
    $estXlsx = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $runXlsx,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verXlsx->id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '100000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'duplicate_of_estimate_id' => $estGge->id,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate'],
    ]);

    // Позиция + ресурсы в каноническом GGE (и дублирующая позиция в PDF/XLSX, которые не должны удвоить объём!)
    $wt = WorkType::factory()->for($estGge)->create(['title' => 'Монтаж насосов']);
    $sec = Section::factory()->for($estGge)->create(['title' => 'Раздел 1']);
    $ggeItem = Item::factory()->for($estGge)->create([
        'section_id' => $sec->id,
        'work_type_id' => $wt->id,
        'row_index' => 1,
        'source_position_number' => '1',
        'code' => 'ФЕР07-01',
        'name' => 'Монтаж насосного агрегата',
        'unit' => '100 шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '100',
        'quantity' => '0.04',
        'total_price_curr' => '100000.00',
    ]);
    // Материал к поставке (4 шт через 0.04 * 100) + вычитаемый ресурс (10 шт, обязан исключиться!) + норма расхода без доказательства
    EstimateResourceModel::factory()->for($ggeItem)->create([
        'resource_type' => ResourceType::Equipment,
        'is_deductible' => false,
        'code' => 'ОБ-01',
        'name' => 'Насос центробежный',
        'unit' => '100 шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '100',
        'quantity' => '0.04',
    ]);
    EstimateResourceModel::factory()->for($ggeItem)->create([
        'resource_type' => ResourceType::Material,
        'is_deductible' => true,
        'code' => 'МАТ-DED',
        'name' => 'Исключённый патрубок',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '10',
    ]);
    EstimateResourceModel::factory()->for($ggeItem)->create([
        'resource_type' => ResourceType::Material,
        'is_deductible' => false,
        'code' => 'МАТ-M2',
        'name' => 'Изоляция листовая',
        'unit' => 'м²',
        'unit_base' => 'м²',
        'unit_multiplier' => '1',
        'quantity' => '25',
    ]);
    EstimateResourceModel::factory()->for($ggeItem)->create([
        'resource_type' => ResourceType::Material,
        'is_deductible' => false,
        'code' => 'МАТ-RATE',
        'name' => 'Раствор по норме расхода',
        'unit' => 'м³',
        'unit_base' => 'м³',
        'unit_multiplier' => '1',
        'quantity' => '0.05',
        'analysis_provenance' => json_encode(['quantity_basis' => 'per_work_unit_rate', 'rate_basis_proven' => false], JSON_THROW_ON_ERROR),
        'analysis_provenance_schema_version' => 1,
    ]);

    // В PDF-дубле тоже есть тот же насос — не должен попасть в итоговую сумму поставки!
    $pdfItem = Item::factory()->for($estPdfOcr)->create([
        'row_index' => 1,
        'code' => 'ФЕР07-01',
        'name' => 'Монтаж насосного агрегата',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '4',
    ]);
    EstimateResourceModel::factory()->for($pdfItem)->create([
        'resource_type' => ResourceType::Equipment,
        'is_deductible' => false,
        'code' => 'ОБ-01',
        'name' => 'Насос центробежный',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '4',
    ]);

    // 2. Осиротевший duplicate_of_estimate_id #1: указывает на удалённый/скрытый (removed_at) канон!
    $removedCanonDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Удалённый канон.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
        'removed_at' => now(),
    ]);
    $removedCanonVer = DocumentVersion::factory()->for($removedCanonDoc)->create();
    $removedCanonEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $removedCanonVer->id,
        'estimate_number' => 'ЛСР-DEL',
        'total_amount' => '77777.00',
        'currency' => 'RUB',
        'passport' => ['type' => 'local_estimate'],
    ]);

    $orphanDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-сирота.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $orphanVer = DocumentVersion::factory()->for($orphanDoc)->create();
    $orphanEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $orphanVer->id,
        'estimate_number' => 'ЛСР-ORPHAN',
        'total_amount' => '77777.00',
        'currency' => 'RUB',
        'duplicate_of_estimate_id' => $removedCanonEst->id,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate'],
    ]);
    Item::factory()->for($orphanEst)->create([
        'row_index' => 1,
        'code' => 'ФССЦ-99',
        'name' => 'Позиция сироты',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '50',
    ]);

    // 3. Осиротевший duplicate_of_estimate_id #2: self-reference (указывает сам на себя!)
    $selfRefDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-selfref.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $selfRefVer = DocumentVersion::factory()->for($selfRefDoc)->create();
    $selfRefEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $selfRefVer->id,
        'estimate_number' => 'ЛСР-SELF',
        'total_amount' => '33333.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate'],
    ]);
    DB::table('prc_estimates')->where('id', $selfRefEst->id)->update(['duplicate_of_estimate_id' => $selfRefEst->id]);

    // 4. ССР (Summary) + ОС (Object) + ВОР (Vor) + Дефектная ведомость (DefectList) + КАЦ/КП (OfferExample)
    $nonAdditiveSpecs = [
        ['title' => 'ССР.xlsx', 'ext' => 'xlsx', 'num' => 'ССР-01', 'amount' => '500000.00', 'passport' => ['type' => 'summary_estimate'], 'item_code' => 'ФССЦ-SSR', 'item_qty' => '100'],
        ['title' => 'ОС.xlsx', 'ext' => 'xlsx', 'num' => 'ОС-01', 'amount' => '250000.00', 'passport' => ['type' => 'object_estimate'], 'item_code' => 'ФССЦ-OS', 'item_qty' => '100'],
        ['title' => 'ВОР.xlsx', 'ext' => 'xlsx', 'num' => 'ВОР-01', 'amount' => '180000.00', 'passport' => ['type' => 'vor', 'form_variant' => 'vor_3_01'], 'item_code' => 'ФССЦ-VOR', 'item_qty' => '100'],
        ['title' => 'Дефектовка.xlsx', 'ext' => 'xlsx', 'num' => 'ДЕФ-01', 'amount' => '90000.00', 'passport' => ['type' => 'defect_list'], 'item_code' => 'ФССЦ-DEF', 'item_qty' => '100'],
        ['title' => 'КП-поставщика.pdf', 'ext' => 'pdf', 'num' => 'КП-01', 'amount' => '45000.00', 'passport' => ['type' => 'commercial'], 'item_code' => 'ФССЦ-KP', 'item_qty' => '100'],
    ];

    foreach ($nonAdditiveSpecs as $spec) {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $spec['title'],
            'extension' => $spec['ext'],
            'status' => DocumentStatus::Prepared,
        ]);
        $ver = DocumentVersion::factory()->for($doc)->create();
        $est = Estimate::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'document_version_id' => $ver->id,
            'estimate_number' => $spec['num'],
            'total_amount' => $spec['amount'],
            'currency' => 'RUB',
            'validation_status' => EstimateValidationStatus::Valid->value,
            'passport' => $spec['passport'],
        ]);
        $item = Item::factory()->for($est)->create([
            'row_index' => 1,
            'code' => $spec['item_code'],
            'name' => 'Позиция '.$spec['num'],
            'unit' => 'шт',
            'unit_base' => 'шт',
            'unit_multiplier' => '1',
            'quantity' => $spec['item_qty'],
        ]);
        EstimateResourceModel::factory()->for($item)->create([
            'resource_type' => ResourceType::Equipment,
            'is_deductible' => false,
            'code' => 'ОБ-'.$spec['num'],
            'name' => 'Оборудование из '.$spec['num'],
            'unit' => 'шт',
            'unit_base' => 'шт',
            'unit_multiplier' => '1',
            'quantity' => $spec['item_qty'],
        ]);
    }

    $ledger = app(DemandLedgerBuilder::class)->buildForProcurement($procurement->id);

    // Проверяем выбор канона в кластере ЛСР-01: победил gge, а xlsx и pdf_ocr — дубли!
    $lsrCluster = $ledger->clusterForEstimate($estGge->id);
    expect($lsrCluster)->not->toBeNull()
        ->and($lsrCluster->status)->toBe(DuplicateClusterStatus::Canonical)
        ->and($lsrCluster->canonicalEstimateId)->toBe($estGge->id)
        ->and($lsrCluster->canonicalFormat)->toBe(EstimateSourceFormat::GgeXml)
        ->and($lsrCluster->duplicateEstimateIds)->toContain($estXlsx->id)
        ->and($lsrCluster->duplicateEstimateIds)->toContain($estPdfOcr->id)
        ->and($lsrCluster->statusFor($estPdfOcr->id))->toBe(DuplicateClusterStatus::Duplicate);

    // Проверяем вывод формата источника для pdf_ocr из repr.meta->>'ocr_page_ratio'
    $pdfSource = collect($ledger->sources)->firstWhere('id', $estPdfOcr->id);
    expect($pdfSource)->not->toBeNull()
        ->and($pdfSource->sourceFormat)->toBe(EstimateSourceFormat::PdfOcr)
        ->and($pdfSource->ocrPageRatio)->toBe(0.9);

    // Проверяем осиротевшие duplicate_of_estimate_id -> Disputed («Нужно уточнить»), НЕ в сумме!
    $orphanCluster = $ledger->clusterForEstimate($orphanEst->id);
    $selfRefCluster = $ledger->clusterForEstimate($selfRefEst->id);
    expect($orphanCluster)->not->toBeNull()
        ->and($orphanCluster->status)->toBe(DuplicateClusterStatus::Disputed)
        ->and($orphanCluster->canonicalEstimateId)->toBeNull()
        ->and($orphanCluster->disputeReason)->toBe('orphaned_duplicate_target_missing')
        ->and($selfRefCluster)->not->toBeNull()
        ->and($selfRefCluster->status)->toBe(DuplicateClusterStatus::Disputed)
        ->and($selfRefCluster->disputeReason)->toBe('orphaned_duplicate_self_reference');

    // В «Нужно уточнить» попали обе осиротевшие сметы И ресурс с недоказанной нормой расхода!
    $clarificationLines = $ledger->linesInBucket(DemandSheetBucket::NeedsClarification);
    $clarificationEstimateIds = array_map(static fn ($l): int => $l->estimateId, $clarificationLines);
    $clarificationReasons = array_map(static fn ($l): ?string => $l->clarificationReason, $clarificationLines);
    expect($clarificationEstimateIds)->toContain($orphanEst->id)
        ->and($clarificationEstimateIds)->toContain($selfRefEst->id)
        ->and($clarificationReasons)->toContain('orphaned_duplicate_target_missing')
        ->and($clarificationReasons)->toContain('orphaned_duplicate_self_reference')
        ->and($clarificationReasons)->toContain('unproven_consumption_rate');

    // ССР + ОС + ЛСР + ВОР + дефектовка + КП + дубли + сироты НЕ складываются вместе!
    // Денежный итог ЛСР строго равен одной канонической ЛСР-01 = 100000.00!
    expect($ledger->lsrMoneyTotalsByCurrency)->toBe(['RUB' => '100000.00'])
        ->and($ledger->summaryLevelTotalsByCurrency)->toBe(['RUB' => '500000.00'])
        ->and($ledger->objectLevelTotalsByCurrency)->toBe(['RUB' => '250000.00']);

    // offer_example (КП) НИКОГДА не получает DemandKind::Supply и не попадает в итоги поставки!
    $offerLines = array_values(array_filter(
        $ledger->lines,
        static fn ($line): bool => $line->estimateLevel === EstimateLevel::OfferExample,
    ));
    expect($offerLines)->not->toBeEmpty();
    foreach ($offerLines as $offerLine) {
        expect($offerLine->demandKind)->toBe(DemandKind::OfferExample)
            ->and($offerLine->demandSubkind)->toBe(DemandSubkind::OfferExample)
            ->and($offerLine->includedInSupplyTotals)->toBeFalse()
            ->and($offerLine->includedInMoneyTotals)->toBeFalse();
    }

    // Итоги поставки содержат строго 4 шт (count:pcs) и 25 м² (area:m2) раздельно —
    // без вычитаемого ресурса (10 шт), без дубля PDF (+4 шт), без сироты (+50 шт), без ССР/ОС/ВОР/КП!
    expect($ledger->supplyQuantityTotalsByDimension)->toHaveKeys(['area:m2', 'count:pcs'])
        ->and($ledger->supplyQuantityTotalsByDimension['count:pcs']->totalValueSi)->toBe('4')
        ->and($ledger->supplyQuantityTotalsByDimension['area:m2']->totalValueSi)->toBe('25');

    // Проверка полной матрицы приоритетов форматов gge > gsfx > arps > xlsx > pdf_text > pdf_ocr > docx
    $clusterBuilder = new EstimateDuplicateClusterBuilder;
    $formatsInReverse = [
        EstimateSourceFormat::Docx,
        EstimateSourceFormat::PdfOcr,
        EstimateSourceFormat::PdfText,
        EstimateSourceFormat::Xlsx,
        EstimateSourceFormat::Arps,
        EstimateSourceFormat::Gsfx,
        EstimateSourceFormat::GgeXml,
    ];
    foreach ($formatsInReverse as $idx => $bestExpected) {
        $slice = array_slice($formatsInReverse, 0, $idx + 1);
        $records = [];
        foreach ($slice as $k => $fmt) {
            $records[] = new DemandEstimateRecord(
                id: 100 + $k,
                procurementId: 1,
                documentId: 200 + $k,
                documentVersionId: 300 + $k,
                documentTitle: null,
                documentExtension: null,
                estimateNumber: 'ЛСР-MATRIX',
                title: 'Смета',
                totalAmount: '50000.00',
                currency: 'RUB',
                validationStatus: EstimateValidationStatus::Valid->value,
                duplicateOfEstimateId: null,
                estimateLevel: EstimateLevel::Local,
                sourceFormat: $fmt,
                representationKind: null,
                ocrPageRatio: null,
                analysisTrack: null,
                rowsExtracted: 5,
            );
        }
        $built = $clusterBuilder->build($records);
        expect($built)->toHaveCount(1)
            ->and($built[0]->status)->toBe(DuplicateClusterStatus::Canonical)
            ->and($built[0]->canonicalFormat)->toBe($bestExpected);
    }
});

test('AC-3: экспорт XLSX/JSON защищён от formula injection (=1+1, +cmd, -1, @SUM) и скрывает document_title без DocumentPermission::View (даже с ViewAny)', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'title' => '=1+1',
        'currency' => 'RUB',
    ]);

    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Секретный-файл-=SUM(A1:A2).xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $est = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'estimate_number' => '=1+1',
        'total_amount' => '15000.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate'],
    ]);

    $item = Item::factory()->for($est)->create([
        'row_index' => 1,
        'source_position_number' => '-1',
        'code' => '+cmd',
        'name' => '@SUM(A1:A5)',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '3',
        'total_price_curr' => '15000.00',
    ]);
    EstimateResourceModel::factory()->for($item)->create([
        'resource_type' => ResourceType::Material,
        'is_deductible' => false,
        'code' => '=1+1',
        'name' => '+cmd',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '3',
    ]);

    $exporter = app(DemandRegistryExporter::class);

    // 1. С полными правами (AnalystRole имеет DocumentPermission::View): document_title виден, 0 formula injection!
    $fullJson = $exporter->toJson($procurement);
    $fullDecoded = json_decode($fullJson, true, flags: JSON_THROW_ON_ERROR);
    expect($fullDecoded['document_titles_visible'])->toBeTrue()
        ->and($fullJson)->toContain('Секретный-файл-=SUM(A1:A2).xlsx');

    $fullXlsx = $exporter->toXlsxBinary($procurement);
    $tmp = tempnam(sys_get_temp_dir(), 'demand-export-full-');
    expect($tmp)->not->toBeFalse();
    file_put_contents((string) $tmp, $fullXlsx);
    try {
        $book = IOFactory::load((string) $tmp);
        expect($book->getSheetNames())->toBe([
            'Подтверждённое',
            'Нормативные ресурсы',
            'Нужно уточнить',
            'Источники',
        ]);

        $foundPayloads = [];
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    expect($cell->isFormula())->toBeFalse()
                        ->and(in_array($cell->getDataType(), [DataType::TYPE_STRING, DataType::TYPE_NULL], true))->toBeTrue();
                    $val = (string) $cell->getValue();
                    if ($val !== '') {
                        expect($cell->getDataType())->toBe(DataType::TYPE_STRING);
                    }
                    if (in_array($val, ['=1+1', '+cmd', '-1', '@SUM(A1:A5)'], true)) {
                        $foundPayloads[] = $val;
                    }
                }
            }
        }

        expect(array_values(array_unique($foundPayloads)))->toEqualCanonicalizing(['=1+1', '+cmd', '-1', '@SUM(A1:A5)']);
    } finally {
        @unlink((string) $tmp);
    }

    // 2. Пользователь с DocumentPermission::ViewAny БЕЗ DocumentPermission::View: document_title строго скрыт!
    $viewAnyOnlyUser = User::factory()->create();
    $this->actingAsWithPermissions($viewAnyOnlyUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
        DocumentPermission::ViewAny,
    ]);

    $restrictedJson = $exporter->toJson($procurement);
    $restrictedDecoded = json_decode($restrictedJson, true, flags: JSON_THROW_ON_ERROR);
    expect($restrictedDecoded['document_titles_visible'])->toBeFalse()
        ->and($restrictedJson)->not->toContain('Секретный-файл-=SUM(A1:A2).xlsx');

    foreach (['confirmed', 'normative_resources', 'needs_clarification', 'sources'] as $sheetKey) {
        foreach ($restrictedDecoded['sheets'][$sheetKey] as $row) {
            expect($row['document_title'])->toBeNull();
        }
    }

    $restrictedXlsx = $exporter->toXlsxBinary($procurement);
    $tmpRestricted = tempnam(sys_get_temp_dir(), 'demand-export-restricted-');
    expect($tmpRestricted)->not->toBeFalse();
    file_put_contents((string) $tmpRestricted, $restrictedXlsx);
    try {
        $book = IOFactory::load((string) $tmpRestricted);
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    expect((string) $cell->getValue())->not->toContain('Секретный-файл');
                }
            }
        }
    } finally {
        @unlink((string) $tmpRestricted);
    }

    // 3. Пользователь без прав на сметы получает AuthorizationException.
    $noEstimateUser = User::factory()->create();
    $this->actingAsWithPermissions($noEstimateUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
    ]);
    expect(fn () => $exporter->toJson($procurement))->toThrow(AuthorizationException::class);
    expect(fn () => $exporter->toXlsxBinary($procurement))->toThrow(AuthorizationException::class);
});

test('Нагрузка и идемпотентность: DemandEstimateReadRepository пакетно читает 22 сметы и 550 строк без N+1 с детерминированным повторным результатом', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['currency' => 'RUB']);
    $now = now();

    $estimateCount = 22;
    $itemsPerEstimate = 25; // 22 * 25 = 550 строк!
    $itemInsertRows = [];
    $estimateIds = [];

    for ($e = 1; $e <= $estimateCount; $e++) {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => sprintf('ЛСР-%02d.xlsx', $e),
            'extension' => 'xlsx',
            'status' => DocumentStatus::Prepared,
        ]);
        $ver = DocumentVersion::factory()->for($doc)->create();
        $est = Estimate::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'document_version_id' => $ver->id,
            'estimate_number' => sprintf('ЛСР-LOAD-%02d', $e),
            'total_amount' => '1000.00',
            'currency' => 'RUB',
            'rows_extracted' => $itemsPerEstimate,
            'validation_status' => EstimateValidationStatus::Valid->value,
            'passport' => ['type' => 'local_estimate'],
        ]);
        $estimateIds[] = $est->id;

        for ($r = 1; $r <= $itemsPerEstimate; $r++) {
            $itemInsertRows[] = [
                'estimate_id' => $est->id,
                'section_id' => null,
                'work_type_id' => null,
                'row_index' => $r,
                'source_position_number' => (string) $r,
                'code' => 'ФССЦ-LOAD',
                'name' => sprintf('Поставка позиция %d-%d', $e, $r),
                'unit' => 'шт',
                'unit_base' => 'шт',
                'unit_multiplier' => '1',
                'quantity' => '2',
                'total_price_curr' => '40.00',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }

    DB::table('prc_estimate_items')->insert($itemInsertRows);

    $builder = app(DemandLedgerBuilder::class);
    $exporter = app(DemandRegistryExporter::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $firstLedger = $builder->buildForProcurement($procurement->id);
        $queriesCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $secondLedger = $builder->buildForProcurement($procurement->id);

    // Пакетное чтение без N+1: константное число запросов (намного меньше 22 смет и 550 строк!)
    expect($queriesCount)->toBeLessThanOrEqual(15)
        ->and($firstLedger->sources)->toHaveCount($estimateCount)
        ->and($firstLedger->lines)->toHaveCount($estimateCount * $itemsPerEstimate)
        ->and($firstLedger->lsrMoneyTotalsByCurrency)->toBe(['RUB' => '22000.00'])
        ->and($firstLedger->supplyQuantityTotalsByDimension['count:pcs']->totalValueSi)->toBe('1100');

    // Повторное построение и сериализация побитово детерминированы.
    expect($exporter->exportLedgerToJson($firstLedger))
        ->toBe($exporter->exportLedgerToJson($secondLedger));
});
