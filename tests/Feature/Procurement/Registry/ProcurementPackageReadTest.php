<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Package\PackageCoverage;
use App\Dto\Procurement\Intelligence\Package\PackageDocumentStatus;
use App\Dto\Procurement\Intelligence\Package\PackageExclusionReason;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Intelligence\Package\SubjectKind;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Package\PackageReadRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

function packageReadScope(?int $tenantId = null): PackageReadScope
{
    return new PackageReadScope(
        procurements: ProcurementResource::canViewAny() ? ProcurementResource::ownerVisibilityQuery() : null,
        documents: DocumentResource::canViewAny() ? DocumentResource::ownerVisibilityQuery() : null,
        analyses: AnalysisResource::canViewAny() ? AnalysisResource::ownerVisibilityQuery() : null,
        estimates: EstimateResource::canViewAny() ? EstimateResource::ownerVisibilityQuery() : null,
        tenantId: $tenantId,
    );
}

/**
 * @param  list<string>  $tags
 * @return array<string, mixed>
 */
function packageScreeningResult(
    string $summary,
    AiDocumentType $documentType = AiDocumentType::TechSpec,
    ScreeningDisposition $disposition = ScreeningDisposition::Retain,
    ScreeningDecisionReason $reason = ScreeningDecisionReason::KnownTypeNoAnalyzer,
    EstimateCardinality $cardinality = EstimateCardinality::None,
    array $tags = ['тз'],
): array {
    return [
        'schema_version' => 2,
        'screening' => [
            'confidence' => 0.94,
            'summary' => $summary,
            'estimate_cardinality' => $cardinality->value,
            'tags' => $tags,
            'classification_note' => $documentType === AiDocumentType::Unknown ? 'Тип не определён' : null,
            'page_count_estimate' => 6,
        ],
        'decision' => [
            'disposition' => $disposition->value,
            'reason' => $reason->value,
            'extraction_dispatched' => $disposition === ScreeningDisposition::Extract,
        ],
    ];
}

function createAnalysisRunForVersion(
    DocumentVersion $version,
    bool $published,
    string $runRole = 'default',
    ?DocumentRepresentation $representation = null,
): string {
    $repr = $representation ?? DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Text,
    ]);

    $reprHashHex = (string) DB::table('prc_document_representations')
        ->where('id', $repr->id)
        ->selectRaw("encode(content_hash, 'hex') AS hex")
        ->value('hex');

    $runId = (string) Str::uuid7();
    $recipeHashHex = hash('sha256', 'recipe-'.$runId);

    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'recipe_json' => json_encode(['version' => 1, 'role' => $runRole], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);

    DB::table('prc_analysis_runs')->insert([
        'id' => $runId,
        'document_version_id' => $version->id,
        'representation_id' => $repr->id,
        'representation_hash' => DB::raw("decode('{$reprHashHex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => $runRole,
        'publication_status' => $published ? 'published' : 'unpublished',
        'publication_digest' => $published ? DB::raw("decode('".hash('sha256', 'pub-'.$runId)."', 'hex')") : null,
        'run_role' => $runRole,
        'input_mode' => 'windowed_structured',
    ]);

    if ($published) {
        DB::table('prc_document_versions')->where('id', $version->id)->update([
            'current_analysis_run_id' => $runId,
            'published_analysis_run_id' => $runId,
        ]);
    }

    return $runId;
}

/**
 * @return array{
 *     procurement1: Procurement,
 *     procurement2: Procurement,
 *     docA: Document,
 *     verAOld: DocumentVersion,
 *     verACurrent: DocumentVersion,
 *     docB: Document,
 *     verB: DocumentVersion,
 *     primaryEstimate: Estimate,
 *     candidateEstimate: Estimate,
 *     docC: Document,
 *     docD: Document,
 *     docE: Document,
 *     docFHiddenPlatform: Document,
 *     docFOtherProcurement: Document,
 * }
 */
function seedCanonicalPackageFixtures(): array
{
    $procurement1 = Procurement::factory()->create([
        'title' => 'Закупка 1 — модернизация котельной',
        'initial_price' => '1500000.00',
        'currency' => 'RUB',
    ]);
    $procurement2 = Procurement::factory()->create([
        'title' => 'Закупка 2 — чужой объект',
        'initial_price' => '2500000.00',
        'currency' => 'RUB',
    ]);

    // A: две версии. У старой — активный ТЗ с уникальной фразой; у текущей — другой активный ТЗ.
    $docA = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'title' => 'A_Техническое_задание.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verAOld = DocumentVersion::factory()->for($docA)->create(['filename' => 'A_v1.docx']);
    Analysis::factory()->create([
        'document_version_id' => $verAOld->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(
            summary: 'УНИКАЛЬНАЯ_ФРАЗА_СТАРОЙ_ВЕРСИИ_A_V1',
            documentType: AiDocumentType::TechSpec,
        ),
    ]);
    $verACurrent = DocumentVersion::factory()->for($docA)->create(['filename' => 'A_v2.docx']);
    Analysis::factory()->create([
        'document_version_id' => $verACurrent->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(
            summary: 'Актуальное ТЗ на поставку насосных агрегатов',
            documentType: AiDocumentType::TechSpec,
        ),
    ]);

    // B: смета, основной опубликованный разбор + кандидат на замену.
    $docB = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'title' => 'B_Локальная_смета.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verB = DocumentVersion::factory()->for($docB)->create(['filename' => 'B_lsr.xlsx']);
    $reprB = DocumentRepresentation::factory()->create([
        'document_version_id' => $verB->id,
        'kind' => RepresentationKind::Text,
    ]);
    $primaryRunId = createAnalysisRunForVersion($verB, published: true, runRole: 'default', representation: $reprB);
    $candidateRunId = createAnalysisRunForVersion($verB, published: false, runRole: 'candidate', representation: $reprB);

    $primaryEstimate = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $primaryRunId,
        'document_version_id' => $verB->id,
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'estimate_number' => 'ЛСР-01-ОСНОВНАЯ',
        'total_amount' => '1200000.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    $candidateEstimate = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $candidateRunId,
        'document_version_id' => $verB->id,
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'estimate_number' => 'ЛСР-01-КАНДИДАТ',
        'total_amount' => '9999999.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    // C: только ссылка, версии нет.
    $docC = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'title' => 'C_Ссылка_на_приложение.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Discovered,
        'source_url' => 'https://zakupki.gov.ru/filestore/c-doc.pdf',
    ]);

    // D: живой документ со снятой связью в prc_procurement_documents.
    $docD = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'title' => 'D_Отвязанный_документ.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
        'removed_at' => null,
    ]);
    $verD = DocumentVersion::factory()->for($docD)->create();
    Analysis::factory()->create([
        'document_version_id' => $verD->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(summary: 'ОТВЯЗАННЫЙ_ТЕКСТ_D'),
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement1->id,
        'document_id' => $docD->id,
        'observed_at' => now()->subHour(),
        'removed_at' => now()->subMinute(),
    ]);

    // E: подавленный дубль.
    $docE = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $procurement1->platform_id,
        'title' => 'E_Подавленный_дубль.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::DeduplicatedSibling,
        'deduplicated_by_document_id' => $docB->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
    ]);
    $verE = DocumentVersion::factory()->for($docE)->create();
    Analysis::factory()->create([
        'document_version_id' => $verE->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => packageScreeningResult(
            summary: 'ДУБЛЬ_ТЕКСТ_E',
            documentType: AiDocumentType::Estimate,
            disposition: ScreeningDisposition::Extract,
            reason: ScreeningDecisionReason::AnalyzerAvailable,
            cardinality: EstimateCardinality::Single,
        ),
    ]);

    // F1: документ со скрытой площадки (is_public=false), привязанный к procurement1.
    $hiddenPlatform = Platform::query()->firstOrCreate(
        attributes: ['code' => Platform::TRAINING_CODE],
        values: Platform::factory()->training()->raw(),
    );
    $docFHiddenPlatform = Document::factory()->create([
        'procurement_id' => $procurement1->id,
        'platform_id' => $hiddenPlatform->id,
        'title' => 'F_СКРЫТАЯ_ПЛОЩАДКА.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verFHidden = DocumentVersion::factory()->for($docFHiddenPlatform)->create();
    Analysis::factory()->create([
        'document_version_id' => $verFHidden->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(summary: 'СЕКРЕТ_СКРЫТОЙ_ПЛОЩАДКИ_F1'),
    ]);

    // F2: документ чужой закупки (procurement2).
    $docFOtherProcurement = Document::factory()->create([
        'procurement_id' => $procurement2->id,
        'platform_id' => $procurement2->platform_id,
        'title' => 'F_ЧУЖАЯ_ЗАКУПКА.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verFOther = DocumentVersion::factory()->for($docFOtherProcurement)->create();
    Analysis::factory()->create([
        'document_version_id' => $verFOther->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(summary: 'СЕКРЕТ_ЧУЖОЙ_ЗАКУПКИ_F2'),
    ]);

    return [
        'procurement1' => $procurement1,
        'procurement2' => $procurement2,
        'docA' => $docA,
        'verAOld' => $verAOld,
        'verACurrent' => $verACurrent,
        'docB' => $docB,
        'verB' => $verB,
        'primaryEstimate' => $primaryEstimate,
        'candidateEstimate' => $candidateEstimate,
        'docC' => $docC,
        'docD' => $docD,
        'docE' => $docE,
        'docFHiddenPlatform' => $docFHiddenPlatform,
        'docFOtherProcurement' => $docFOtherProcurement,
    ];
}

test('полностью допущенный оператор получает ровно A, B, C, актуальные версии, основную смету без кандидата и 100% Zero Silent Loss', function (): void {
    Http::fake();
    $fixtures = seedCanonicalPackageFixtures();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $workCountBefore = DB::table('prc_process_work')->count();
    $intentCountBefore = DB::table('prc_operation_intents')->count();
    $llmRequestCountBefore = DB::table('llm_provider_requests')->count();
    $llmCallCountBefore = DB::table('llm_provider_calls')->count();

    $snapshot = app(PackageReadRepository::class)->forProcurement(
        scope: packageReadScope(),
        procurementId: $fixtures['procurement1']->id,
    );

    expect($snapshot->subject->subjectKind)->toBe(SubjectKind::Procurement)
        ->and($snapshot->subject->subjectId)->toBe($fixtures['procurement1']->id)
        ->and($snapshot->subject->tenantId)->toBeNull()
        ->and($snapshot->subject->isGlobalTenant())->toBeTrue()
        ->and($snapshot->procurementId)->toBe($fixtures['procurement1']->id)
        ->and($snapshot->rulesVersion)->toBe(PackageReadRepository::RULES_VERSION)
        ->and($snapshot->asOf->equalTo($snapshot->observedAt))->toBeTrue()
        ->and($snapshot->isStale())->toBeFalse()
        ->and($snapshot->coverage)->toBe(PackageCoverage::Partial)
        ->and($snapshot->readAttempts)->toBe(1)
        ->and($snapshot->capabilities->isFull())->toBeTrue();

    // Ровно A, B, C; D, E и F исключены из рабочего состава.
    expect($snapshot->documentIds())->toBe([
        $fixtures['docA']->id,
        $fixtures['docB']->id,
        $fixtures['docC']->id,
    ]);

    // Счётчики: 3 документа, 2 текущие версии, 1 ссылка без версии, 1 ТЗ по скринингу, 1 документ с основной сметой.
    expect($snapshot->counts->totalDocs)->toBe(3)
        ->and($snapshot->counts->withVersion)->toBe(2)
        ->and($snapshot->counts->withoutVersion())->toBe(1)
        ->and($snapshot->counts->withScreening)->toBe(1)
        ->and($snapshot->counts->withTechSpecScreening)->toBe(1)
        ->and($snapshot->counts->withPrimaryEstimate)->toBe(1)
        ->and($snapshot->counts->analyzed)->toBe(2)
        ->and($snapshot->counts->classifiedSkip)->toBe(0)
        ->and($snapshot->counts->pending)->toBe(1)
        ->and($snapshot->counts->toolFailure)->toBe(0)
        ->and($snapshot->counts->sourceUnavailable)->toBe(0);

    // Проверка A: только текущая версия; старая фраза не попадает никуда, поиск по прежней фразе пуст.
    $rowA = $snapshot->documentById($fixtures['docA']->id);
    expect($rowA)->not->toBeNull()
        ->and($rowA?->versionId)->toBe($fixtures['verACurrent']->id)
        ->and($rowA?->hasVersion)->toBeTrue()
        ->and($rowA?->screeningDocumentType)->toBe(AiDocumentType::TechSpec)
        ->and($rowA?->screeningSummary)->toBe('Актуальное ТЗ на поставку насосных агрегатов')
        ->and($rowA?->screeningReviewStatus)->toBe(ReviewStatus::Unreviewed)
        ->and($rowA?->isScreeningApproved())->toBeFalse()
        ->and($rowA?->screeningPreliminary)->toBeTrue()
        ->and($rowA?->status)->toBe(PackageDocumentStatus::Analyzed);

    $currentVersionIds = array_values(array_filter(
        array_map(static fn ($doc): ?int => $doc->versionId, $snapshot->documents),
        static fn (?int $id): bool => $id !== null,
    ));
    expect(
        Analysis::query()
            ->whereIn('document_version_id', $currentVersionIds)
            ->withScreeningSearch('УНИКАЛЬНАЯ_ФРАЗА_СТАРОЙ_ВЕРСИИ_A_V1')
            ->count()
    )->toBe(0)
        ->and(
            Analysis::query()
                ->whereIn('document_version_id', $currentVersionIds)
                ->withScreeningSearch('насосных')
                ->pluck('document_version_id')
                ->all()
        )->toBe([$fixtures['verACurrent']->id]);

    // Проверка B: одна строка, только основная смета; кандидат не добавляет объём.
    $rowB = $snapshot->documentById($fixtures['docB']->id);
    expect($rowB)->not->toBeNull()
        ->and($rowB?->versionId)->toBe($fixtures['verB']->id)
        ->and($rowB?->primaryEstimateId)->toBe($fixtures['primaryEstimate']->id)
        ->and($rowB?->primaryEstimateIds)->toBe([$fixtures['primaryEstimate']->id])
        ->and($rowB?->primaryEstimateCount)->toBe(1)
        ->and($rowB?->status)->toBe(PackageDocumentStatus::Analyzed);

    // Контрольная сверка набора основных смет с ProcurementEstimateSummaryService (D01 / S01).
    $estimateSummary = app(ProcurementEstimateSummaryService::class)->summarize($fixtures['procurement1']);
    $summaryEstimateIds = array_map(
        static fn (array $row): int => $row['id'],
        $estimateSummary['estimates'],
    );
    expect($snapshot->primaryEstimateIds())->toBe($summaryEstimateIds);

    // Проверка C: только ссылка, нет версии, без обещания анализа.
    $rowC = $snapshot->documentById($fixtures['docC']->id);
    expect($rowC)->not->toBeNull()
        ->and($rowC?->versionId)->toBeNull()
        ->and($rowC?->hasVersion)->toBeFalse()
        ->and($rowC?->screeningId)->toBeNull()
        ->and($rowC?->primaryEstimateId)->toBeNull()
        ->and($rowC?->status)->toBe(PackageDocumentStatus::Pending)
        ->and($rowC?->reason)->toBe('no_version');

    // Проверка исключений: D и E объяснены, F (скрытая площадка и чужая закупка) отсутствует везде.
    $exclusionMap = [];
    foreach ($snapshot->exclusions as $exclusion) {
        $exclusionMap[$exclusion->documentId] = $exclusion->reason;
    }
    expect($exclusionMap)->toBe([
        $fixtures['docD']->id => PackageExclusionReason::RemovedLink,
        $fixtures['docE']->id => PackageExclusionReason::DeduplicatedSibling,
    ]);

    expect($snapshot->primaryEstimateIds())
        ->toBe([$fixtures['primaryEstimate']->id])
        ->not->toContain($fixtures['candidateEstimate']->id);

    $serialized = json_encode($snapshot, JSON_THROW_ON_ERROR);
    expect($serialized)
        ->not->toContain('УНИКАЛЬНАЯ_ФРАЗА_СТАРОЙ_ВЕРСИИ_A_V1')
        ->not->toContain('ОТВЯЗАННЫЙ_ТЕКСТ_D')
        ->not->toContain('ДУБЛЬ_ТЕКСТ_E')
        ->not->toContain('F_СКРЫТАЯ_ПЛОЩАДКА')
        ->not->toContain('СЕКРЕТ_СКРЫТОЙ_ПЛОЩАДКИ_F1')
        ->not->toContain('F_ЧУЖАЯ_ЗАКУПКА')
        ->not->toContain('СЕКРЕТ_ЧУЖОЙ_ЗАКУПКИ_F2')
        ->not->toContain('ЛСР-01-КАНДИДАТ');

    // Отсутствие сетевых вызовов провайдера и новых задач Process Core.
    Http::assertNothingSent();
    expect(DB::table('prc_process_work')->count())->toBe($workCountBefore)
        ->and(DB::table('prc_operation_intents')->count())->toBe($intentCountBefore)
        ->and(DB::table('llm_provider_requests')->count())->toBe($llmRequestCountBefore)
        ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallCountBefore);
});

test('границы AzGuard (D01, I9): без права на анализ скрыты тип, сводка и число ТЗ; без права на закупку отказ до чтения; tenant_id IS NULL обязателен', function (): void {
    Http::fake();
    $fixtures = seedCanonicalPackageFixtures();

    // 1. Пользователь с правами на закупку, документы и сметы, но БЕЗ права на анализы.
    $withoutAnalyses = User::factory()->create();
    $this->actingAsWithPermissions($withoutAnalyses, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        DocumentPermission::ViewAny,
        DocumentPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $restrictedSnapshot = app(PackageReadRepository::class)->forProcurement(
        scope: packageReadScope(),
        procurementId: $fixtures['procurement1']->id,
    );

    $rowA = $restrictedSnapshot->documentById($fixtures['docA']->id);
    expect($restrictedSnapshot->capabilities->canReadAnalyses)->toBeFalse()
        ->and($restrictedSnapshot->capabilities->restrictedResources())->toBe(['analyses'])
        ->and($restrictedSnapshot->documentIds())->toBe([
            $fixtures['docA']->id,
            $fixtures['docB']->id,
            $fixtures['docC']->id,
        ])
        ->and($restrictedSnapshot->counts->withScreening)->toBe(0)
        ->and($restrictedSnapshot->counts->withTechSpecScreening)->toBe(0)
        ->and($restrictedSnapshot->counts->withPrimaryEstimate)->toBe(1)
        ->and($rowA?->screeningId)->toBeNull()
        ->and($rowA?->screeningDocumentType)->toBeNull()
        ->and($rowA?->screeningSummary)->toBeNull()
        ->and($rowA?->screeningDisposition)->toBeNull()
        ->and($rowA?->acceptedId)->toBeNull()
        ->and($rowA?->status)->toBe(PackageDocumentStatus::Pending)
        ->and($rowA?->reason)->toBe('analyses_restricted');

    $serializedRestricted = json_encode($restrictedSnapshot, JSON_THROW_ON_ERROR);
    expect($serializedRestricted)
        ->not->toContain('Актуальное ТЗ на поставку насосных агрегатов')
        ->not->toContain(AiDocumentType::TechSpec->value);

    // 2. Пользователь БЕЗ права на закупку получает отказ ДО чтения пакета (0 запросов к БД).
    $withoutProcurement = User::factory()->create();
    $this->actingAsWithPermissions($withoutProcurement, [
        DocumentPermission::ViewAny,
        DocumentPermission::View,
        AnalysisPermission::ViewAny,
        AnalysisPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $withoutProcurementScope = packageReadScope();
    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(fn () => app(PackageReadRepository::class)->forProcurement(
        scope: $withoutProcurementScope,
        procurementId: $fixtures['procurement1']->id,
    ))->toThrow(AuthorizationException::class);
    $deniedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($deniedQueries)->toBe([]);

    // 3. Пользователь с view_any, но БЕЗ procurement.view также получает отказ до чтения документов.
    $viewAnyOnly = User::factory()->create();
    $this->actingAsWithPermissions($viewAnyOnly, [
        ProcurementPermission::ViewAny,
        DocumentPermission::ViewAny,
        DocumentPermission::View,
    ]);

    $viewAnyOnlyScope = packageReadScope();
    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(fn () => app(PackageReadRepository::class)->forProcurement(
        scope: $viewAnyOnlyScope,
        procurementId: $fixtures['procurement1']->id,
    ))->toThrow(AuthorizationException::class);
    $viewAnyOnlySql = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect($viewAnyOnlySql)
        ->not->toContain('prc_documents')
        ->not->toContain('prc_ai_analyses')
        ->not->toContain('prc_estimates');

    // 4. Прямой вызов закупки со скрытой площадки (is_public=false) отклоняется даже для AnalystRole.
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $hiddenPlatform = Platform::query()->firstOrCreate(
        attributes: ['code' => Platform::TRAINING_CODE],
        values: Platform::factory()->training()->raw(),
    );
    $hiddenRegistry = Registry::query()->firstOrCreate(
        attributes: ['platform_id' => $hiddenPlatform->id, 'code' => 'training_reg'],
        values: ['name' => 'Служебный реестр', 'settings' => []],
    );
    $hiddenProcurement = Procurement::factory()->create([
        'registry_id' => $hiddenRegistry->id,
        'platform_id' => $hiddenPlatform->id,
    ]);

    expect(fn () => app(PackageReadRepository::class)->forProcurement(
        scope: packageReadScope(),
        procurementId: $hiddenProcurement->id,
    ))->toThrow(AuthorizationException::class);

    // 5. Жёсткий инвариант v1: tenant_id IS NULL (любой не-null tenantId отклоняется до обращения к БД).
    $tenantScope = packageReadScope(tenantId: 42);
    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(fn () => app(PackageReadRepository::class)->forProcurement(
        scope: $tenantScope,
        procurementId: $fixtures['procurement1']->id,
    ))->toThrow(InvalidArgumentException::class);
    $tenantQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($tenantQueries)->toBe([]);

    // 6. Пользователь с analysis.view_any, но БЕЗ analysis.view не видит тип, сводку и число ТЗ.
    $analysisViewAnyOnly = User::factory()->create();
    $this->actingAsWithPermissions($analysisViewAnyOnly, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        DocumentPermission::ViewAny,
        DocumentPermission::View,
        AnalysisPermission::ViewAny,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $analysisViewAnySnapshot = app(PackageReadRepository::class)->forProcurement(
        scope: packageReadScope(),
        procurementId: $fixtures['procurement1']->id,
    );
    expect($analysisViewAnySnapshot->counts->withScreening)->toBe(0)
        ->and($analysisViewAnySnapshot->counts->withTechSpecScreening)->toBe(0)
        ->and($analysisViewAnySnapshot->documentById($fixtures['docA']->id)?->screeningSummary)->toBeNull()
        ->and($analysisViewAnySnapshot->documentById($fixtures['docA']->id)?->screeningDocumentType)->toBeNull();

    // 7. Пользователь БЕЗ права на документы получает partial-снимок без чтения таблиц документов/анализов/смет.
    $withoutDocuments = User::factory()->create();
    $this->actingAsWithPermissions($withoutDocuments, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
    ]);

    $withoutDocumentsScope = packageReadScope();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $noDocsSnapshot = app(PackageReadRepository::class)->forProcurement(
        scope: $withoutDocumentsScope,
        procurementId: $fixtures['procurement1']->id,
    );
    $noDocsSql = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect($noDocsSnapshot->coverage)->toBe(PackageCoverage::Partial)
        ->and($noDocsSnapshot->capabilities->canReadDocuments)->toBeFalse()
        ->and($noDocsSnapshot->counts->totalDocs)->toBe(0)
        ->and($noDocsSnapshot->documents)->toBe([])
        ->and($noDocsSql)
        ->not->toContain('prc_documents')
        ->not->toContain('prc_ai_analyses')
        ->not->toContain('prc_estimates');

    // 8. Пользователь БЕЗ права на сметы не получает primaryEstimateIds и withPrimaryEstimate.
    $withoutEstimates = User::factory()->create();
    $this->actingAsWithPermissions($withoutEstimates, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        DocumentPermission::ViewAny,
        DocumentPermission::View,
        AnalysisPermission::ViewAny,
        AnalysisPermission::View,
    ]);

    $noEstSnapshot = app(PackageReadRepository::class)->forProcurement(
        scope: packageReadScope(),
        procurementId: $fixtures['procurement1']->id,
    );
    expect($noEstSnapshot->capabilities->canReadEstimates)->toBeFalse()
        ->and($noEstSnapshot->counts->withPrimaryEstimate)->toBe(0)
        ->and($noEstSnapshot->primaryEstimateIds())->toBe([]);
});

test('вложенный файл с недоступным предком не открывает имя и путь через предка и проверяет политику видимости на каждом переходе', function (): void {
    Http::fake();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $hiddenPlatform = Platform::query()->firstOrCreate(
        attributes: ['code' => Platform::TRAINING_CODE],
        values: Platform::factory()->training()->raw(),
    );

    // Сценарий 1: предок на скрытой площадке; дочерний файл без собственной связи в prc_procurement_documents
    // не должен попадать в рабочий состав и не должен раскрывать имя/путь предка.
    $hiddenArchive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $hiddenPlatform->id,
        'title' => 'СЕКРЕТНЫЙ_АРХИВ_СКРЫТОЙ_ПЛОЩАДКИ.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
    ]);
    $hiddenArchiveVersion = DocumentVersion::factory()->for($hiddenArchive)->create();

    $orphanNested = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $hiddenArchive->id,
        'archive_depth' => 1,
        'title' => 'Вложение_без_собственной_связи.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    DocumentVersion::factory()->for($orphanNested)->create([
        'parent_version_id' => $hiddenArchiveVersion->id,
        'archive_entry_path' => 'СЕКРЕТНЫЙ_АРХИВ/внутри/файл.pdf',
    ]);

    // Сценарий 2: многоуровневая цепочка root -> mid -> leaf.
    // Политика видимости $scope->documents скрывает root, но оставляет mid и leaf;
    // у leaf есть собственная активная связь в prc_procurement_documents -> leaf виден,
    // но parentDocumentId, parentVersionId, parentTitle и archiveEntryPath строго null!
    $rootArchive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'КОРНЕВОЙ_ЗАКРЫТЫЙ_АРХИВ.rar',
        'extension' => 'rar',
        'status' => DocumentStatus::Expanded,
    ]);
    $rootVer = DocumentVersion::factory()->for($rootArchive)->create();

    $midArchive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $rootArchive->id,
        'archive_depth' => 1,
        'title' => 'ПРОМЕЖУТОЧНЫЙ_АРХИВ.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
    ]);
    $midVer = DocumentVersion::factory()->for($midArchive)->create([
        'parent_version_id' => $rootVer->id,
        'archive_entry_path' => 'КОРНЕВОЙ/промежуточный.zip',
    ]);

    $leafWithOwnLink = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $midArchive->id,
        'archive_depth' => 2,
        'title' => 'Самостоятельный_файл_из_архива.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    DocumentVersion::factory()->for($leafWithOwnLink)->create([
        'parent_version_id' => $midVer->id,
        'archive_entry_path' => 'КОРНЕВОЙ/промежуточный/секретный_путь.pdf',
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $leafWithOwnLink->id,
        'observed_at' => now(),
        'removed_at' => null,
    ]);

    // Сценарий 3: полностью видимая и активная цепочка visibleArchive -> visibleChild.
    $visibleArchive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Открытый_архив.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
    ]);
    $visibleArchiveVer = DocumentVersion::factory()->for($visibleArchive)->create();

    $visibleChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $visibleArchive->id,
        'archive_depth' => 1,
        'title' => 'Открытое_вложение.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    DocumentVersion::factory()->for($visibleChild)->create([
        'parent_version_id' => $visibleArchiveVer->id,
        'archive_entry_path' => 'Открытый_архив/Открытое_вложение.pdf',
    ]);

    // Имитируем политику видимости документов, исключающую $rootArchive.
    $policyScope = new PackageReadScope(
        procurements: ProcurementResource::ownerVisibilityQuery(),
        documents: DocumentResource::ownerVisibilityQuery()->where('prc_documents.id', '!=', $rootArchive->id),
        analyses: AnalysisResource::ownerVisibilityQuery(),
        estimates: EstimateResource::ownerVisibilityQuery(),
    );

    $snapshot = app(PackageReadRepository::class)->forProcurement($policyScope, $procurement->id);

    // В рабочем составе: leafWithOwnLink (по собственной связи, но без предка/пути), visibleArchive и visibleChild.
    // orphanNested и midArchive (без собственной связи при скрытом корне) исключены!
    expect($snapshot->documentIds())->toBe([
        $leafWithOwnLink->id,
        $visibleArchive->id,
        $visibleChild->id,
    ]);

    $leafRow = $snapshot->documentById($leafWithOwnLink->id);
    expect($leafRow)->not->toBeNull()
        ->and($leafRow?->parentDocumentId)->toBeNull()
        ->and($leafRow?->parentVersionId)->toBeNull()
        ->and($leafRow?->parentTitle)->toBeNull()
        ->and($leafRow?->archiveEntryPath)->toBeNull();

    $visibleChildRow = $snapshot->documentById($visibleChild->id);
    expect($visibleChildRow)->not->toBeNull()
        ->and($visibleChildRow?->parentDocumentId)->toBe($visibleArchive->id)
        ->and($visibleChildRow?->parentVersionId)->toBe($visibleArchiveVer->id)
        ->and($visibleChildRow?->parentTitle)->toBe('Открытый_архив.zip')
        ->and($visibleChildRow?->archiveEntryPath)->toBe('Открытый_архив/Открытое_вложение.pdf');

    $serialized = json_encode($snapshot, JSON_THROW_ON_ERROR);
    expect($serialized)
        ->not->toContain('СЕКРЕТНЫЙ_АРХИВ')
        ->not->toContain('КОРНЕВОЙ_ЗАКРЫТЫЙ_АРХИВ')
        ->not->toContain('ПРОМЕЖУТОЧНЫЙ_АРХИВ')
        ->not->toContain('секретный_путь.pdf');
});

test('100%-ная раскладка Zero Silent Loss покрывает все 5 состояний и безопасно обрабатывает повреждённый результат скрининга', function (): void {
    Http::fake();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    // 1. analyzed (подтверждённый экспертом скрининг ТЗ).
    $docAnalyzed = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verAnalyzed = DocumentVersion::factory()->for($docAnalyzed)->create();
    Analysis::factory()->create([
        'document_version_id' => $verAnalyzed->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'review_status' => ReviewStatus::Approved,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(summary: 'ТЗ на монтаж вентиляции'),
    ]);

    // 2. classified_skip (файл электронной подписи .sig).
    $docSig = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'document.pdf.sig',
        'extension' => 'sig',
        'status' => DocumentStatus::Unprocessable,
        'unprocessable_reason' => UnprocessableReason::SignatureFile,
    ]);

    // 3. classified_skip (скрининг disposition=ignore).
    $docIgnored = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verIgnored = DocumentVersion::factory()->for($docIgnored)->create();
    Analysis::factory()->create([
        'document_version_id' => $verIgnored->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Unknown->value,
        'result' => packageScreeningResult(
            summary: 'Памятка участнику закупки',
            documentType: AiDocumentType::Unknown,
            disposition: ScreeningDisposition::Ignore,
            reason: ScreeningDecisionReason::IgnoreRule,
        ),
    ]);

    // 4. pending (ссылка без версии).
    $docPending = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Discovered,
        'source_url' => 'https://zakupki.gov.ru/filestore/pending.pdf',
    ]);

    // 5. tool_failure (Signal 11 / conversion_failed).
    $docToolFail = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'broken.doc',
        'extension' => 'doc',
        'status' => DocumentStatus::Unprocessable,
        'unprocessable_reason' => UnprocessableReason::ConversionFailed,
    ]);

    // 6. source_unavailable (версия с выселенным блобом без живых представлений).
    $docUnavailable = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Downloaded,
    ]);
    $verUnavailable = DocumentVersion::factory()->for($docUnavailable)->create();
    DB::table('prc_document_blobs')
        ->where('id', $verUnavailable->blob_id)
        ->update([
            'deletion_marked_at' => now()->subMinute(),
            'evicted_at' => now(),
        ]);

    // 7. Повреждённый payload скрининга (confidence вне [0, 1] -> storedScreeningResult() === null, без исключения и сырого JSON).
    $docCorruptScreening = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verCorrupt = DocumentVersion::factory()->for($docCorruptScreening)->create();
    Analysis::factory()->create([
        'document_version_id' => $verCorrupt->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => [
            'schema_version' => 2,
            'screening' => ['confidence' => 999, 'summary' => 'RAW_BROKEN_PAYLOAD'],
            'decision' => ['disposition' => 'retain', 'reason' => 'known_type_no_analyzer', 'extraction_dispatched' => false],
        ],
    ]);

    // 8. tool_failure по заблокированной extraction-работе (привязка через analysis_run_id по prc_process_work_owner_check).
    $docExtractionBlocked = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'blocked_estimate.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verExtractionBlocked = DocumentVersion::factory()->for($docExtractionBlocked)->create();
    $blockedRunId = createAnalysisRunForVersion($verExtractionBlocked, published: false, runRole: 'default');
    DB::table('prc_document_versions')->where('id', $verExtractionBlocked->id)->update([
        'current_analysis_run_id' => $blockedRunId,
    ]);
    Analysis::factory()->create([
        'document_version_id' => $verExtractionBlocked->id,
        'analysis_run_id' => $blockedRunId,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => packageScreeningResult(
            summary: 'Смета с заблокированным извлечением',
            documentType: AiDocumentType::Estimate,
            disposition: ScreeningDisposition::Extract,
            reason: ScreeningDecisionReason::AnalyzerAvailable,
            cardinality: EstimateCardinality::Single,
        ),
    ]);
    DB::table('prc_process_work')->insert([
        'id' => (string) Str::uuid7(),
        'stage' => StageCode::Extraction->value,
        'work_key' => DB::raw("decode('".hash('sha256', 'blocked-ext-'.$blockedRunId)."', 'hex')"),
        'work_identity' => json_encode(['run_id' => $blockedRunId], JSON_THROW_ON_ERROR),
        'work_identity_schema_version' => 1,
        'input_revision' => 1,
        'input_hash' => DB::raw("decode('".hash('sha256', 'blocked-in-'.$blockedRunId)."', 'hex')"),
        'input_payload' => json_encode(['run_id' => $blockedRunId], JSON_THROW_ON_ERROR),
        'input_schema_version' => 1,
        'state' => WorkState::Blocked->value,
        'reason_code' => 'document_quality',
        'cohort_key' => 'manual',
        'analysis_run_id' => $blockedRunId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 9. Отклонённый экспертом скрининг (review_status = rejected) не считается принятым.
    $docRejectedScreening = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verRejected = DocumentVersion::factory()->for($docRejectedScreening)->create();
    Analysis::factory()->create([
        'document_version_id' => $verRejected->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'review_status' => ReviewStatus::Rejected,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageScreeningResult(summary: 'ОТКЛОНЁННЫЙ_СКРИНИНГ'),
    ]);

    // 10. Legacy-смета без analysis_run_id (активная legacy-запись учитывается, superseded — нет).
    $docLegacyEstimate = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verLegacyEstimate = DocumentVersion::factory()->for($docLegacyEstimate)->create();
    $supersededLegacyAnalysis = Analysis::factory()->create([
        'document_version_id' => $verLegacyEstimate->id,
        'analysis_run_id' => null,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'superseded_at' => now()->subMinute(),
    ]);
    $activeLegacyAnalysis = Analysis::factory()->create([
        'document_version_id' => $verLegacyEstimate->id,
        'analysis_run_id' => null,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'superseded_at' => null,
    ]);
    $supersededLegacyEstimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verLegacyEstimate->id,
        'analysis_id' => $supersededLegacyAnalysis->id,
        'analysis_run_id' => null,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    $activeLegacyEstimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verLegacyEstimate->id,
        'analysis_id' => $activeLegacyAnalysis->id,
        'analysis_run_id' => null,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    $snapshot = app(PackageReadRepository::class)->forProcurement(packageReadScope(), $procurement->id);

    expect($snapshot->counts->totalDocs)->toBe(10)
        ->and($snapshot->counts->analyzed)->toBe(3)
        ->and($snapshot->counts->classifiedSkip)->toBe(2)
        ->and($snapshot->counts->pending)->toBe(2)
        ->and($snapshot->counts->toolFailure)->toBe(2)
        ->and($snapshot->counts->sourceUnavailable)->toBe(1)
        ->and(
            $snapshot->counts->analyzed
            + $snapshot->counts->classifiedSkip
            + $snapshot->counts->pending
            + $snapshot->counts->toolFailure
            + $snapshot->counts->sourceUnavailable
        )->toBe($snapshot->counts->totalDocs)
        ->and($snapshot->documentById($docAnalyzed->id)?->isScreeningApproved())->toBeTrue()
        ->and($snapshot->documentById($docSig->id)?->status)->toBe(PackageDocumentStatus::ClassifiedSkip)
        ->and($snapshot->documentById($docIgnored->id)?->status)->toBe(PackageDocumentStatus::ClassifiedSkip)
        ->and($snapshot->documentById($docPending->id)?->status)->toBe(PackageDocumentStatus::Pending)
        ->and($snapshot->documentById($docToolFail->id)?->status)->toBe(PackageDocumentStatus::ToolFailure)
        ->and($snapshot->documentById($docToolFail->id)?->reason)->toBe('conversion_failed')
        ->and($snapshot->documentById($docUnavailable->id)?->status)->toBe(PackageDocumentStatus::SourceUnavailable)
        ->and($snapshot->documentById($docUnavailable->id)?->reason)->toBe('artifacts_unavailable')
        ->and($snapshot->documentById($docCorruptScreening->id)?->screeningResultReadable)->toBeFalse()
        ->and($snapshot->documentById($docCorruptScreening->id)?->screeningSummary)->toBeNull()
        ->and($snapshot->documentById($docExtractionBlocked->id)?->status)->toBe(PackageDocumentStatus::ToolFailure)
        ->and($snapshot->documentById($docExtractionBlocked->id)?->reason)->toBe('extraction_failed')
        ->and($snapshot->documentById($docRejectedScreening->id)?->screeningId)->toBeNull()
        ->and($snapshot->documentById($docRejectedScreening->id)?->screeningSummary)->toBeNull()
        ->and($snapshot->documentById($docRejectedScreening->id)?->status)->toBe(PackageDocumentStatus::Pending)
        ->and($snapshot->documentById($docLegacyEstimate->id)?->primaryEstimateIds)->toBe([$activeLegacyEstimate->id])
        ->and($snapshot->documentById($docLegacyEstimate->id)?->primaryEstimateIds)->not->toContain($supersededLegacyEstimate->id);
});

test('при смене состава между чтениями репозиторий перечитывает один раз, а при повторной смене возвращает stale', function (): void {
    Http::fake();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $ver1 = DocumentVersion::factory()->for($doc)->create(['filename' => 'v1.pdf']);
    $ver2 = null;

    // 1. Однократное изменение между чтениями -> успешное перечитывание со второй попытки.
    $retryRepo = new PackageReadRepository(afterSnapshotRead: function (int $attempt) use ($doc, &$ver2): void {
        if ($attempt === 1) {
            $ver2 = DocumentVersion::factory()->for($doc)->create(['filename' => 'v2.pdf']);
        }
    });

    $retriedSnapshot = $retryRepo->forProcurement(packageReadScope(), $procurement->id);

    expect($ver2)->not->toBeNull()
        ->and($retriedSnapshot->isStale())->toBeFalse()
        ->and($retriedSnapshot->readAttempts)->toBe(2)
        ->and($retriedSnapshot->documentById($doc->id)?->versionId)->toBe($ver2?->id)
        ->and($retriedSnapshot->documentById($doc->id)?->versionId)->not->toBe($ver1->id);

    // 2. Постоянное изменение состава на обеих попытках -> возврат stale без бесконечного цикла.
    $staleRepo = new PackageReadRepository(afterSnapshotRead: function (int $attempt) use ($procurement): void {
        DB::table('prc_procurements')
            ->where('id', $procurement->id)
            ->increment('head_generation');
    });

    $staleSnapshot = $staleRepo->forProcurement(packageReadScope(), $procurement->id);

    expect($staleSnapshot->isStale())->toBeTrue()
        ->and($staleSnapshot->coverage)->toBe(PackageCoverage::Stale)
        ->and($staleSnapshot->readAttempts)->toBe(2)
        ->and($staleSnapshot->staleReason)->toBe('composition_changed_during_read');
});

test('число SQL-запросов одинаково для 1 и 25 документов (без N+1) и без побочных эффектов', function (): void {
    Http::fake();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $seedDocuments = static function (Procurement $procurement, int $count): void {
        for ($i = 1; $i <= $count; $i++) {
            $doc = Document::factory()->create([
                'procurement_id' => $procurement->id,
                'platform_id' => $procurement->platform_id,
                'title' => "Документ_{$i}.xlsx",
                'extension' => 'xlsx',
                'status' => DocumentStatus::Prepared,
            ]);
            $ver = DocumentVersion::factory()->for($doc)->create(['filename' => "doc_{$i}.xlsx"]);
            Analysis::factory()->create([
                'document_version_id' => $ver->id,
                'step' => AnalysisStep::Screening,
                'status' => AnalysisStatus::Succeeded,
                'document_type' => AiDocumentType::Estimate->value,
                'result' => packageScreeningResult(
                    summary: "Смета №{$i}",
                    documentType: AiDocumentType::Estimate,
                    disposition: ScreeningDisposition::Extract,
                    reason: ScreeningDecisionReason::AnalyzerAvailable,
                    cardinality: EstimateCardinality::Single,
                ),
            ]);
            $runId = createAnalysisRunForVersion($ver, published: true);
            Estimate::factory()->create([
                'analysis_id' => null,
                'analysis_run_id' => $runId,
                'document_version_id' => $ver->id,
                'procurement_id' => $procurement->id,
                'platform_id' => $procurement->platform_id,
                'estimate_number' => "ЛСР-{$i}",
                'total_amount' => '10000.00',
                'currency' => 'RUB',
                'validation_status' => EstimateValidationStatus::Valid->value,
            ]);
        }
    };

    $smallProcurement = Procurement::factory()->create();
    $seedDocuments($smallProcurement, 1);

    $largeProcurement = Procurement::factory()->create();
    $seedDocuments($largeProcurement, 25);

    $repository = app(PackageReadRepository::class);

    // Прогрев кешей прав AzGuard перед замером (как в AnalysisResourceTest).
    $repository->forProcurement(packageReadScope(), $smallProcurement->id);

    $smallScope = packageReadScope();
    $largeScope = packageReadScope();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $smallSnapshot = $repository->forProcurement($smallScope, $smallProcurement->id);
    $oneDocQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    $largeSnapshot = $repository->forProcurement($largeScope, $largeProcurement->id);
    $twentyFiveDocsQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($smallSnapshot->counts->totalDocs)->toBe(1)
        ->and($largeSnapshot->counts->totalDocs)->toBe(25)
        ->and($largeSnapshot->counts->withPrimaryEstimate)->toBe(25)
        ->and($largeSnapshot->counts->withScreening)->toBe(25)
        ->and($largeSnapshot->coverage)->toBe(PackageCoverage::Complete)
        ->and($twentyFiveDocsQueryCount)->toBe($oneDocQueryCount);

    Http::assertNothingSent();
});

test('заменённые анализы (superseded_at) не подменяют активный результат, колонка is_shadow отсутствует, а без права на анализ скрываются сбои extraction/publication', function (): void {
    Http::fake();
    expect(Schema::hasColumn('prc_ai_analyses', 'is_shadow'))->toBeFalse();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    // 1. Заменённый исторический скрининг (superseded_at != null) + активный на той же версии.
    $docSuperseded = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документ_с_перепрогоном_скрининга.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verSuperseded = DocumentVersion::factory()->for($docSuperseded)->create();
    $oldScreening = Analysis::factory()->create([
        'document_version_id' => $verSuperseded->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Unknown->value,
        'superseded_at' => now()->subMinute(),
        'result' => packageScreeningResult(
            summary: 'ЗАМЕНЁННЫЙ_СЕКРЕТ_НЕ_ДОЛЖЕН_ПОПАСТЬ',
            documentType: AiDocumentType::Unknown,
            disposition: ScreeningDisposition::Ignore,
            reason: ScreeningDecisionReason::IgnoreRule,
        ),
    ]);
    $realScreening = Analysis::factory()->create([
        'document_version_id' => $verSuperseded->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'parent_analysis_id' => $oldScreening->id,
        'superseded_at' => null,
        'result' => packageScreeningResult(summary: 'БОЕВОЕ_ТЗ_ОСНОВНОЕ'),
    ]);

    // 2. Документ без основной сметы с заблокированной extraction-работой.
    $docBlocked = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документ_со_сбоем_извлечения.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verBlocked = DocumentVersion::factory()->for($docBlocked)->create();
    $blockedRunId = createAnalysisRunForVersion($verBlocked, published: false, runRole: 'default');
    DB::table('prc_document_versions')->where('id', $verBlocked->id)->update([
        'current_analysis_run_id' => $blockedRunId,
    ]);
    DB::table('prc_process_work')->insert([
        'id' => (string) Str::uuid7(),
        'stage' => StageCode::Extraction->value,
        'work_key' => DB::raw("decode('".hash('sha256', 'shadow-blocked-ext-'.$blockedRunId)."', 'hex')"),
        'work_identity' => json_encode(['run_id' => $blockedRunId], JSON_THROW_ON_ERROR),
        'work_identity_schema_version' => 1,
        'input_revision' => 1,
        'input_hash' => DB::raw("decode('".hash('sha256', 'shadow-blocked-in-'.$blockedRunId)."', 'hex')"),
        'input_payload' => json_encode(['run_id' => $blockedRunId], JSON_THROW_ON_ERROR),
        'input_schema_version' => 1,
        'state' => WorkState::Blocked->value,
        'reason_code' => 'document_quality',
        'cohort_key' => 'manual',
        'analysis_run_id' => $blockedRunId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $fullSnapshot = app(PackageReadRepository::class)->forProcurement(packageReadScope(), $procurement->id);
    $supersededRow = $fullSnapshot->documentById($docSuperseded->id);
    expect($supersededRow?->screeningId)->toBe($realScreening->id)
        ->and($supersededRow?->screeningId)->not->toBe($oldScreening->id)
        ->and($supersededRow?->screeningDocumentType)->toBe(AiDocumentType::TechSpec)
        ->and($supersededRow?->screeningSummary)->toBe('БОЕВОЕ_ТЗ_ОСНОВНОЕ')
        ->and($supersededRow?->status)->toBe(PackageDocumentStatus::Analyzed)
        ->and($fullSnapshot->documentById($docBlocked->id)?->status)->toBe(PackageDocumentStatus::ToolFailure)
        ->and($fullSnapshot->documentById($docBlocked->id)?->reason)->toBe('extraction_failed')
        ->and(json_encode($fullSnapshot, JSON_THROW_ON_ERROR))
        ->not->toContain('ЗАМЕНЁННЫЙ_СЕКРЕТ_НЕ_ДОЛЖЕН_ПОПАСТЬ');

    // Пользователь с правами на закупку, документы и сметы, но БЕЗ права на анализ,
    // не должен узнавать о сбое стадии extraction/publication.
    $withoutAnalyses = User::factory()->create();
    $this->actingAsWithPermissions($withoutAnalyses, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        DocumentPermission::ViewAny,
        DocumentPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $restrictedSnapshot = app(PackageReadRepository::class)->forProcurement(packageReadScope(), $procurement->id);
    expect($restrictedSnapshot->documentById($docBlocked->id)?->status)->toBe(PackageDocumentStatus::Pending)
        ->and($restrictedSnapshot->documentById($docBlocked->id)?->reason)->toBe('analyses_restricted')
        ->and($restrictedSnapshot->counts->toolFailure)->toBe(0);

    Http::assertNothingSent();
});
