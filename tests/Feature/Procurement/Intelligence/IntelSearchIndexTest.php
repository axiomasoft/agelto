<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Estimate\Resource as EstimateResource;
use App\Models\Procurement\Lot;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\PurchaseItem;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileBindingCode;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileInput;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileRepository;
use App\Repositories\Procurement\Intelligence\Search\CompiledIntelSearchQuery;
use App\Repositories\Procurement\Intelligence\Search\IntelFactIndexRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchCriteria;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchQueryRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\EntityTagInput;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TagRelationRoleCode;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyEntityKindCode;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Search\IntelFactProjector;
use App\Services\Procurement\Intelligence\Search\IntelSearchService;
use App\Services\Procurement\Intelligence\Storage\IntelCapabilities;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

/**
 * @param  array<array-key, mixed>  $rows
 * @return list<string>
 */
function intelPluckStringColumn(array $rows, string $column): array
{
    $out = [];
    foreach ($rows as $row) {
        if (is_object($row)) {
            $val = get_object_vars($row)[$column] ?? null;
            if (is_string($val)) {
                $out[] = $val;
            }
        }
    }

    return $out;
}

/**
 * @return array<string, mixed>
 */
function intelRowVars(mixed $row): array
{
    expect($row)->toBeObject();
    assert(is_object($row));

    $out = [];
    foreach (get_object_vars($row) as $k => $v) {
        $out[(string) $k] = $v;
    }

    return $out;
}

/**
 * Создаёт активный синтез ТЗ в `agelto_intel` (и квитанцию в `prc_ai_analyses`).
 *
 * @param  list<array<string, mixed>>  $claims
 * @param  list<array<string, mixed>>  $sentences
 * @return array{document: Document, version: DocumentVersion, analysis: Analysis, synthesis_id: string, epoch_month: string}
 */
function createActiveTechSpecSynthesis(
    Procurement $procurement,
    array $claims,
    array $sentences = [],
    string $sectionRole = 'tech_spec',
    ?int $lotId = null,
    string $title = 'Техническое задание.pdf',
): array {
    $epochMonth = CarbonImmutable::instance($procurement->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $document = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => $title,
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);

    $version = DocumentVersion::factory()->for($document)->create(['filename' => $title]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $analysis = Analysis::factory()->create([
        'document_version_id' => $version->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => ['schema' => 'intel-pointer/1', 'epoch_month' => $epochMonth],
    ]);

    $envelope = new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => $sectionRole,
                'fragment_span' => ['start_page' => 1, 'end_page' => 3],
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'status' => 'accepted',
                'null_reason' => null,
                'prompt_version' => 'v1',
                'claims_count' => count($claims),
                'issues_count' => 0,
                'payload' => [
                    'schema' => TechSpecReview::SCHEMA_VERSION,
                    'active_claims' => $claims,
                    'sentences' => $sentences,
                ],
            ],
        ],
        coverage: ['pages_total' => 3, 'pages_covered' => 3],
        sourceObservedAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
    );

    $synthesisRepo = new IntelSynthesisRepository;
    $runId = ProcessUuid::derived('run-'.$version->id.'-'.Str::uuid7());
    $upserted = $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: $lotId,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of('doc-'.$version->id),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe-'.$version->id),
        envelope: $envelope,
        piiState: PiiStateCode::Clean,
    );

    $synthesisRepo->activateSynthesis(
        epochMonth: $epochMonth,
        documentVersionId: $version->id,
        analysisRunId: $runId,
    );

    return [
        'document' => $document,
        'version' => $version,
        'analysis' => $analysis,
        'synthesis_id' => $upserted['synthesis_id']->value,
        'epoch_month' => $epochMonth,
    ];
}

test('AC-1: 4 таблицы и FK на intel_lot_profiles создаются, партиции авто-обнаруживаются, CHECK pii_state=0 отклоняется, down()/up() чистые', function (): void {
    $intel = DB::connection('intel');

    // 1. Все 4 новые таблицы присутствуют в agelto_intel и отсутствуют в agelto.
    $coreIntelTables = DB::connection('pgsql')->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'intel_%'"
    );
    expect($coreIntelTables)->toBe([]);

    $parentTables = intelPluckStringColumn(
        $intel->select(
            "SELECT relname FROM pg_class c
             WHERE c.relnamespace = 'public'::regnamespace
               AND c.relkind IN ('r', 'p')
               AND c.relname IN ('intel_taxonomy_terms', 'intel_searchable_facts', 'intel_entity_tags', 'intel_review_sentences')
               AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)
             ORDER BY c.relname"
        ),
        'relname',
    );
    expect($parentTables)->toBe([
        'intel_entity_tags',
        'intel_review_sentences',
        'intel_searchable_facts',
        'intel_taxonomy_terms',
    ]);

    // 2. IntelPartitionManager автоматически обнаруживает все 3 новые партиционированные таблицы через pg_partitioned_table.
    $futureMonth = CarbonImmutable::now('UTC')->startOfMonth()->addMonthsNoOverflow(6);
    $partitionResult = app(IntelPartitionManager::class)->ensure($futureMonth, premakeMonths: 1);
    expect($partitionResult['tables'])->toContain(
        'intel_entity_tags',
        'intel_review_sentences',
        'intel_searchable_facts',
    );
    expect($partitionResult['created_partitions'])->toContain(
        'intel_searchable_facts_'.$futureMonth->format('Y_m'),
        'intel_entity_tags_'.$futureMonth->format('Y_m'),
        'intel_review_sentences_'.$futureMonth->format('Y_m'),
    );

    // 3. Fallback-ветка IntelCapabilities (в agelto_core_test pg_textsearch не установлен): search_tsv + GIN + pg_trgm + effective_term_ids GIN.
    expect((new IntelCapabilities)->hasBm25())->toBeFalse();
    $factIndexes = intelPluckStringColumn(
        $intel->select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'intel_searchable_facts' ORDER BY indexname"),
        'indexname',
    );
    expect($factIndexes)->toContain(
        'intel_searchable_facts_effective_terms_gin_idx',
        'intel_searchable_facts_search_tsv_gin_idx',
        'intel_searchable_facts_search_text_trgm_gin_idx',
    );

    // 4. FK intel_lot_profiles.primary_category_term_id -> intel_taxonomy_terms(id) ON DELETE SET NULL.
    $taxonomyRepo = new IntelTaxonomyRepository;
    $catTerm = $taxonomyRepo->upsertTerm(
        slug: 'industry_category:construction',
        kind: TaxonomyAxisCode::IndustryCategory,
        label: 'Строительство',
        aliases: ['строймонтаж'],
    );

    $lotProfileRepo = new LotProfileRepository;
    $now = CarbonImmutable::now('UTC');
    $ok = $lotProfileRepo->upsertProfilesFailOpen(9001, [
        new LotProfileInput(
            procurementId: 9001,
            lotId: null,
            lotExternalKey: 'single',
            binding: LotProfileBindingCode::SingleProcurementScope,
            tenantId: null,
            lotNumber: 1,
            title: 'Строительство насосной станции',
            initialPrice: '1000000.00',
            currency: 'RUB',
            status: 'active',
            okpd2Code: '42.21.22',
            primaryCategoryTermId: $catTerm->id,
            coverage: [],
            summaryJson: [],
            inputSignatureHash: hash('sha256', 'lot-9001-single'),
            observedAt: $now,
        ),
    ]);
    expect($ok)->toBeTrue();

    // Попытка записать несуществующий term_id отклоняется FK (SQLSTATE 23503).
    expect(fn () => $taxonomyRepo->setLotPrimaryCategory(9001, 'single', 99999999))
        ->toThrow(QueryException::class);

    // Удаление термина обнуляет primary_category_term_id (ON DELETE SET NULL).
    $intel->delete('DELETE FROM intel_taxonomy_terms WHERE id = ?', [$catTerm->id]);
    $profilesAfterDelete = $lotProfileRepo->findForProcurement(9001);
    expect($profilesAfterDelete[0]['primary_category_term_id'])->toBeNull();

    // 5. Негатив: CHECK (pii_state IN (1, 2)) на intel_searchable_facts и intel_review_sentences жёстко отклоняет pii_state = 0.
    $epochMonth = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    expect(fn () => $intel->insert(<<<'SQL'
        INSERT INTO intel_searchable_facts (
            epoch_month, source_result_id, fact_ordinal, subject_kind_id, subject_id,
            procurement_id, source_family_id, item_ref, value_kind_id, role_id,
            actor_id, polarity_id, provenance_tier_id, evidence_locator,
            pii_state, redactor_version, snapshot_generation, search_text
        ) VALUES (
            ?, 'bad:1', 1, 1, 100, 100, 1, 'item:1', 1, 1, 1, 1, 1, '{}'::jsonb, 0, 1, 1, 'текст без очистки'
        )
        SQL, [$epochMonth]))->toThrow(QueryException::class);

    expect(fn () => $intel->insert(<<<'SQL'
        INSERT INTO intel_review_sentences (
            epoch_month, id, procurement_id, subject_id, level_id, mode_id,
            sentence_ordinal, text, pii_state
        ) VALUES (
            ?, ?, 100, 200, 1, 1, 1, 'фраза без очистки', 0
        )
        SQL, [$epochMonth, (string) Str::uuid7()]))->toThrow(QueryException::class);

    // 6. Чистый откат down() (снимает FK с intel_lot_profiles ДО DROP TABLE intel_taxonomy_terms) и повторный up().
    $migration = require database_path('migrations/intel/2026_12_21_000002_create_intel_search_and_taxonomy_tables.php');
    assert($migration instanceof Migration);
    assert(method_exists($migration, 'down') && method_exists($migration, 'up'));
    $migration->down();

    $fkAfterDown = $intel->selectOne(
        "SELECT conname FROM pg_constraint WHERE conname = 'intel_lot_profiles_primary_category_fk'"
    );
    $tablesAfterDown = $intel->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname IN ('intel_taxonomy_terms', 'intel_searchable_facts', 'intel_entity_tags', 'intel_review_sentences')"
    );
    expect($fkAfterDown)->toBeNull()
        ->and($tablesAfterDown)->toBe([]);

    $migration->up();

    $fkAfterUp = $intel->selectOne(
        "SELECT conname FROM pg_constraint WHERE conname = 'intel_lot_profiles_primary_category_fk'"
    );
    expect($fkAfterUp)->not->toBeNull();
});

test('AC-1 + идемпотентность: проекция prc_items, prc_estimates и intel_document_syntheses с PiiRedactor и 0 дублей при повторе', function (): void {
    $procurement = Procurement::factory()->create([
        'title' => 'Поставка и монтаж насосного оборудования',
        'published_at' => CarbonImmutable::now('UTC'),
        'region_code' => '77',
    ]);
    $epochMonth = CarbonImmutable::instance($procurement->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $lot = Lot::factory()->create([
        'procurement_id' => $procurement->id,
        'lot_number' => 1,
        'subject' => 'Насосы и автоматика',
    ]);

    // Источник 1: prc_items (с ПДн, которые PiiRedactor обязан обезличить).
    $purchaseItem = PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'lot_id' => $lot->id,
        'position_number' => 1,
        'name' => 'Насос центробежный НС-1, контактное лицо Иванов Иван Иванович +7 (999) 123-45-67 ivanov@example.ru',
        'quantity' => '4',
        'unit' => 'шт',
    ]);

    // Источник 2: prc_estimates + items + resources.
    $estDoc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'Локальная смета №1.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $estVer = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'smeta.xlsx']);
    $estDoc->forceFill(['current_version_id' => $estVer->id])->save();

    $estimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $estVer->id,
        'ordinal' => 1,
        'estimate_number' => 'ЛС-01',
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
    ]);
    $estItem = EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'row_index' => 1,
        'code' => 'ФЕР16-07-003',
        'name' => 'Монтаж насосов центробежных',
        'unit' => 'шт',
        'quantity' => 4,
    ]);
    EstimateResource::factory()->create([
        'item_id' => $estItem->id,
        'code' => 'ТЦ-101',
        'name' => 'Насос центробежный консольный НС-1 IP65',
        'unit' => 'шт',
        'quantity' => 4,
    ]);

    // Источник 3: intel_document_syntheses (tech_spec).
    $units = new CanonicalUnitRegistry;
    $flowSi = $units->normalize('40', 'м³/ч');
    $synth = createActiveTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c1',
                'value_kind' => 'numeric_range',
                'item' => 'Насос центробежный НС-1',
                'parameter' => 'flow_rate',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => '40',
                'unit_raw' => 'м³/ч',
                'unit_id' => $flowSi->unitId,
                'value_si' => $flowSi->valueSi,
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Подрядчик поставляет 4 насоса НС-1 IP65 подачей 40 м³/ч.'],
                ],
            ],
        ],
        sentences: [
            [
                'text' => 'Подрядчик поставляет 4 насоса НС-1 IP65, email test@example.ru.',
                'claim_ids' => ['c1'],
            ],
        ],
        lotId: $lot->id,
    );

    $projector = new IntelFactProjector;
    $first = $projector->projectProcurement($procurement->id);
    $second = $projector->projectProcurement($procurement->id);

    expect($first)->toBe([
        'card_items' => 1,
        'estimates' => 2,
        'synthesis_facts' => 1,
        'review_sentences' => 1,
    ])->and($second)->toBe($first);

    // 0 дублей по UNIQUE (epoch_month, source_result_id, fact_ordinal).
    $indexRepo = new IntelFactIndexRepository;
    expect($indexRepo->countFactsForSourceResult($epochMonth, 'card_item:'.$purchaseItem->id))->toBe(1)
        ->and($indexRepo->countFactsForSourceResult($epochMonth, 'estimate:'.$estimate->id))->toBe(2)
        ->and($indexRepo->countFactsForSourceResult($epochMonth, 'synthesis:'.$synth['synthesis_id']))->toBe(1);

    // Проверка 152-ФЗ PiiRedactor: ПДн обезличены, pii_state = 2 (redacted), tenant_id IS NULL.
    $cardRow = intelRowVars(DB::connection('intel')->selectOne(
        'SELECT search_text, pii_state, tenant_id FROM intel_searchable_facts WHERE epoch_month = ? AND source_result_id = ?',
        [$epochMonth, 'card_item:'.$purchaseItem->id],
    ));
    expect($cardRow['pii_state'])->toBe(PiiStateCode::Redacted->value)
        ->and($cardRow['tenant_id'])->toBeNull()
        ->and($cardRow['search_text'])->toBeString()
        ->and($cardRow['search_text'])->not->toContain('ivanov@example.ru')
        ->and($cardRow['search_text'])->not->toContain('123-45-67')
        ->and($cardRow['search_text'])->toContain('[EMAIL]')
        ->and($cardRow['search_text'])->toContain('[PHONE]');

    $sentenceRow = intelRowVars(DB::connection('intel')->selectOne(
        'SELECT text, pii_state, tenant_id FROM intel_review_sentences WHERE epoch_month = ? AND subject_id = ?',
        [$epochMonth, $synth['version']->id],
    ));
    expect($sentenceRow['pii_state'])->toBe(PiiStateCode::Redacted->value)
        ->and($sentenceRow['text'])->toBeString()
        ->and($sentenceRow['text'])->not->toContain('test@example.ru')
        ->and($sentenceRow['text'])->toContain('[EMAIL]');
});

test('AC-2: иерархия parent_id, aliases, effective_term_ids, фасет lot_id, ранжирование required > marketplace_offer, IP65 vs IP54 и обе ветки IntelCapabilities (fallback + BM25)', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $taxonomyRepo = new IntelTaxonomyRepository;
    $rootIndustry = $taxonomyRepo->upsertTerm(
        slug: 'industry_category:engineering',
        kind: TaxonomyAxisCode::IndustryCategory,
        label: 'Инженерные системы',
    );
    $waterIndustry = $taxonomyRepo->upsertTerm(
        slug: 'industry_category:water_supply',
        kind: TaxonomyAxisCode::IndustryCategory,
        label: 'Водоснабжение',
        parentId: $rootIndustry->id,
    );
    $rootEquipment = $taxonomyRepo->upsertTerm(
        slug: 'equipment:pumps',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Насосное оборудование',
    );
    $centrifugalPump = $taxonomyRepo->upsertTerm(
        slug: 'equipment:centrifugal_pump',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Центробежный насос',
        parentId: $rootEquipment->id,
        aliases: ['помпа', 'насосный агрегат'],
    );
    $valves = $taxonomyRepo->upsertTerm(
        slug: 'equipment:valves',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Запорная арматура',
        parentId: $rootEquipment->id,
    );

    // Повторный upsert термина идемпотентен.
    $samePump = $taxonomyRepo->upsertTerm(
        slug: 'equipment:centrifugal_pump',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Центробежный насос',
        parentId: $rootEquipment->id,
        aliases: ['помпа', 'насосный агрегат'],
    );
    expect($samePump->id)->toBe($centrifugalPump->id);

    // Проверка expandHierarchy и computeEffectiveTermIds.
    expect($taxonomyRepo->expandHierarchy([$rootEquipment->id]))
        ->toBe([$rootEquipment->id, $centrifugalPump->id, $valves->id])
        ->and($taxonomyRepo->computeEffectiveTermIds([$centrifugalPump->id]))
        ->toBe([$rootEquipment->id, $centrifugalPump->id]);

    // Создаём закупку с 2 лотами: Лот 1 — насос IP65 (required), Лот 2 — задвижки IP54.
    $procRequired = Procurement::factory()->create([
        'title' => 'Закупка насосов для КНС',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $epochMonth = CarbonImmutable::instance($procRequired->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $lotPumps = Lot::factory()->create([
        'procurement_id' => $procRequired->id,
        'lot_number' => 1,
        'subject' => 'Насосы центробежные IP65',
    ]);
    $lotValves = Lot::factory()->create([
        'procurement_id' => $procRequired->id,
        'lot_number' => 2,
        'subject' => 'Задвижки чугунные IP54',
    ]);

    // Синхронизируем теги в intel_entity_tags (повтор идемпотентен).
    $synced1 = $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Lot,
        entityId: (string) $lotPumps->id,
        procurementId: $procRequired->id,
        tags: [
            new EntityTagInput($waterIndustry->id, TaxonomyAxisCode::IndustryCategory, TagRelationRoleCode::PrimaryCategory),
            new EntityTagInput($centrifugalPump->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment),
        ],
        lotId: $lotPumps->id,
    );
    $synced2 = $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Lot,
        entityId: (string) $lotPumps->id,
        procurementId: $procRequired->id,
        tags: [
            new EntityTagInput($waterIndustry->id, TaxonomyAxisCode::IndustryCategory, TagRelationRoleCode::PrimaryCategory),
            new EntityTagInput($centrifugalPump->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment),
        ],
        lotId: $lotPumps->id,
    );
    expect($synced1)->toBe(2)->and($synced2)->toBe(2);

    $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Lot,
        entityId: (string) $lotValves->id,
        procurementId: $procRequired->id,
        tags: [
            new EntityTagInput($waterIndustry->id, TaxonomyAxisCode::IndustryCategory, TagRelationRoleCode::PrimaryCategory),
            new EntityTagInput($valves->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment),
        ],
        lotId: $lotValves->id,
    );

    // Закупка 1 (required TechSpec, Lot 1 = IP65; Lot 2 = IP54).
    $units = new CanonicalUnitRegistry;
    $flow40 = $units->normalize('40', 'м³/ч');
    createActiveTechSpecSynthesis(
        procurement: $procRequired,
        claims: [
            [
                'id' => 'c-pump-ip65',
                'value_kind' => 'numeric_range',
                'item' => 'Насос центробежный НС-1',
                'parameter' => 'ip_rating',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => '40',
                'unit_raw' => 'м³/ч',
                'unit_id' => $flow40->unitId,
                'value_si' => $flow40->valueSi,
                'evidence' => [
                    ['fragment_id' => 'p2', 'quote' => 'Требуется центробежный насос НС-1 степень защиты IP65 подача 40 м³/ч.'],
                ],
            ],
        ],
        sectionRole: 'tech_spec',
        lotId: $lotPumps->id,
        title: 'ТЗ Лот 1 Насосы.pdf',
    );
    createActiveTechSpecSynthesis(
        procurement: $procRequired,
        claims: [
            [
                'id' => 'c-valve-ip54',
                'value_kind' => 'categorical',
                'item' => 'Привод задвижки',
                'parameter' => 'ip_rating',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'IP54',
                'evidence' => [
                    ['fragment_id' => 'p5', 'quote' => 'Задвижка с электроприводом IP54 для насосной камеры.'],
                ],
            ],
        ],
        sectionRole: 'tech_spec',
        lotId: $lotValves->id,
        title: 'ТЗ Лот 2 Задвижки.pdf',
    );

    // Закупка 2: только marketplace_offer (скрин Ozon — role принудительно offer, ниже required!).
    $procMarketplace = Procurement::factory()->create([
        'title' => 'Справочный расчёт цены насоса (Ozon)',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    createActiveTechSpecSynthesis(
        procurement: $procMarketplace,
        claims: [
            [
                'id' => 'c-ozon-pump',
                'value_kind' => 'money_price',
                'item' => 'Насос центробежный НС-1',
                'role' => 'required', // проектор обязан понизить до offer для marketplace_offer!
                'actor' => 'other',
                'polarity' => 'affirmed',
                'provenance_tier' => 'ocr',
                'value' => '55000',
                'unit_raw' => 'руб',
                'evidence' => [
                    ['fragment_id' => 's1', 'quote' => 'Скриншот Ozon: насос центробежный НС-1 защита IP65.'],
                ],
            ],
        ],
        sectionRole: 'marketplace_offer',
        title: 'КАЦ Ozon.pdf',
    );

    $projector = new IntelFactProjector;
    $projector->projectProcurement($procRequired->id);
    $projector->projectProcurement($procMarketplace->id, taxonomyTermIds: [$centrifugalPump->id, $waterIndustry->id]);

    $service = new IntelSearchService;

    // 1. Ветка fallback (`hasBm25 = false`): поиск по родительскому узлу иерархии `industry_category:engineering` + `equipment:pumps`.
    $hierarchyRes = $service->search(
        new IntelSearchCriteria(
            query: 'насос',
            facets: [
                'industry_category' => ['industry_category:engineering'],
                'equipment' => ['equipment:pumps'],
            ],
        ),
        actor: $analyst,
    );
    expect($hierarchyRes->engine)->toBe('fallback')
        ->and($hierarchyRes->procurementIds())->toBe([$procRequired->id, $procMarketplace->id])
        ->and($hierarchyRes->hits[0]->facts[0]->role)->toBe(RoleCode::Required)
        ->and($hierarchyRes->hits[1]->facts[0]->role)->toBe(RoleCode::Offer);

    // 2. Поиск по синониму (`aliases` = 'помпа', слова 'помпа' нет в search_text!).
    $aliasRes = $service->search(
        new IntelSearchCriteria(query: 'помпа'),
        actor: $analyst,
    );
    expect($aliasRes->resolvedAliasTermIds)->toContain($centrifugalPump->id)
        ->and($aliasRes->procurementIds())->toContain($procRequired->id);

    // 3. Фасет `lot_id`: строгая изоляция Лота 1 от Лота 2.
    $lot1Res = $service->search(
        new IntelSearchCriteria(query: 'IP65', lotId: $lotPumps->id),
        actor: $analyst,
    );
    expect($lot1Res->totalFacts)->toBe(1)
        ->and($lot1Res->hits[0]->facts[0]->lotId)->toBe($lotPumps->id);

    $lot2WithIp65 = $service->search(
        new IntelSearchCriteria(query: 'IP65', lotId: $lotValves->id),
        actor: $analyst,
    );
    expect($lot2WithIp65->totalFacts)->toBe(0);

    // 4. Строгий фильтр IP65 + excludeTerms IP54 и числовой SI-фильтр по м³/ч.
    $strictIp65 = $service->search(
        new IntelSearchCriteria(
            query: 'IP65',
            excludeTerms: ['IP54'],
            unitId: $flow40->unitId,
            minValueSi: '0.010000',
        ),
        actor: $analyst,
    );
    expect($strictIp65->procurementIds())->toBe([$procRequired->id])
        ->and($strictIp65->hits[0]->facts[0]->itemRef)->toBe('Насос центробежный НС-1');

    // 5. Ветка BM25 (`IntelCapabilities::hasBm25() === true` mock/override):
    //    проверяем скомпилированный BM25 SQL (`to_bm25query` + `<@>`), совпадение числа плейсхолдеров и воспроизводимое ранжирование без SQL-ошибок!
    $capturedCompiled = null;
    $bm25QueryRepo = new IntelSearchQueryRepository(
        capabilities: new IntelCapabilities,
        bm25Override: true,
        bm25Executor: static function (
            CompiledIntelSearchQuery $compiled,
            IntelSearchCriteria $criteria,
            array $allowedProcIds,
            array $allowedFamilies,
            array $facetGroups,
        ) use (&$capturedCompiled): array {
            $capturedCompiled = $compiled;

            // Выполняем все реальные предикаты на agelto_intel_test (tenant_id IS NULL, effective_term_ids, lot_id, etc.)
            // и вычисляем детерминированный BM25-совместимый ранг без расширения pg_textsearch в тестовом образе.
            $fallbackRepo = new IntelSearchQueryRepository(bm25Override: false);
            $fallbackCompiled = $fallbackRepo->compileFactSearchQuery(
                criteria: $criteria,
                allowedProcurementIds: $allowedProcIds,
                allowedSourceFamilyIds: $allowedFamilies,
                facetTermIdGroups: $facetGroups,
                forceBm25: false,
            );

            return array_values(DB::connection('intel')->select($fallbackCompiled->sql, $fallbackCompiled->bindings));
        },
    );

    $bm25Service = new IntelSearchService(
        queryRepository: $bm25QueryRepo,
    );
    $bm25Res = $bm25Service->search(
        new IntelSearchCriteria(
            query: 'насос IP65',
            facets: ['equipment' => ['equipment:pumps']],
        ),
        actor: $analyst,
    );

    expect($bm25Res->engine)->toBe('bm25')
        ->and($capturedCompiled)->toBeInstanceOf(CompiledIntelSearchQuery::class);
    assert($capturedCompiled instanceof CompiledIntelSearchQuery);
    expect($capturedCompiled->sql)->toContain("to_bm25query(?, 'intel_searchable_facts_search_bm25_idx')")
        ->and($capturedCompiled->sql)->toContain('<@>')
        ->and($capturedCompiled->sql)->toContain('f.tenant_id IS NULL')
        ->and($capturedCompiled->sql)->toContain('f.effective_term_ids && ?::integer[]')
        ->and(substr_count($capturedCompiled->sql, '?'))->toBe(count($capturedCompiled->bindings))
        ->and($bm25Res->procurementIds())->toBe([$procRequired->id, $procMarketplace->id])
        ->and($bm25Res->hits[0]->topScore)->toBeGreaterThan($bm25Res->hits[1]->topScore);
});

test('AC-2 негатив: строгая фильтрация AzGuard без кросс-БД JOIN (DocumentPermission::View / AnalysisPermission::View / непубличная площадка / tenant_id IS NULL)', function (): void {
    $publicProcurement = Procurement::factory()->create([
        'title' => 'Публичная закупка турбин',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $epochMonth = CarbonImmutable::instance($publicProcurement->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    // Карточка (card_item)
    PurchaseItem::factory()->create([
        'procurement_id' => $publicProcurement->id,
        'position_number' => 1,
        'name' => 'Турбина газовая ТГ-500',
        'quantity' => '1',
        'unit' => 'шт',
    ]);

    // Смета (estimate)
    $estDoc = Document::factory()->create([
        'platform_id' => $publicProcurement->platform_id,
        'procurement_id' => $publicProcurement->id,
        'title' => 'Секретная смета турбины.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $estVer = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'smeta.xlsx']);
    $estDoc->forceFill(['current_version_id' => $estVer->id])->save();
    $estimate = Estimate::factory()->create([
        'procurement_id' => $publicProcurement->id,
        'platform_id' => $publicProcurement->platform_id,
        'document_version_id' => $estVer->id,
        'ordinal' => 1,
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'row_index' => 1,
        'name' => 'Монтаж турбины газовой ТГ-500',
        'unit' => 'шт',
        'quantity' => 1,
    ]);

    // Синтез ТЗ + обзорная фраза
    createActiveTechSpecSynthesis(
        procurement: $publicProcurement,
        claims: [
            [
                'id' => 'c-turbine',
                'value_kind' => 'categorical',
                'item' => 'Турбина газовая ТГ-500',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ТГ-500',
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Поставка турбины газовой ТГ-500 с гарантией 36 месяцев.'],
                ],
            ],
        ],
        sentences: [
            ['text' => 'Подрядчик поставляет турбину газовую ТГ-500.', 'claim_ids' => ['c-turbine']],
        ],
        title: 'Секретное ТЗ турбины.pdf',
    );

    // Скрытая непубличная площадка (is_public = false)
    $privatePlatform = Platform::factory()->create(['is_public' => false]);
    $privateRegistry = Registry::factory()->for($privatePlatform)->create();
    $hiddenProcurement = Procurement::factory()->create([
        'registry_id' => $privateRegistry->id,
        'platform_id' => $privatePlatform->id,
        'title' => 'Закрытая площадка турбина ТГ-500',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    PurchaseItem::factory()->create([
        'procurement_id' => $hiddenProcurement->id,
        'position_number' => 1,
        'name' => 'Турбина газовая ТГ-500 закрытая',
        'quantity' => '1',
        'unit' => 'шт',
    ]);

    $projector = new IntelFactProjector;
    $projector->projectProcurement($publicProcurement->id);
    $projector->projectProcurement($hiddenProcurement->id);

    // Вставляем строку с tenant_id = 42 напрямую в agelto_intel — v1 поиск обязан её игнорировать!
    DB::connection('intel')->insert(<<<'SQL'
        INSERT INTO intel_searchable_facts (
            epoch_month, source_result_id, fact_ordinal, subject_kind_id, subject_id,
            procurement_id, tenant_id, source_family_id, item_ref, value_kind_id, role_id,
            actor_id, polarity_id, provenance_tier_id, evidence_locator,
            pii_state, redactor_version, snapshot_generation, search_text
        ) VALUES (
            ?, 'tenant-leak:1', 1, 1, ?, ?, 42, 1, 'leak', 1, 1, 1, 1, 1, '{"quote":"tenant42"}'::jsonb, 1, 1, 1, 'Турбина газовая ТГ-500 секрет тенанта 42'
        )
        SQL, [$epochMonth, $publicProcurement->id, $publicProcurement->id]);

    $service = new IntelSearchService;

    // 1. Полный аналитик: видит все 3 источника публичной закупки + заголовки + фразы обзора, НЕ видит непубличную площадку и tenant_id=42.
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $fullRes = $service->search(
        new IntelSearchCriteria(query: 'ТГ-500', includeReviewSentences: true),
        actor: $analyst,
    );
    expect($fullRes->procurementIds())->toBe([$publicProcurement->id])
        ->and($fullRes->totalFacts)->toBe(3)
        ->and($fullRes->hits[0]->reviewSentences)->toHaveCount(1);

    $docTitles = array_values(array_filter(array_map(
        static fn ($fact): ?string => $fact->documentTitle,
        $fullRes->hits[0]->facts,
    )));
    expect($docTitles)->toContain('Секретное ТЗ турбины.pdf', 'Секретная смета турбины.xlsx');

    foreach ($fullRes->hits[0]->facts as $fact) {
        expect($fact->sourceResultId)->not->toBe('tenant-leak:1');
    }

    // 2. Пользователь с Procurement::View + Document::ViewAny + Analysis::ViewAny, но БЕЗ Document::View и Analysis::View:
    //    не получает скрытые факты документов/анализов, фрагменты, заголовки документов и фразы обзора!
    $noDocViewUser = User::factory()->create();
    $noDocViewUser->grantPermission(ProcurementPermission::ViewAny);
    $noDocViewUser->grantPermission(ProcurementPermission::View);
    $noDocViewUser->grantPermission(DocumentPermission::ViewAny);
    $noDocViewUser->grantPermission(AnalysisPermission::ViewAny);

    $noDocRes = $service->search(
        new IntelSearchCriteria(query: 'ТГ-500', includeReviewSentences: true),
        actor: $noDocViewUser,
    );
    expect($noDocRes->procurementIds())->toBe([$publicProcurement->id])
        ->and($noDocRes->totalFacts)->toBe(1)
        ->and($noDocRes->hits[0]->facts[0]->sourceFamily)->toBe(SourceFamilyCode::CardItem)
        ->and($noDocRes->hits[0]->facts[0]->documentTitle)->toBeNull()
        ->and($noDocRes->hits[0]->reviewSentences)->toBe([]);

    // 3. Пользователь с Procurement::View + Document::View + Estimate::View, но БЕЗ Analysis::View:
    //    видит card_item и estimate, но НЕ видит факты синтеза ТЗ и intel_review_sentences!
    $noAnalysisUser = User::factory()->create();
    $noAnalysisUser->grantPermission(ProcurementPermission::View);
    $noAnalysisUser->grantPermission(DocumentPermission::View);
    $noAnalysisUser->grantPermission(EstimatePermission::View);

    $noAnalysisRes = $service->search(
        new IntelSearchCriteria(query: 'ТГ-500', includeReviewSentences: true),
        actor: $noAnalysisUser,
    );
    $families = array_map(
        static fn ($fact): SourceFamilyCode => $fact->sourceFamily,
        $noAnalysisRes->hits[0]->facts,
    );
    expect($noAnalysisRes->totalFacts)->toBe(2)
        ->and($families)->toContain(SourceFamilyCode::CardItem, SourceFamilyCode::Estimate)
        ->and($families)->not->toContain(SourceFamilyCode::TechSpec)
        ->and($noAnalysisRes->hits[0]->reviewSentences)->toBe([]);

    // 4. Пользователь без прав вообще: 0 закупок, 0 фактов.
    $guestUser = User::factory()->create();
    $guestRes = $service->search(new IntelSearchCriteria(query: 'ТГ-500'), actor: $guestUser);
    expect($guestRes->totalProcurements)->toBe(0)
        ->and($guestRes->totalFacts)->toBe(0)
        ->and($guestRes->hits)->toBe([]);

    // 5. Инвариант v1 tenant_id IS NULL: попытка передать tenantId в PackageReadScope отклоняется.
    $badScope = new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: Analysis::query(),
        estimates: Estimate::query(),
        tenantId: 42,
    );
    expect(fn () => $service->search(new IntelSearchCriteria(query: 'ТГ-500'), scope: $badScope))
        ->toThrow(InvalidArgumentException::class);
});
