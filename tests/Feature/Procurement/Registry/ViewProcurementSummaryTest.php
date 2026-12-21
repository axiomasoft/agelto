<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateExporter;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\ProcessCore\AiUiFixtures;

use function Pest\Laravel\actingAs;

test('ViewProcurement считает каноническую сумму BCMath строго без дублей, ВОР и КС-3, отображает tax_regime и треки/дедуп', function (): void {
    [, $run1] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'initial_price' => '1500000000.00',
        'currency' => 'RUB',
    ]);

    // 1. Canonical LSR #1 (large BCMath value, OSNO 22% VAT)
    $doc1 = Document::query()->findOrFail(DocumentVersion::query()->findOrFail($run1->document_version_id)->document_id);
    $doc1->update([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-1.gsfx',
        'extension' => 'gsfx',
        'status' => DocumentStatus::Prepared,
    ]);
    DB::table('prc_analysis_runs')->where('id', $run1->id)->update(['analysis_track' => 'track_1_native']);
    DB::table('prc_document_versions')->where('id', $run1->document_version_id)->update(['published_analysis_run_id' => $run1->id]);

    $lsr1 = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $run1->id,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $run1->document_version_id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '1000000000.12',
        'tax_regime' => TaxRegime::OsnoVat22,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'local_estimate', 'tax_regime' => TaxRegime::OsnoVat22->value],
    ]);

    // 2. Canonical LSR #2 (USN 5% VAT, arithmetic_discrepancy_flagged)
    $doc2 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-2.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver2 = DocumentVersion::factory()->for($doc2)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver2->id,
        'estimate_number' => 'ЛСР-02',
        'total_amount' => '234567890.34',
        'tax_regime' => TaxRegime::UsnVat5,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
        'passport' => ['type' => 'local_estimate', 'tax_regime' => TaxRegime::UsnVat5->value],
    ]);

    // 3. Duplicate sibling estimate (MUST be excluded from sum!)
    $doc3 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-1.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver3 = DocumentVersion::factory()->for($doc3)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver3->id,
        'estimate_number' => 'ЛСР-01-ДУБЛЬ',
        'total_amount' => '1000000000.12',
        'duplicate_of_estimate_id' => $lsr1->id,
        'tax_regime' => TaxRegime::UsnVat7,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // 4. VOR estimate (MUST be excluded from sum!)
    $doc4 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ВОР.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver4 = DocumentVersion::factory()->for($doc4)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver4->id,
        'estimate_number' => 'ВОР-01',
        'total_amount' => '500000000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'vor', 'form_variant' => 'vor_3_01'],
    ]);

    // 5. Cumulative KS-3 estimate (non_additive_with_estimates, MUST be excluded from sum!)
    $doc5 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'КС-3.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver5 = DocumentVersion::factory()->for($doc5)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver5->id,
        'estimate_number' => 'КС3-01',
        'total_amount' => '999999999.99',
        'tax_regime' => TaxRegime::UsnNoVatCompensation,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => 'ks3', 'non_additive_with_estimates' => true],
    ]);

    // 6. Barrier 1 deduplicated document
    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-1-дубль.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::DeduplicatedSibling,
        'deduplicated_by_document_id' => $doc1->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
    ]);

    $summary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);

    expect($summary['canonical_total'])->toBe('1234567890.46')
        ->and($summary['included_count'])->toBe(2)
        ->and($summary['excluded_duplicate_count'])->toBe(1)
        ->and($summary['excluded_vor_count'])->toBe(1)
        ->and($summary['excluded_ks3_count'])->toBe(1)
        ->and($summary['discrepancy_flagged_count'])->toBe(1)
        ->and($summary['dedup_documents_count'])->toBe(1)
        ->and($summary['variance_amount'])->toBe('-265432109.54')
        ->and($summary['variance_percent'])->toBe('-17.70');

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertOk()
        ->assertSee('1 234 567 890,46 ₽')
        ->assertSee('-17.70%')
        ->assertSee('ОСНО, НДС 22%')
        ->assertSee('УСН, НДС 5%')
        ->assertSee('УСН с компенсацией входного НДС (без выходного НДС)')
        ->assertSee('Учтено: 2 · Исключено дублей: 1 · ВОР: 1 · КС-3: 1')
        ->assertSee('Track 1 · Нативный XML/GSFX ($0): 1')
        ->assertSee('Дедуп документов: 1');

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])
        ->assertOk()
        ->assertSee('Track 1 · Нативный XML/GSFX ($0)')
        ->assertSee('Дубль #'.$doc1->id);

    // JSON & Excel exports
    $json = app(ProcurementEstimateExporter::class)->toJson($procurement);
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['summary']['canonical_total'])->toBe('1234567890.46')
        ->and($decoded['summary']['excluded_duplicate_count'])->toBe(1)
        ->and($decoded['summary']['excluded_vor_count'])->toBe(1)
        ->and($decoded['summary']['excluded_ks3_count'])->toBe(1);

    $xlsxBinary = app(ProcurementEstimateExporter::class)->toXlsxBinary($procurement);
    $tmp = tempnam(sys_get_temp_dir(), 'proc-summary-');
    expect($tmp)->not->toBeFalse();
    file_put_contents((string) $tmp, $xlsxBinary);
    try {
        $spreadsheet = IOFactory::load((string) $tmp);
        expect($spreadsheet->getSheetCount())->toBe(2)
            ->and($spreadsheet->getSheetByName('Сводка')?->getCell('B4')->getValue())->toBe('1234567890.46')
            ->and($spreadsheet->getSheetByName('Сметы')?->getHighestRow())->toBe(6);
    } finally {
        @unlink((string) $tmp);
    }

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->callAction('exportSummaryJson')
        ->assertFileDownloaded("procurement-{$procurement->id}-summary.json")
        ->callAction('exportSummaryExcel')
        ->assertFileDownloaded("procurement-{$procurement->id}-summary.xlsx");
});

test('ViewProcurement считает итоги раздельно по валютам (RUB + USD + UNKNOWN), исключает superseded legacy/candidate и string JSONB VOR/KS-3, и защищает Excel от formula injection', function (): void {
    [, $publishedRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'initial_price' => '1500.00',
        'currency' => 'RUB',
    ]);

    // Doc 1: current version has a published replacement run AND a superseded legacy estimate (analysis_run_id IS NULL)
    // AND an unpublished candidate estimate AND a non-current older version estimate.
    $doc1 = Document::query()->findOrFail(DocumentVersion::query()->findOrFail($publishedRun->document_version_id)->document_id);
    $currentVer = DocumentVersion::query()->findOrFail($publishedRun->document_version_id);
    $oldVer = DocumentVersion::factory()->for($doc1)->create();
    $doc1->update([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => '=SUM(A1:A2)',
        'status' => DocumentStatus::Prepared,
    ]);
    DB::table('prc_documents')->where('id', $doc1->id)->update(['current_version_id' => $currentVer->id]);
    DB::table('prc_document_versions')->where('id', $currentVer->id)->update(['published_analysis_run_id' => $publishedRun->id]);

    // Legacy superseded estimate on currentVer (MUST be excluded because published_analysis_run_id is set!)
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $currentVer->id,
        'analysis_run_id' => null,
        'total_amount' => '99999.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    // Estimate on superseded version oldVer (MUST be excluded!)
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $oldVer->id,
        'analysis_run_id' => null,
        'total_amount' => '88888.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    // Unpublished candidate run on currentVer (MUST be excluded!)
    $candidateRunId = (string) Str::uuid7();
    $pubRow = DB::table('prc_analysis_runs as r')
        ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
        ->where('r.id', $publishedRun->id)
        ->selectRaw("r.id, r.representation_id, encode(r.representation_hash, 'hex') AS representation_hash_hex, d.recipe_json, encode(r.publication_digest, 'hex') AS publication_digest_hex")
        ->sole();
    $candidateRecipeHash = hash('sha256', 'cand-'.$candidateRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$candidateRecipeHash}', 'hex')"),
        'recipe_json' => $pubRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $candidateRunId,
        'document_version_id' => $currentVer->id,
        'representation_id' => $pubRow->representation_id,
        'representation_hash' => DB::raw("decode('{$pubRow->representation_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$candidateRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 9,
        'requested_reason' => 'candidate',
        'publication_status' => 'unpublished',
        'run_role' => 'candidate',
        'input_mode' => 'windowed_structured',
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $currentVer->id,
        'analysis_id' => null,
        'analysis_run_id' => $candidateRunId,
        'total_amount' => '77777.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    // Primary published RUB estimate (MUST be included!) with Excel formula injection payload in estimate_number
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $currentVer->id,
        'analysis_id' => null,
        'analysis_run_id' => $publishedRun->id,
        'estimate_number' => '=1+1',
        'total_amount' => '1000.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // Doc 2: USD estimate (with prepare-only reuse)
    $docUsd = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'USD-Estimate.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verUsd = DocumentVersion::factory()->for($docUsd)->create();
    $sourceRepr = DB::table('prc_document_representations')
        ->where('id', $pubRow->representation_id)
        ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
        ->sole();
    DB::table('prc_document_representations')->insert([
        'document_version_id' => $verUsd->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => json_encode(['reused_from_representation_id' => $sourceRepr->id], JSON_THROW_ON_ERROR),
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verUsd->id,
        'estimate_number' => 'USD-01',
        'total_amount' => '200.50',
        'currency' => 'USD',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // Doc 3: Explicit UNKNOWN currency estimate + analysis reuse (alongside prepare-only reuse on Doc 2!)
    $docUnk = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Unknown-Currency.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verUnk = DocumentVersion::factory()->for($docUnk)->create();
    $unkReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $verUnk->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => $sourceRepr->meta,
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $reusedRunId = (string) Str::uuid7();
    $reusedRecipeHash = hash('sha256', 'reused-'.$reusedRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
        'recipe_json' => $pubRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $reusedRunId,
        'document_version_id' => $verUnk->id,
        'representation_id' => $unkReprId,
        'representation_hash' => DB::raw("decode('{$pubRow->representation_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'reused_content_hash',
        'publication_status' => 'published',
        'publication_digest' => $pubRow->publication_digest_hex ? DB::raw("decode('{$pubRow->publication_digest_hex}', 'hex')") : DB::raw("decode('".hash('sha256', 'pub-'.$reusedRunId)."', 'hex')"),
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
        'reused_from_run_id' => $publishedRun->id,
    ]);
    DB::table('prc_document_versions')->where('id', $verUnk->id)->update([
        'current_analysis_run_id' => $reusedRunId,
        'published_analysis_run_id' => $reusedRunId,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verUnk->id,
        'analysis_id' => null,
        'analysis_run_id' => $reusedRunId,
        'estimate_number' => 'UNK-01',
        'total_amount' => '300.00',
        'currency' => null,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // Doc 4: Screening-only VOR (passport null, screening_result JSONB string on AnalysisRun has estimate_subtype=vor)
    $docVor = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verVor = DocumentVersion::factory()->for($docVor)->create();
    $vorReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $verVor->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => $sourceRepr->meta,
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $vorRunId = (string) Str::uuid7();
    $vorRecipeHash = hash('sha256', 'vor-'.$vorRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$vorRecipeHash}', 'hex')"),
        'recipe_json' => $pubRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $vorRunId,
        'document_version_id' => $verVor->id,
        'representation_id' => $vorReprId,
        'representation_hash' => DB::raw("decode('{$pubRow->representation_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$vorRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'screening_vor',
        'publication_status' => 'published',
        'publication_digest' => $pubRow->publication_digest_hex ? DB::raw("decode('{$pubRow->publication_digest_hex}', 'hex')") : DB::raw("decode('".hash('sha256', 'vor-pub-'.$vorRunId)."', 'hex')"),
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
        'screening_result' => json_encode(['estimate_subtype' => 'vor', 'confidence' => 0.99], JSON_THROW_ON_ERROR),
        'screening_result_schema_version' => 1,
        'screening_disposition' => 'extract',
    ]);
    DB::table('prc_document_versions')->where('id', $verVor->id)->update(['published_analysis_run_id' => $vorRunId]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verVor->id,
        'analysis_id' => null,
        'analysis_run_id' => $vorRunId,
        'total_amount' => '44444.00',
        'currency' => 'RUB',
        'passport' => null,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // Doc 5: Provenance-only non_additive_with_estimates (passport null, analysis_provenance JSONB string has non_additive_with_estimates=true)
    $docProvKs3 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verKs3 = DocumentVersion::factory()->for($docProvKs3)->create();
    $ks3ReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $verKs3->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => $sourceRepr->meta,
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $ks3RunId = (string) Str::uuid7();
    $ks3RecipeHash = hash('sha256', 'ks3-'.$ks3RunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$ks3RecipeHash}', 'hex')"),
        'recipe_json' => $pubRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $ks3RunId,
        'document_version_id' => $verKs3->id,
        'representation_id' => $ks3ReprId,
        'representation_hash' => DB::raw("decode('{$pubRow->representation_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$ks3RecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'provenance_ks3',
        'publication_status' => 'published',
        'publication_digest' => $pubRow->publication_digest_hex ? DB::raw("decode('{$pubRow->publication_digest_hex}', 'hex')") : DB::raw("decode('".hash('sha256', 'ks3-pub-'.$ks3RunId)."', 'hex')"),
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
    ]);
    DB::table('prc_document_versions')->where('id', $verKs3->id)->update(['published_analysis_run_id' => $ks3RunId]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verKs3->id,
        'analysis_id' => null,
        'analysis_run_id' => $ks3RunId,
        'total_amount' => '55555.00',
        'currency' => 'RUB',
        'passport' => null,
        'analysis_provenance' => json_encode(['non_additive_with_estimates' => true], JSON_THROW_ON_ERROR),
        'analysis_provenance_schema_version' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    $summary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);

    expect($summary['canonical_total'])->toBeNull()
        ->and($summary['canonical_totals_by_currency'])->toBe([
            'RUB' => '1000.00',
            'USD' => '200.50',
            'UNKNOWN' => '300.00',
        ])
        ->and($summary['comparable_currency_total'])->toBe('1000.00')
        ->and($summary['variance_amount'])->toBe('-500.00')
        ->and($summary['variance_percent'])->toBe('-33.33')
        ->and($summary['included_count'])->toBe(3)
        ->and($summary['excluded_vor_count'])->toBe(1)
        ->and($summary['excluded_ks3_count'])->toBe(1)
        ->and($summary['prepare_reused_documents_count'])->toBe(1)
        ->and($summary['analysis_reused_documents_count'])->toBe(1)
        ->and($summary['reused_documents_count'])->toBe(2);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertOk()
        ->assertSee('1 000,00 ₽')
        ->assertSee('200,50 USD')
        ->assertSee('300,00 (валюта не указана)')
        ->assertSee('-33.33%')
        ->assertSee('Reuse подготовки: 1')
        ->assertSee('Reuse анализа: 1');

    $json = json_decode(app(ProcurementEstimateExporter::class)->toJson($procurement), true, flags: JSON_THROW_ON_ERROR);
    expect($json['summary']['canonical_totals_by_currency'])->toBe([
        'RUB' => '1000.00',
        'USD' => '200.50',
        'UNKNOWN' => '300.00',
    ])
        ->and($json['summary']['comparable_currency_total'])->toBe('1000.00')
        ->and($json['summary']['variance_amount'])->toBe('-500.00')
        ->and($json['summary']['prepare_reused_documents_count'])->toBe(1)
        ->and($json['summary']['analysis_reused_documents_count'])->toBe(1);

    // Excel formula injection guard: reopen workbook and verify TYPE_STRING on user/document strings
    $xlsxBinary = app(ProcurementEstimateExporter::class)->toXlsxBinary($procurement);
    $tmp = tempnam(sys_get_temp_dir(), 'proc-formula-');
    expect($tmp)->not->toBeFalse();
    file_put_contents((string) $tmp, $xlsxBinary);
    try {
        $spreadsheet = IOFactory::load((string) $tmp);
        $sheet = $spreadsheet->getSheetByName('Сметы');
        expect($sheet)->not->toBeNull()
            ->and($sheet->getCell('C2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('C2')->getValue())->toBe('=1+1')
            ->and($sheet->getCell('D2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('D2')->getValue())->toBe('=SUM(A1:A2)')
            ->and($sheet->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('E2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('F2')->getDataType())->toBe(DataType::TYPE_STRING);
    } finally {
        @unlink((string) $tmp);
    }

    // AzGuard estimate permission gate on procurement exports & summary
    $procurementOnly = User::factory()->create();
    $this->actingAsWithPermissions($procurementOnly, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
    ]);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertOk()
        ->assertActionHidden('exportSummaryExcel')
        ->assertActionHidden('exportSummaryJson')
        ->assertDontSee('=SUM(A1:A2)');

    expect(fn () => app(ProcurementEstimateExporter::class)->toJson($procurement))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ProcurementEstimateExporter::class)->toXlsxBinary($procurement))
        ->toThrow(AuthorizationException::class);
    expect(app(ProcurementEstimateSummaryService::class)->summarize($procurement)['estimates'])->toBe([]);
});

test('ViewProcurement исключает superseded/shadow legacy-анализы, скрывает document_title без прав на документы и использует single-root fallback с маркировкой неполных итогов', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'initial_price' => '1000.00',
        'currency' => 'RUB',
    ]);

    // 1. Two legacy extraction analyses on ONE current version before its first canonical publication:
    //    superseded/shadow legacy estimates MUST be excluded, keeping only the active non-shadow legacy analysis!
    $docLegacy = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Секретный документ сметы.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verLegacy = DocumentVersion::factory()->for($docLegacy)->create();

    $supersededLegacyAnalysis = Analysis::factory()->create([
        'document_version_id' => $verLegacy->id,
        'analysis_run_id' => null,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'superseded_at' => now()->subMinute(),
    ]);
    $activeLegacyAnalysis = Analysis::factory()->create([
        'document_version_id' => $verLegacy->id,
        'analysis_run_id' => null,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'superseded_at' => null,
    ]);

    $supersededEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verLegacy->id,
        'analysis_id' => $supersededLegacyAnalysis->id,
        'analysis_run_id' => null,
        'estimate_number' => 'OLD-LEGACY',
        'total_amount' => '99999.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    // Active legacy estimate has NULL total_amount with an unambiguous single-root total = 500.00!
    $activeEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verLegacy->id,
        'analysis_id' => $activeLegacyAnalysis->id,
        'analysis_run_id' => null,
        'estimate_number' => 'ACTIVE-ROOT-FALLBACK',
        'total_amount' => null,
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $activeEst->id,
        'parent_id' => null,
        'position' => 1,
        'label' => 'Итого по смете',
        'kind' => 'total',
        'amount' => '500.00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Estimate::query()->primary()->whereKey($supersededEst->id)->exists())->toBeFalse()
        ->and(Estimate::query()->primary()->whereKey($activeEst->id)->exists())->toBeTrue();

    // With only the unambiguous single-root fallback estimate, RUB is complete and variance is computed (-500.00 / -50.00%)!
    $completeFallbackSummary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);
    expect($completeFallbackSummary['canonical_total'])->toBe('500.00')
        ->and($completeFallbackSummary['incomplete_currencies'])->toBe([])
        ->and($completeFallbackSummary['variance_amount'])->toBe('-500.00')
        ->and($completeFallbackSummary['variance_percent'])->toBe('-50.00')
        ->and($completeFallbackSummary['estimates'])->toHaveCount(1)
        ->and($completeFallbackSummary['estimates'][0]['total_amount'])->toBe('500.00')
        ->and($completeFallbackSummary['estimates'][0]['document_title'])->toBe('Секретный документ сметы.xlsx');

    // 2. Add a second RUB estimate whose total_amount is NULL and has ambiguous multiple root totals -> RUB becomes incomplete & variance suppressed!
    $docAmbiguous = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Неполная смета.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verAmbiguous = DocumentVersion::factory()->for($docAmbiguous)->create();
    $ambiguousEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verAmbiguous->id,
        'estimate_number' => 'AMBIG-ROOT',
        'total_amount' => null,
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    DB::table('prc_estimate_totals')->insert([
        [
            'estimate_id' => $ambiguousEst->id,
            'parent_id' => null,
            'position' => 1,
            'label' => 'Раздел 1',
            'kind' => 'section',
            'amount' => '100.00',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'estimate_id' => $ambiguousEst->id,
            'parent_id' => null,
            'position' => 2,
            'label' => 'Раздел 2',
            'kind' => 'section',
            'amount' => '200.00',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    // Also add a USD estimate with NULL total_amount and 0 root totals -> USD is incomplete with no partial sum.
    $docUsdNull = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'USD без суммы.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verUsdNull = DocumentVersion::factory()->for($docUsdNull)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verUsdNull->id,
        'estimate_number' => 'USD-UNKNOWN',
        'total_amount' => null,
        'currency' => 'USD',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    $incompleteSummary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);
    expect($incompleteSummary['canonical_total'])->toBeNull()
        ->and($incompleteSummary['canonical_totals_by_currency'])->toBe(['RUB' => '500.00'])
        ->and($incompleteSummary['incomplete_currencies'])->toBe(['RUB', 'USD'])
        ->and($incompleteSummary['comparable_currency_total'])->toBeNull()
        ->and($incompleteSummary['variance_amount'])->toBeNull()
        ->and($incompleteSummary['variance_percent'])->toBeNull()
        ->and($incompleteSummary['included_count'])->toBe(3);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertOk()
        ->assertSee('500,00 ₽ (неполный)')
        ->assertSee('USD: неполный (сумма неизвестна)')
        ->assertDontSee('-50.00%');

    // 3. User with Estimate + Procurement view permissions, WITHOUT Document view access:
    //    JSON & Excel exports MUST omit document_title for inaccessible documents!
    $estimateWithoutDocs = User::factory()->create();
    $this->actingAsWithPermissions($estimateWithoutDocs, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $restrictedSummary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);
    expect(collect($restrictedSummary['estimates'])->pluck('document_title')->unique()->all())->toBe([null]);

    $restrictedJson = app(ProcurementEstimateExporter::class)->toJson($procurement);
    $decodedJson = json_decode($restrictedJson, true, flags: JSON_THROW_ON_ERROR);
    expect($restrictedJson)->not->toContain('Секретный документ сметы.xlsx')
        ->and($restrictedJson)->not->toContain('Неполная смета.xlsx')
        ->and($decodedJson['summary']['incomplete_currencies'])->toBe(['RUB', 'USD'])
        ->and($decodedJson['summary']['variance_amount'])->toBeNull()
        ->and(collect($decodedJson['estimates'])->pluck('document_title')->unique()->all())->toBe([null]);

    $restrictedXlsx = app(ProcurementEstimateExporter::class)->toXlsxBinary($procurement);
    $tmp = tempnam(sys_get_temp_dir(), 'proc-restricted-');
    expect($tmp)->not->toBeFalse();
    file_put_contents((string) $tmp, $restrictedXlsx);
    try {
        $spreadsheet = IOFactory::load((string) $tmp);
        $summarySheet = $spreadsheet->getSheetByName('Сводка');
        $estimatesSheet = $spreadsheet->getSheetByName('Сметы');
        expect($summarySheet)->not->toBeNull()
            ->and($estimatesSheet)->not->toBeNull();

        // Check every estimate row's document column D is empty (never leaks restricted document title)
        for ($row = 2; $row <= $estimatesSheet->getHighestRow(); $row++) {
            expect((string) $estimatesSheet->getCell('D'.$row)->getValue())->toBe('');
        }
        $summaryLabels = [];
        for ($row = 1; $row <= $summarySheet->getHighestRow(); $row++) {
            $summaryLabels[(string) $summarySheet->getCell('A'.$row)->getValue()] = (string) $summarySheet->getCell('B'.$row)->getValue();
        }
        expect($summaryLabels['Отклонение от НМЦК'] ?? null)->toBe('—')
            ->and($summaryLabels['Итого по валюте (RUB, неполный)'] ?? null)->toBe('500.00')
            ->and($summaryLabels['Итого по валюте (USD, неполный)'] ?? null)->toBe('—');
    } finally {
        @unlink((string) $tmp);
    }

    // Also verify when DocumentPermission::ViewAny is granted WITHOUT DocumentPermission::View:
    // FilamentGate::visible(DocumentResource::class, ...) checks document.view and omits titles.
    $docListOnly = User::factory()->create();
    $this->actingAsWithPermissions($docListOnly, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
        DocumentPermission::ViewAny,
    ]);
    $listOnlyJson = app(ProcurementEstimateExporter::class)->toJson($procurement);
    expect($listOnlyJson)->not->toContain('Секретный документ сметы.xlsx');
});

test('ViewProcurement показывает ссылки на скачивание анализированных документов или их родительских архивов', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $archiveUrl = 'https://procurement.example.test/filestore/public/docs.zip';

    $archive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документация.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
        'source_url' => null,
        'source_document_key' => 'archive-doc-summary-1',
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => $archiveUrl, 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);

    $child = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archive->id,
        'archive_depth' => 1,
        'title' => 'ЛСР-1.xml',
        'extension' => 'xml',
        'status' => DocumentStatus::Prepared,
        'source_url' => null,
        'access_descriptor' => null,
    ]);
    $version = DocumentVersion::factory()->for($child)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $version->id,
    ]);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertOk()
        ->assertSee('Анализированные документы (скачать)')
        ->assertSee('Документация.zip (архив)')
        ->assertSee('Скачать с площадки')
        ->assertSeeHtml('href="'.$archiveUrl.'"');
});
