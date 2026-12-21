<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchMode;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchQuery;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Intelligence\Baseline\BaselineSearchRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @param  list<string>  $tags
 * @return array<string, mixed>
 */
function baselineScreeningResult(
    string $summary,
    array $tags = [],
    ScreeningDisposition $disposition = ScreeningDisposition::Retain,
    ScreeningDecisionReason $reason = ScreeningDecisionReason::KnownTypeNoAnalyzer,
    EstimateCardinality $cardinality = EstimateCardinality::None,
): array {
    return [
        'schema_version' => 2,
        'screening' => [
            'confidence' => 0.92,
            'summary' => $summary,
            'estimate_cardinality' => $cardinality->value,
            'tags' => $tags,
            'classification_note' => null,
            'page_count_estimate' => 4,
        ],
        'decision' => [
            'disposition' => $disposition->value,
            'reason' => $reason->value,
            'extraction_dispatched' => $disposition === ScreeningDisposition::Extract,
        ],
    ];
}

function baselineFullScope(?int $tenantId = null): PackageReadScope
{
    return new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: Analysis::query(),
        estimates: Estimate::query(),
        tenantId: $tenantId,
    );
}

function baselineCreateRunForVersion(DocumentVersion $version, bool $published, string $role = 'default'): string
{
    $repr = DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Text,
    ]);

    $reprHashHex = (string) DB::table('prc_document_representations')
        ->where('id', $repr->id)
        ->selectRaw("encode(content_hash, 'hex') AS hex")
        ->value('hex');

    $runId = (string) Str::uuid7();
    $recipeHashHex = hash('sha256', 'baseline-recipe-'.$runId);

    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'recipe_json' => json_encode(['version' => 1, 'role' => $role], JSON_THROW_ON_ERROR),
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
        'requested_reason' => $role,
        'publication_status' => $published ? 'published' : 'unpublished',
        'publication_digest' => $published ? DB::raw("decode('".hash('sha256', 'baseline-pub-'.$runId)."', 'hex')") : null,
        'run_role' => $role,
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
 * @param  list<string>  $tags
 * @return array{document: Document, version: DocumentVersion, analysis: Analysis}
 */
function baselineAttachScreening(
    Procurement $procurement,
    string $summary,
    AiDocumentType $documentType = AiDocumentType::ContractDraft,
    array $tags = [],
    string $title = 'Документ.docx',
): array {
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => $title,
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create(['filename' => $title]);
    $analysis = Analysis::factory()->create([
        'document_version_id' => $ver->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => $documentType->value,
        'result' => baselineScreeningResult(summary: $summary, tags: $tags),
    ]);

    return ['document' => $doc, 'version' => $ver, 'analysis' => $analysis];
}

it('Q01 isolated: finds procurement by card title in A, B1 and B2 without confirming supply', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Замена насосов']);
    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    foreach ([BaselineSearchMode::A, BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $result = $repo->search($scope, new BaselineSearchQuery(mode: $mode, search: 'насос'));

        expect($result->total)->toBe(1)
            ->and($result->allProcurementIds)->toBe([$procurement->id])
            ->and($result->topFiveProcurementIds)->toBe([$procurement->id])
            ->and($result->hits)->toHaveCount(1)
            ->and($result->hits[0]->fields())->toContain('prc_procurements.title')
            ->and($result->hits[0]->confirmsMandatorySupply())->toBeFalse()
            ->and($result->elapsedMs)->toBeGreaterThanOrEqual(0.0);
    }
});

it('Q02 isolated: finds screening summary in B1/B2 but not in A', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Ремонт объекта']);
    $attached = baselineAttachScreening($procurement, summary: 'насосы для станции');
    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    $a = $repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::A, search: 'насос'));
    expect($a->total)->toBe(0)->and($a->allProcurementIds)->toBe([]);

    foreach ([BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, search: 'насос'));

        expect($res->total)->toBe(1)
            ->and($res->allProcurementIds)->toBe([$procurement->id])
            ->and($res->hits[0]->reasons)->toHaveCount(1)
            ->and($res->hits[0]->reasons[0]['source'])->toBe('screening')
            ->and($res->hits[0]->reasons[0]['field'])->toBe('prc_ai_analyses.result.screening.summary')
            ->and($res->hits[0]->reasons[0]['analysis_id'])->toBe($attached['analysis']->id)
            ->and($res->hits[0]->confirmsMandatorySupply())->toBeFalse();
    }
});

it('Q03 & Q04 isolated: exact screening tag matches in B1/B2, prefix does not, A marks unsupportedFilter', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Текущее обслуживание']);
    $attached = baselineAttachScreening($procurement, summary: 'Общее описание работ', tags: ['вентиляция']);
    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    // Q03: точный тег 'вентиляция'
    $a = $repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::A, tag: 'вентиляция'));
    expect($a->total)->toBe(0)->and($a->unsupportedFilter)->toBeTrue();

    foreach ([BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, tag: 'вентиляция'));

        expect($res->total)->toBe(1)
            ->and($res->unsupportedFilter)->toBeFalse()
            ->and($res->allProcurementIds)->toBe([$procurement->id])
            ->and($res->hits[0]->reasons[0]['source'])->toBe('screening')
            ->and($res->hits[0]->reasons[0]['field'])->toBe('prc_ai_analyses.result.screening.tags')
            ->and($res->hits[0]->reasons[0]['match_kind'])->toBe('tag')
            ->and($res->hits[0]->reasons[0]['analysis_id'])->toBe($attached['analysis']->id);
    }

    // Q04: префикс 'вент' НЕ совпадает с точным тегом 'вентиляция'
    foreach ([BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, tag: 'вент'));

        expect($res->total)->toBe(0)
            ->and($res->allProcurementIds)->toBe([])
            ->and($res->hits)->toBe([]);
    }
});

it('Q05 isolated: word only in superseded/previous version yields 0 hits in A, B1 and B2', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Капитальный ремонт']);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ТЗ.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $oldVersion = DocumentVersion::factory()->for($doc)->create(['filename' => 'tz_v1.docx']);
    Analysis::factory()->create([
        'document_version_id' => $oldVersion->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => baselineScreeningResult(summary: 'Требуется калорифер приточный'),
    ]);

    // Новая текущая версия (current_version_id обновляется фабрикой/хуком DocumentVersion).
    $currentVersion = DocumentVersion::factory()->for($doc)->create(['filename' => 'tz_v2.docx']);
    $doc->forceFill(['current_version_id' => $currentVersion->id])->save();
    Analysis::factory()->create([
        'document_version_id' => $currentVersion->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => baselineScreeningResult(summary: 'Актуальная версия без оборудования'),
    ]);

    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    foreach ([BaselineSearchMode::A, BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, search: 'калорифер'));
        expect($res->total)->toBe(0)->and($res->allProcurementIds)->toBe([]);
    }
});

it('Q06 isolated: negated mention returns mention reason without confirming mandatory supply', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Плановые работы']);
    baselineAttachScreening($procurement, summary: 'Поставка компрессора не требуется');
    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    $res = $repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::B1, search: 'компрессор'));

    expect($res->total)->toBe(1)
        ->and($res->hits[0]->reasons)->toHaveCount(1)
        ->and($res->hits[0]->reasons[0]['source'])->toBe('screening')
        ->and($res->hits[0]->reasons[0]['match_kind'])->toBe('summary_mention')
        ->and($res->hits[0]->reasons[0]['is_confirmed_requirement'])->toBeFalse()
        ->and($res->hits[0]->confirmsMandatorySupply())->toBeFalse();
});

it('Q07 isolated: item in primary non-duplicate estimate is found in B2 but not B1 or A', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Отделка помещений']);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Смета.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create(['filename' => 'smeta.xlsx']);
    $runId = baselineCreateRunForVersion($ver, published: true, role: 'default');
    $estimate = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $runId,
        'document_version_id' => $ver->id,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    $item = EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'name' => 'Монтаж электрического конвектора',
    ]);

    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    expect($repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::A, search: 'конвектор'))->total)->toBe(0);
    expect($repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::B1, search: 'конвектор'))->total)->toBe(0);

    $b2 = $repo->search($scope, new BaselineSearchQuery(mode: BaselineSearchMode::B2, search: 'конвектор'));
    expect($b2->total)->toBe(1)
        ->and($b2->allProcurementIds)->toBe([$procurement->id])
        ->and($b2->hits[0]->reasons)->toHaveCount(1)
        ->and($b2->hits[0]->reasons[0]['source'])->toBe('estimate_item')
        ->and($b2->hits[0]->reasons[0]['field'])->toBe('prc_estimate_items.name')
        ->and($b2->hits[0]->reasons[0]['estimate_id'])->toBe($estimate->id)
        ->and($b2->hits[0]->reasons[0]['estimate_item_id'])->toBe($item->id)
        ->and($b2->hits[0]->confirmsMandatorySupply())->toBeFalse();
});

it('Q08 isolated: groups by procurement BEFORE LIMIT=1 and preserves both visible reasons', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Обслуживание систем']);
    $first = baselineAttachScreening($procurement, summary: 'Замена воздушного фильтра на этаже 1', title: 'Doc1.docx');
    $second = baselineAttachScreening($procurement, summary: 'Промывка сетчатого фильтра в подвале', title: 'Doc2.docx');
    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    foreach ([BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, search: 'фильтр', page: 1, perPage: 1));

        expect($res->total)->toBe(1)
            ->and($res->allProcurementIds)->toBe([$procurement->id])
            ->and($res->hits)->toHaveCount(1)
            ->and($res->hits[0]->procurementId)->toBe($procurement->id)
            ->and($res->hits[0]->reasons)->toHaveCount(2);

        $analysisIds = array_column($res->hits[0]->reasons, 'analysis_id');
        expect($analysisIds)->toBe([$first['analysis']->id, $second['analysis']->id]);
    }
});

it('Q09 isolated: forbidden analysis returns 0 cards, 0 hints and total=0', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Модернизация здания']);
    baselineAttachScreening($procurement, summary: 'Поставка пластинчатого рекуператора');
    $repo = new BaselineSearchRepository;

    // 1. Нет прав на чтение анализов вообще (analyses = null).
    $noAnalysisScope = new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: null,
        estimates: Estimate::query(),
    );

    // 2. Анализы отфильтрованы областью AzGuard.
    $restrictedAnalysisScope = new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: Analysis::query()->whereRaw('1 = 0'),
        estimates: Estimate::query(),
    );

    foreach ([$noAnalysisScope, $restrictedAnalysisScope] as $scope) {
        foreach ([BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
            $res = $repo->search($scope, new BaselineSearchQuery(mode: $mode, search: 'рекуператор'));

            expect($res->total)->toBe(0)
                ->and($res->allProcurementIds)->toBe([])
                ->and($res->topFiveProcurementIds)->toBe([])
                ->and($res->hits)->toBe([]);
        }
    }
});

it('Q10 isolated: empty search keeps activeScreening, excludes removed links/candidates, handles unknown and mode A safely', function (): void {
    $procurement = Procurement::factory()->create(['title' => 'Комплексные работы']);

    // 1. Активный разрешённый ТЗ с пустой сводкой — ДОЛЖЕН совпасть.
    $liveTechSpec = baselineAttachScreening(
        $procurement,
        summary: '',
        documentType: AiDocumentType::TechSpec,
        title: 'Live_TZ.docx',
    );

    // 2. Снятая связь в prc_procurement_documents — НЕ должен совпасть.
    $removed = baselineAttachScreening(
        $procurement,
        summary: '',
        documentType: AiDocumentType::TechSpec,
        title: 'Removed_TZ.docx',
    );
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $removed['document']->id,
        'observed_at' => now()->subHour(),
        'removed_at' => now()->subMinute(),
    ]);

    // 3. Кандидат вместо основной сметы (не влияет на фильтр ТЗ).
    $candDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Candidate.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $candVer = DocumentVersion::factory()->for($candDoc)->create(['filename' => 'cand.xlsx']);
    $candRunId = baselineCreateRunForVersion($candVer, published: false, role: 'candidate');
    Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $candRunId,
        'document_version_id' => $candVer->id,
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
    ]);

    $repo = new BaselineSearchRepository;
    $scope = baselineFullScope();

    // TechSpec -> находит только живой активный ТЗ (1 причина, снятая связь исключена).
    $b1Tech = $repo->search($scope, new BaselineSearchQuery(
        mode: BaselineSearchMode::B1,
        search: '',
        documentType: AiDocumentType::TechSpec,
    ));
    expect($b1Tech->total)->toBe(1)
        ->and($b1Tech->hits[0]->reasons)->toHaveCount(1)
        ->and($b1Tech->hits[0]->reasons[0]['analysis_id'])->toBe($liveTechSpec['analysis']->id)
        ->and($b1Tech->hits[0]->reasons[0]['field'])->toBe('prc_ai_analyses.document_type');

    // Unknown -> пусто.
    $b1Unknown = $repo->search($scope, new BaselineSearchQuery(
        mode: BaselineSearchMode::B1,
        search: '',
        documentType: AiDocumentType::Unknown,
    ));
    expect($b1Unknown->total)->toBe(0)->and($b1Unknown->hits)->toBe([]);

    // Вариант A не поддерживает documentType и не падает.
    $modeA = $repo->search($scope, new BaselineSearchQuery(
        mode: BaselineSearchMode::A,
        search: '',
        documentType: AiDocumentType::TechSpec,
    ));
    expect($modeA->total)->toBe(0)->and($modeA->unsupportedFilter)->toBeTrue();
});

it('runs the full combined Q01-Q10 matrix with deterministic top-5 ordering', function (): void {
    $q01 = Procurement::factory()->create(['title' => 'Замена насосов']);
    $q02 = Procurement::factory()->create(['title' => 'Ремонт объекта']);
    baselineAttachScreening($q02, summary: 'насосы для станции');

    $q03 = Procurement::factory()->create(['title' => 'Объект В']);
    baselineAttachScreening($q03, summary: 'Без ключевых слов', tags: ['вентиляция']);

    $q05 = Procurement::factory()->create(['title' => 'Объект К']);
    $q05Doc = Document::factory()->create([
        'procurement_id' => $q05->id,
        'platform_id' => $q05->platform_id,
        'title' => 'Old.docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $q05OldVer = DocumentVersion::factory()->for($q05Doc)->create(['filename' => 'old.docx']);
    Analysis::factory()->create([
        'document_version_id' => $q05OldVer->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => baselineScreeningResult(summary: 'Калорифер старый'),
    ]);
    $q05CurVer = DocumentVersion::factory()->for($q05Doc)->create(['filename' => 'cur.docx']);
    $q05Doc->forceFill(['current_version_id' => $q05CurVer->id])->save();
    Analysis::factory()->create([
        'document_version_id' => $q05CurVer->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => baselineScreeningResult(summary: 'Пусто'),
    ]);

    $q06 = Procurement::factory()->create(['title' => 'Объект П']);
    baselineAttachScreening($q06, summary: 'Поставка компрессора не требуется');

    $q07 = Procurement::factory()->create(['title' => 'Объект С']);
    $q07Doc = Document::factory()->create([
        'procurement_id' => $q07->id,
        'platform_id' => $q07->platform_id,
        'title' => 'Smeta.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $q07Ver = DocumentVersion::factory()->for($q07Doc)->create(['filename' => 'smeta.xlsx']);
    $q07Run = baselineCreateRunForVersion($q07Ver, published: true);
    $q07Est = Estimate::factory()->create([
        'analysis_id' => null,
        'analysis_run_id' => $q07Run,
        'document_version_id' => $q07Ver->id,
        'procurement_id' => $q07->id,
        'platform_id' => $q07->platform_id,
    ]);
    EstimateItem::factory()->create(['estimate_id' => $q07Est->id, 'name' => 'Конвектор напольный']);

    $q08 = Procurement::factory()->create(['title' => 'Объект Ф']);
    baselineAttachScreening($q08, summary: 'Фильтр грубой очистки', title: 'F1.docx');
    baselineAttachScreening($q08, summary: 'Фильтр тонкой очистки', title: 'F2.docx');

    $q09 = Procurement::factory()->create(['title' => 'Объект Р']);
    $q09Attached = baselineAttachScreening($q09, summary: 'Рекуператор закрытый');

    $q10 = Procurement::factory()->create(['title' => 'Объект ТЗ']);
    baselineAttachScreening($q10, summary: '', documentType: AiDocumentType::TechSpec);

    $repo = new BaselineSearchRepository;
    // Область скрывает ровно анализ Q09.
    $scope = new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: Analysis::query()->where('prc_ai_analyses.id', '!=', $q09Attached['analysis']->id),
        estimates: Estimate::query(),
    );

    // Поиск "насос": A -> [q01]; B1/B2 -> [q01, q02].
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::A, search: 'насос'))->allProcurementIds)
        ->toBe([$q01->id]);
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, search: 'насос'))->allProcurementIds)
        ->toBe([$q01->id, $q02->id]);
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'насос'))->allProcurementIds)
        ->toBe([$q01->id, $q02->id]);

    // Тег 'вентиляция' -> только Q03; префикс 'вент' -> [].
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, tag: 'вентиляция'))->allProcurementIds)
        ->toBe([$q03->id]);
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, tag: 'вент'))->allProcurementIds)
        ->toBe([]);

    // Q05: 'калорифер' только в прошлой версии -> [].
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'калорифер'))->allProcurementIds)
        ->toBe([]);

    // Q06: 'компрессор' -> mention without confirmed supply.
    $q06Res = $repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, search: 'компрессор'));
    expect($q06Res->allProcurementIds)->toBe([$q06->id])
        ->and($q06Res->hits[0]->confirmsMandatorySupply())->toBeFalse();

    // Q07: 'конвектор' только в B2.
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, search: 'конвектор'))->allProcurementIds)->toBe([]);
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'конвектор'))->allProcurementIds)->toBe([$q07->id]);

    // Q08: 'фильтр' с perPage=1 -> 1 закупка, 2 причины.
    $q08Res = $repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'фильтр', perPage: 1));
    expect($q08Res->total)->toBe(1)->and($q08Res->hits[0]->reasons)->toHaveCount(2);

    // Q09: 'рекуператор' скрыт полностью.
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'рекуператор'))->total)->toBe(0);

    // Q10: пустой запрос + TechSpec -> Q05 (у которого current TechSpec) и Q10.
    $q10Res = $repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, search: '', documentType: AiDocumentType::TechSpec));
    expect($q10Res->allProcurementIds)->toBe([$q05->id, $q10->id]);
    expect($repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B1, search: '', documentType: AiDocumentType::Unknown))->total)->toBe(0);

    // Детерминированный top-5 при повторных вызовах (tie-breaker по procurement_id).
    $firstRun = $repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'насос'));
    $secondRun = $repo->search($scope, new BaselineSearchQuery(BaselineSearchMode::B2, search: 'насос'));
    expect($secondRun->topFiveProcurementIds)->toBe($firstRun->topFiveProcurementIds);
});

it('enforces v1 tenant_id IS NULL invariant, procurement authorization, and empty-query safety', function (): void {
    $repo = new BaselineSearchRepository;

    expect(fn () => $repo->search(
        baselineFullScope(tenantId: 42),
        new BaselineSearchQuery(BaselineSearchMode::A, search: 'насос'),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $repo->search(
        new PackageReadScope(procurements: null, documents: null, analyses: null, estimates: null),
        new BaselineSearchQuery(BaselineSearchMode::A, search: 'насос'),
    ))->toThrow(AuthorizationException::class);

    Procurement::factory()->create(['title' => 'Не должна вернуться на пустом запросе']);
    foreach ([BaselineSearchMode::A, BaselineSearchMode::B1, BaselineSearchMode::B2] as $mode) {
        $empty = $repo->search(baselineFullScope(), new BaselineSearchQuery($mode, search: '   '));
        expect($empty->total)->toBe(0)->and($empty->hits)->toBe([]);
    }
});
