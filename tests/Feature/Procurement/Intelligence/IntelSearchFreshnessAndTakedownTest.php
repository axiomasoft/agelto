<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchMode;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchQuery;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\PurchaseItem;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Baseline\BaselineSearchRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelFactIndexRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelFactInput;
use App\Repositories\Procurement\Intelligence\Search\IntelReviewSentenceInput;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchCriteria;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\EntityTagInput;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TagRelationRoleCode;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyEntityKindCode;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Intelligence\Search\IntelArchiveTakedownService;
use App\Services\Procurement\Intelligence\Search\IntelFactProjector;
use App\Services\Procurement\Intelligence\Search\IntelSearchService;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\RefreshesIntelDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class);

/**
 * Создаёт документ, версию, активный синтез в `agelto_intel` и квитанцию `intel-pointer/1` в `prc_ai_analyses`.
 *
 * @param  list<array<string, mixed>>  $claims
 * @param  list<array<string, mixed>>  $sentences
 * @return array{
 *     document: Document,
 *     version: DocumentVersion,
 *     analysis: Analysis,
 *     synthesis_id: string,
 *     payload_ref: ?string,
 *     epoch_month: string
 * }
 */
function freshnessCreateTechSpecSynthesis(
    Procurement $procurement,
    array $claims,
    array $sentences = [],
    string $title = 'Техническое задание.pdf',
    bool $forceExternalPayload = false,
    ?Document $existingDocument = null,
): array {
    $epochMonth = CarbonImmutable::instance($procurement->published_at ?? now())->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $document = $existingDocument ?? Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => $title,
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);

    $version = DocumentVersion::factory()->for($document)->create(['filename' => $title]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $envelope = new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => 'tech_spec',
                'fragment_span' => ['start_page' => 1, 'end_page' => 2],
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'status' => 'accepted',
                'null_reason' => null,
                'prompt_version' => 'v1',
                'claims_count' => count($claims),
                'issues_count' => 0,
                'payload' => [
                    'schema' => TechSpecReview::SCHEMA_VERSION,
                    'summary_text' => $sentences[0]['text'] ?? 'Обзор ТЗ',
                    'active_claims' => $claims,
                    'sentences' => $sentences,
                ],
            ],
        ],
        coverage: ['pages_total' => 2, 'pages_covered' => 2],
        sourceObservedAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
    );

    $synthesisRepo = app(IntelSynthesisRepository::class);
    $runId = ProcessUuid::derived('freshness-run-'.$version->id.'-'.Str::uuid7());
    $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of('doc-'.$version->id),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe-'.$version->id),
        envelope: $envelope,
        piiState: PiiStateCode::Redacted,
        forceExternalPayload: $forceExternalPayload,
    );

    $activated = $synthesisRepo->activateSynthesis(
        epochMonth: $epochMonth,
        documentVersionId: $version->id,
        analysisRunId: $runId,
    );

    $pointer = IntelPointerProjection::fromSynthesis(
        synthesisId: $activated['synthesis_id'],
        epochMonth: $activated['epoch_month'],
        documentType: AiDocumentType::TechSpec,
        schemaVersion: $activated['schema_version'],
        sectionsSummary: $activated['sections_summary'],
        payloadSha256: $activated['payload_sha256'],
        payloadStorage: $activated['payload_storage'],
        payloadRef: $activated['payload_ref'],
        piiState: $activated['pii_state'],
    );

    $analysis = Analysis::factory()->create([
        'document_version_id' => $version->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => $pointer->toArray(),
    ]);

    return [
        'document' => $document,
        'version' => $version,
        'analysis' => $analysis,
        'synthesis_id' => $activated['synthesis_id']->value,
        'payload_ref' => $activated['payload_ref'],
        'epoch_month' => $epochMonth,
    ];
}

test('AC-1: неотвратимый 152-ФЗ отзыв фиксирует intel_archive_takedowns, вычищает все таблицы и S3, запрещает воскрешение и идемпотентен', function (): void {
    Storage::fake('intel_s3');
    config()->set('intel.payload.storage', 'hybrid_s3');
    config()->set('intel.payload.disk', 'intel_s3');
    config()->set('intel.payload.inline_max_bytes', 64);

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка компрессора ВШ-400 для объекта Альфа',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $epochMonth = CarbonImmutable::instance($procurement->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    // 1. Все три источника + теги таксономии + S3 payload.
    PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Компрессор винтовой ВШ-400',
        'quantity' => '2',
        'unit' => 'шт',
    ]);

    $estDoc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'Смета ВШ-400.xlsx',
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
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'row_index' => 1,
        'name' => 'Монтаж компрессора ВШ-400',
        'unit' => 'шт',
        'quantity' => 2,
    ]);

    $synth = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-vsh400',
                'value_kind' => 'categorical',
                'item' => 'Компрессор ВШ-400',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ВШ-400',
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Поставка компрессора винтового ВШ-400 с ресивером.'],
                ],
            ],
        ],
        sentences: [
            ['text' => 'Подрядчик поставляет компрессор винтовой ВШ-400.', 'claim_ids' => ['c-vsh400']],
        ],
        forceExternalPayload: true,
    );

    expect($synth['payload_ref'])->not->toBeNull();
    $payloadRef = (string) $synth['payload_ref'];
    expect(Storage::disk('intel_s3')->exists($payloadRef))->toBeTrue();

    $taxonomyRepo = new IntelTaxonomyRepository;
    $term = $taxonomyRepo->upsertTerm(
        slug: 'equipment:compressors',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Компрессоры',
    );
    $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Procurement,
        entityId: (string) $procurement->id,
        procurementId: $procurement->id,
        tags: [new EntityTagInput($term->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment)],
    );

    $projector = new IntelFactProjector;
    $projected = $projector->projectProcurement($procurement->id);
    expect($projected)->toBe([
        'card_items' => 1,
        'estimates' => 1,
        'synthesis_facts' => 1,
        'review_sentences' => 1,
    ]);

    $searchService = new IntelSearchService;
    $before = $searchService->search(
        new IntelSearchCriteria(query: 'ВШ-400', includeReviewSentences: true),
        actor: $analyst,
    );
    expect($before->procurementIds())->toBe([$procurement->id])
        ->and($before->totalFacts)->toBe(3)
        ->and($before->hits[0]->reviewSentences)->toHaveCount(1);

    // 2. Выполняем 152-ФЗ отзыв через IntelArchiveTakedownService.
    $takedownService = app(IntelArchiveTakedownService::class);
    $firstTakedown = $takedownService->takedownProcurement(
        procurementId: $procurement->id,
        reason: '152-ФЗ: отзыв субъекта персональных данных',
    );

    expect($firstTakedown['takedown_recorded'])->toBeTrue()
        ->and($firstTakedown['already_recorded'])->toBeFalse()
        ->and($firstTakedown['s3_objects_deleted'])->toBe(1)
        ->and($firstTakedown['facts_deleted'])->toBe(3)
        ->and($firstTakedown['tags_deleted'])->toBe(1)
        ->and($firstTakedown['review_sentences_deleted'])->toBe(1)
        ->and($firstTakedown['sections_deleted'])->toBe(1)
        ->and($firstTakedown['syntheses_redacted'])->toBe(1);

    // S3-объект физически удалён, запись в intel_archive_takedowns зафиксирована, все витрины пусты.
    $intel = DB::connection('intel');
    expect(Storage::disk('intel_s3')->missing($payloadRef))->toBeTrue()
        ->and((new IntelTakedownRepository)->isTakedownActive($procurement->id))->toBeTrue()
        ->and((new IntelTakedownRepository)->isTakedownActive(documentVersionId: $synth['version']->id))->toBeTrue()
        ->and($intel->table('intel_archive_takedowns')->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and($intel->table('intel_searchable_facts')->where('procurement_id', $procurement->id)->count())->toBe(0)
        ->and($intel->table('intel_entity_tags')->where('procurement_id', $procurement->id)->count())->toBe(0)
        ->and($intel->table('intel_review_sentences')->where('procurement_id', $procurement->id)->count())->toBe(0)
        ->and($intel->table('intel_document_sections')->where('synthesis_id', $synth['synthesis_id'])->count())->toBe(0);

    $synthRow = $intel->table('intel_document_syntheses')->where('id', $synth['synthesis_id'])->first();
    expect($synthRow)->not->toBeNull();
    assert(is_object($synthRow));
    expect($synthRow->state)->toBe(SynthesisStateCode::Redacted->value)
        ->and($synthRow->is_active)->toBeFalse()
        ->and($synthRow->redacted_at)->not->toBeNull()
        ->and($synthRow->payload_inline)->toBeNull()
        ->and($synthRow->payload_ref)->toBeNull();

    $after = $searchService->search(
        new IntelSearchCriteria(query: 'ВШ-400', includeReviewSentences: true),
        actor: $analyst,
    );
    expect($after->totalProcurements)->toBe(0)
        ->and($after->totalFacts)->toBe(0)
        ->and($after->hits)->toBe([]);

    // 3. Негатив: повторный запуск проектора, индексатора и синхронизации тегов НЕ воскрешает отозванную сущность!
    $reprojected = $projector->projectProcurement($procurement->id);
    expect($reprojected)->toBe([
        'card_items' => 0,
        'estimates' => 0,
        'synthesis_facts' => 0,
        'review_sentences' => 0,
    ]);
    expect($projector->projectSynthesis($epochMonth, $synth['version']->id))
        ->toBe(['facts' => 0, 'sentences' => 0]);

    // Прямые попытки записи в IntelFactIndexRepository и IntelTaxonomyRepository также блокируются!
    $indexRepo = new IntelFactIndexRepository;
    $directFactUpsert = $indexRepo->upsertFacts(
        epochMonth: $epochMonth,
        sourceResultId: 'resurrect:1',
        facts: [
            new IntelFactInput(
                factOrdinal: 1,
                subjectKind: SubjectKindCode::Procurement,
                subjectId: $procurement->id,
                procurementId: $procurement->id,
                lotId: null,
                documentVersionId: $synth['version']->id,
                regionId: 77,
                sourceFamily: SourceFamilyCode::TechSpec,
                itemRef: 'resurrect',
                valueKind: ValueKindCode::Categorical,
                role: RoleCode::Required,
                actor: ActorCode::Contractor,
                polarity: PolarityCode::Affirmed,
                provenanceTier: ProvenanceTierCode::Text,
                evidenceLocator: ['quote' => 'попытка воскрешения'],
                piiState: PiiStateCode::Clean,
                redactorVersion: 1,
                snapshotGeneration: 1,
                searchText: 'Компрессор винтовой ВШ-400 воскрешение',
            ),
        ],
    );
    $directSentenceUpsert = $indexRepo->upsertReviewSentences(
        epochMonth: $epochMonth,
        levelId: 1,
        subjectId: $synth['version']->id,
        sentences: [
            new IntelReviewSentenceInput(
                sentenceOrdinal: 1,
                procurementId: $procurement->id,
                modeId: 1,
                text: 'Воскрешённая фраза ВШ-400',
                piiState: PiiStateCode::Clean,
            ),
        ],
    );
    $directTagSync = $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Procurement,
        entityId: (string) $procurement->id,
        procurementId: $procurement->id,
        tags: [new EntityTagInput($term->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment)],
    );

    expect($directFactUpsert)->toBe(0)
        ->and($directSentenceUpsert)->toBe(0)
        ->and($directTagSync)->toBe(0)
        ->and($intel->table('intel_searchable_facts')->where('procurement_id', $procurement->id)->count())->toBe(0)
        ->and($intel->table('intel_entity_tags')->where('procurement_id', $procurement->id)->count())->toBe(0)
        ->and($intel->table('intel_review_sentences')->where('procurement_id', $procurement->id)->count())->toBe(0);

    // 4. Идемпотентность: повторный вызов takedown на уже отозванной закупке с удалённым S3 завершается без ошибок.
    $redactedAtBefore = $intel->table('intel_archive_takedowns')
        ->where('procurement_id', $procurement->id)
        ->value('redacted_at');

    $secondTakedown = $takedownService->takedownProcurement(
        procurementId: $procurement->id,
        reason: 'Повторный 152-ФЗ запрос',
    );
    $redactedAtAfter = $intel->table('intel_archive_takedowns')
        ->where('procurement_id', $procurement->id)
        ->value('redacted_at');

    expect($secondTakedown['takedown_recorded'])->toBeTrue()
        ->and($secondTakedown['already_recorded'])->toBeTrue()
        ->and($secondTakedown['s3_objects_deleted'])->toBe(0)
        ->and($secondTakedown['facts_deleted'])->toBe(0)
        ->and($secondTakedown['syntheses_redacted'])->toBe(0)
        ->and($redactedAtAfter)->toBe($redactedAtBefore);
});

test('AC-1: точечный отзыв версии документа не воскрешается и сохраняет соседний документ закупки при recordProcurementArchiveTakedown=false', function (): void {
    Storage::fake('intel_s3');
    config()->set('intel.payload.storage', 'hybrid_s3');
    config()->set('intel.payload.disk', 'intel_s3');
    config()->set('intel.payload.inline_max_bytes', 64);

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Комплексная поставка котельного оборудования',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    $docA = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-docA',
                'value_kind' => 'categorical',
                'item' => 'Горелка газовая ГБЛ-100',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ГБЛ-100',
                'evidence' => [['fragment_id' => 'a1', 'quote' => 'Поставка горелки газовой ГБЛ-100.']],
            ],
        ],
        sentences: [['text' => 'Горелка газовая ГБЛ-100.', 'claim_ids' => ['c-docA']]],
        title: 'ТЗ_Горелка.pdf',
        forceExternalPayload: true,
    );

    $docB = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-docB',
                'value_kind' => 'categorical',
                'item' => 'Котёл водогрейный КВ-300',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'КВ-300',
                'evidence' => [['fragment_id' => 'b1', 'quote' => 'Поставка котла водогрейного КВ-300.']],
            ],
        ],
        sentences: [['text' => 'Котёл водогрейный КВ-300.', 'claim_ids' => ['c-docB']]],
        title: 'ТЗ_Котёл.pdf',
        forceExternalPayload: false,
    );

    $projector = new IntelFactProjector;
    $projector->projectProcurement($procurement->id);

    $takedownService = app(IntelArchiveTakedownService::class);
    $resA = $takedownService->takedownDocumentVersion(
        procurementId: $procurement->id,
        documentVersionId: $docA['version']->id,
        recordProcurementArchiveTakedown: false,
    );

    expect($resA['s3_objects_deleted'])->toBe(1)
        ->and($resA['facts_deleted'])->toBe(1)
        ->and($resA['review_sentences_deleted'])->toBe(1)
        ->and(Storage::disk('intel_s3')->missing((string) $docA['payload_ref']))->toBeTrue()
        ->and($takedownService->isTakedownActive(documentVersionId: $docA['version']->id))->toBeTrue()
        ->and($takedownService->isTakedownActive($procurement->id))->toBeFalse();

    // Повторная проекция не воскрешает docA, но docB остаётся в поиске.
    $projector->projectProcurement($procurement->id);
    expect($projector->projectSynthesis($docA['epoch_month'], $docA['version']->id))
        ->toBe(['facts' => 0, 'sentences' => 0]);

    $search = new IntelSearchService;
    expect($search->search(new IntelSearchCriteria(query: 'ГБЛ-100'), actor: $analyst)->totalFacts)->toBe(0)
        ->and($search->search(new IntelSearchCriteria(query: 'КВ-300'), actor: $analyst)->totalFacts)->toBe(1);
});

test('AC-2 + гонки: смена current_version_id, superseded_at, removed_at, гонка v1 после v2 и отставший индекс', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Модернизация насосной станции КНС-2',
        'published_at' => CarbonImmutable::now('UTC'),
        'head_generation' => 1,
    ]);

    // 1. Версия v1 ТЗ проецируется в индекс.
    $v1 = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-v1',
                'value_kind' => 'categorical',
                'item' => 'Насос старый КМ-50',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'КМ-50',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Устаревший насос КМ-50.']],
            ],
        ],
        sentences: [['text' => 'Старая версия ТЗ: насос КМ-50.', 'claim_ids' => ['c-v1']]],
        title: 'ТЗ_v1.pdf',
    );

    $projector = new IntelFactProjector;
    $projector->projectProcurement($procurement->id);

    $search = new IntelSearchService;
    expect($search->search(new IntelSearchCriteria(query: 'КМ-50', includeReviewSentences: true), actor: $analyst)->totalFacts)
        ->toBe(1);

    // 2. Смена головы current_version_id на v2 ДО переиндексации (отставший индекс / смена головы в середине запроса).
    $v2 = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-v2',
                'value_kind' => 'categorical',
                'item' => 'Насос новый КМ-80',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'КМ-80',
                'evidence' => [['fragment_id' => 'p2', 'quote' => 'Актуальный насос КМ-80.']],
            ],
        ],
        sentences: [['text' => 'Актуальная версия ТЗ: насос КМ-80.', 'claim_ids' => ['c-v2']]],
        title: 'ТЗ_v2.pdf',
        existingDocument: $v1['document'],
    );

    // До запуска проектора поиск немедленно отсекает устаревший v1 и сигнализирует projection_lag.
    $laggingSearch = $search->search(new IntelSearchCriteria(query: 'КМ-50', includeReviewSentences: true), actor: $analyst);
    expect($laggingSearch->totalFacts)->toBe(0)
        ->and($laggingSearch->isPartial)->toBeTrue()
        ->and($laggingSearch->partialReason)->toBe('projection_lag')
        ->and($laggingSearch->completeTotalAvailable)->toBeFalse()
        ->and($laggingSearch->staleFactsExcluded)->toBe(1);

    // 3. Синхронизация свежести немедленно удаляет факты/фразы v1 из БД и индексирует v2.
    $projector->syncFreshnessForProcurement($procurement->id);

    $intel = DB::connection('intel');
    expect($intel->table('intel_searchable_facts')->where('document_version_id', $v1['version']->id)->count())->toBe(0)
        ->and($intel->table('intel_review_sentences')->where('subject_id', $v1['version']->id)->count())->toBe(0)
        ->and($intel->table('intel_searchable_facts')->where('document_version_id', $v2['version']->id)->count())->toBe(1);

    $freshSearch = $search->search(new IntelSearchCriteria(query: 'КМ-80', includeReviewSentences: true), actor: $analyst);
    expect($freshSearch->totalFacts)->toBe(1)
        ->and($freshSearch->isPartial)->toBeFalse()
        ->and($freshSearch->completeTotalAvailable)->toBeTrue()
        ->and($freshSearch->hits[0]->reviewSentences)->toHaveCount(1);

    // 4. Гонка: запоздалый вызов projectSynthesis для старой версии v1 ПОСЛЕ активации v2 НЕ воскрешает v1!
    $raceResult = $projector->projectSynthesis($v1['epoch_month'], $v1['version']->id);
    expect($raceResult)->toBe(['facts' => 0, 'sentences' => 0])
        ->and($intel->table('intel_searchable_facts')->where('document_version_id', $v1['version']->id)->count())->toBe(0)
        ->and($intel->table('intel_searchable_facts')->where('document_version_id', $v2['version']->id)->count())->toBe(1);

    // 5. Установка superseded_at на extraction-анализе v2 (при наличии живого screening-анализа на той же версии!):
    //    поиск сразу скрывает v2 с projection_lag, а синхронизация свежести немедленно чистит факты и фразы.
    Analysis::factory()->create([
        'document_version_id' => $v2['version']->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => [
            'schema_version' => 2,
            'screening' => [
                'confidence' => 0.95,
                'summary' => 'ТЗ насосов КМ-80',
                'estimate_cardinality' => EstimateCardinality::None->value,
                'tags' => ['насосы'],
                'classification_note' => null,
                'page_count_estimate' => 2,
            ],
            'decision' => [
                'disposition' => ScreeningDisposition::Extract->value,
                'reason' => ScreeningDecisionReason::AnalyzerAvailable->value,
                'extraction_dispatched' => true,
            ],
        ],
    ]);
    DB::table('prc_ai_analyses')->where('id', $v2['analysis']->id)->update(['superseded_at' => now()]);

    $supersededSearch = $search->search(new IntelSearchCriteria(query: 'КМ-80', includeReviewSentences: true), actor: $analyst);
    expect($supersededSearch->totalFacts)->toBe(0)
        ->and($supersededSearch->isPartial)->toBeTrue()
        ->and($supersededSearch->partialReason)->toBe('projection_lag')
        ->and($supersededSearch->completeTotalAvailable)->toBeFalse();

    $projector->syncFreshnessForProcurement($procurement->id);
    expect($intel->table('intel_searchable_facts')->where('document_version_id', $v2['version']->id)->count())->toBe(0)
        ->and($intel->table('intel_review_sentences')->where('subject_id', $v2['version']->id)->count())->toBe(0);

    // 6. Удаление документа (prc_documents.removed_at) и снятие связи (prc_procurement_documents.removed_at)
    //    немедленно убирает факты ТЗ и сметы.
    $doc3 = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-doc3',
                'value_kind' => 'categorical',
                'item' => 'Задвижка клиновая ЗК-200',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ЗК-200',
                'evidence' => [['fragment_id' => 'p3', 'quote' => 'Задвижка клиновая ЗК-200.']],
            ],
        ],
        title: 'ТЗ_Задвижка.pdf',
    );
    $estDoc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'Смета_Задвижка.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $estVer = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'smeta_zk.xlsx']);
    $estDoc->forceFill(['current_version_id' => $estVer->id])->save();
    $estimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $estVer->id,
        'ordinal' => 1,
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'row_index' => 1,
        'name' => 'Монтаж задвижки клиновой ЗК-200',
        'unit' => 'шт',
        'quantity' => 3,
    ]);

    $projector->projectProcurement($procurement->id);
    expect($search->search(new IntelSearchCriteria(query: 'ЗК-200'), actor: $analyst)->totalFacts)->toBe(2);

    // Ставим removed_at на prc_documents для ТЗ и removed_at на prc_procurement_documents для сметы.
    DB::table('prc_documents')->where('id', $doc3['document']->id)->update(['removed_at' => now()]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $estDoc->id,
        'observed_at' => now()->subHour(),
        'removed_at' => now(),
    ]);

    expect($search->search(new IntelSearchCriteria(query: 'ЗК-200'), actor: $analyst)->totalFacts)->toBe(0);

    $projector->syncFreshnessForProcurement($procurement->id);
    expect($intel->table('intel_searchable_facts')->where('document_version_id', $doc3['version']->id)->count())->toBe(0)
        ->and($intel->table('intel_searchable_facts')->where('document_version_id', $estVer->id)->count())->toBe(0);

    // 7. Сдвиг head_generation в agelto сигнализирует projection_lag на карточке, а перепроекция его снимает.
    PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Клапан обратный КО-150',
        'quantity' => '1',
        'unit' => 'шт',
    ]);
    $projector->projectProcurement($procurement->id);
    DB::table('prc_procurements')->where('id', $procurement->id)->update(['head_generation' => 2]);

    $genLag = $search->search(new IntelSearchCriteria(query: 'КО-150'), actor: $analyst);
    expect($genLag->totalFacts)->toBe(1)
        ->and($genLag->isPartial)->toBeTrue()
        ->and($genLag->partialReason)->toBe('projection_lag')
        ->and($genLag->completeTotalAvailable)->toBeFalse();

    $projector->syncFreshnessForProcurement($procurement->id);
    $genFresh = $search->search(new IntelSearchCriteria(query: 'КО-150'), actor: $analyst);
    expect($genFresh->totalFacts)->toBe(1)
        ->and($genFresh->isPartial)->toBeFalse()
        ->and($genFresh->completeTotalAvailable)->toBeTrue();

    // 8. Скрытие площадки немедленно исключает закупку из поиска без раскрытия projection_lag.
    Platform::query()->where('id', $procurement->platform_id)->update(['is_public' => false]);
    $hiddenRes = $search->search(new IntelSearchCriteria(query: 'КО-150'), actor: $analyst);
    expect($hiddenRes->totalProcurements)->toBe(0)
        ->and($hiddenRes->totalFacts)->toBe(0)
        ->and($hiddenRes->isPartial)->toBeFalse();
});

test('AC-2: жёсткий инвариант tenant_id IS NULL гарантирован во всех запросах поиска, таксономии и отзыва', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка трансформаторов ТМГ-630',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $epochMonth = CarbonImmutable::instance($procurement->published_at)->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Трансформатор ТМГ-630 платформенный',
        'quantity' => '1',
        'unit' => 'шт',
    ]);

    $taxonomyRepo = new IntelTaxonomyRepository;
    $publicTerm = $taxonomyRepo->upsertTerm('equipment:transformers', TaxonomyAxisCode::Equipment, 'Трансформаторы');
    $tenantTerm = $taxonomyRepo->upsertTerm('equipment:tenant_secret', TaxonomyAxisCode::Equipment, 'Секретный тег тенанта');

    $taxonomyRepo->syncEntityTags(
        epochMonth: $epochMonth,
        entityKind: TaxonomyEntityKindCode::Procurement,
        entityId: (string) $procurement->id,
        procurementId: $procurement->id,
        tags: [new EntityTagInput($publicTerm->id, TaxonomyAxisCode::Equipment, TagRelationRoleCode::RequiredEquipment)],
    );

    (new IntelFactProjector)->projectProcurement($procurement->id);

    // Вставляем чужие tenant_id = 77 строки напрямую в intel_searchable_facts, intel_entity_tags и intel_review_sentences.
    $intel = DB::connection('intel');
    $intel->insert(<<<'SQL'
        INSERT INTO intel_searchable_facts (
            epoch_month, source_result_id, fact_ordinal, subject_kind_id, subject_id,
            procurement_id, tenant_id, source_family_id, item_ref, value_kind_id, role_id,
            actor_id, polarity_id, provenance_tier_id, effective_term_ids, evidence_locator,
            pii_state, redactor_version, snapshot_generation, search_text
        ) VALUES (
            ?, 'tenant77:fact:1', 1, 1, ?, ?, 77, 1, 'tenant_secret', 1, 1, 1, 1, 1, ?::integer[],
            '{"quote":"секрет тенанта 77"}'::jsonb, 1, 1, 1, 'Трансформатор ТМГ-630 ЧУЖОЙ_ТЕНАНТ_77'
        )
        SQL, [$epochMonth, $procurement->id, $procurement->id, '{'.$tenantTerm->id.'}']);

    $intel->insert(<<<'SQL'
        INSERT INTO intel_entity_tags (
            epoch_month, entity_kind_id, entity_id, procurement_id, tenant_id,
            term_id, axis_id, relation_role_id, provenance_tier_id, is_active
        ) VALUES (
            ?, 1, ?, ?, 77, ?, ?, 2, 1, true
        )
        SQL, [$epochMonth, (string) $procurement->id, $procurement->id, $tenantTerm->id, TaxonomyAxisCode::Equipment->value]);

    $intel->insert(<<<'SQL'
        INSERT INTO intel_review_sentences (
            epoch_month, id, procurement_id, subject_id, tenant_id, level_id, mode_id,
            sentence_ordinal, text, pii_state
        ) VALUES (
            ?, ?, ?, ?, 77, 2, 1, 1, 'Трансформатор ТМГ-630 секретная фраза тенанта 77', 1
        )
        SQL, [$epochMonth, (string) Str::uuid7(), $procurement->id, $procurement->id]);

    // 1. Все платформенные факты пишутся строго с tenant_id IS NULL.
    $nonNullPlatformFacts = $intel->table('intel_searchable_facts')
        ->where('source_result_id', 'like', 'card_item:%')
        ->whereNotNull('tenant_id')
        ->count();
    expect($nonNullPlatformFacts)->toBe(0);

    // 2. Поиск и таксономия НИКОГДА не возвращают данные чужого тенанта 77.
    expect($taxonomyRepo->listActiveTermIdsForProcurement($procurement->id))->toBe([$publicTerm->id]);

    $search = new IntelSearchService;
    $res = $search->search(
        new IntelSearchCriteria(query: 'ТМГ-630', includeReviewSentences: true),
        actor: $analyst,
    );
    expect($res->totalFacts)->toBe(1)
        ->and($res->hits[0]->facts[0]->searchText)->not->toContain('ЧУЖОЙ_ТЕНАНТ_77')
        ->and($res->hits[0]->reviewSentences)->toBe([]);

    // Попытка передать tenantId != NULL через PackageReadScope жёстко отклоняется.
    $tenantScope = new PackageReadScope(
        procurements: Procurement::query(),
        documents: Document::query(),
        analyses: Analysis::query(),
        estimates: Estimate::query(),
        tenantId: 77,
    );
    expect(fn () => $search->search(new IntelSearchCriteria(query: 'ТМГ-630'), scope: $tenantScope))
        ->toThrow(InvalidArgumentException::class);

    // 3. 152-ФЗ takedown платформенных данных работает строго по tenant_id IS NULL.
    app(IntelArchiveTakedownService::class)->takedownProcurement($procurement->id);
    expect($intel->table('intel_searchable_facts')->where('procurement_id', $procurement->id)->whereNull('tenant_id')->count())->toBe(0)
        ->and($intel->table('intel_searchable_facts')->where('procurement_id', $procurement->id)->where('tenant_id', 77)->count())->toBe(1);
});

test('AC-2 негатив: при недоступности DB::connection(intel) AnalysisResource, ViewAnalysis, базовый поиск 01.3 и IntelSearchService работают без 500', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка дизель-генератора ДГУ-250',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    $synth = freshnessCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-dgu',
                'value_kind' => 'categorical',
                'item' => 'Дизель-генератор ДГУ-250',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ДГУ-250',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Поставка ДГУ-250.']],
            ],
        ],
    );

    $screeningAnalysis = Analysis::factory()->create([
        'document_version_id' => $synth['version']->id,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => [
            'schema_version' => 2,
            'screening' => [
                'confidence' => 0.95,
                'summary' => 'Техническое задание на поставку дизель-генератора ДГУ-250',
                'estimate_cardinality' => EstimateCardinality::None->value,
                'tags' => ['энергетика'],
                'classification_note' => null,
                'page_count_estimate' => 3,
            ],
            'decision' => [
                'disposition' => ScreeningDisposition::Extract->value,
                'reason' => ScreeningDecisionReason::AnalyzerAvailable->value,
                'extraction_dispatched' => true,
            ],
        ],
    ]);

    $originalIntelConfig = config('database.connections.intel');

    try {
        // Ломаем подключение intel (имитация недоступности внешней БД agelto_intel).
        DB::purge('intel');
        config([
            'database.connections.intel.host' => '127.0.0.1',
            'database.connections.intel.port' => 1,
            'database.connections.intel.database' => 'agelto_intel_test_unreachable',
            'database.connections.intel.connect_timeout' => 1,
        ]);

        // 1. Filament AnalysisResource (список и карточка с intel-pointer/1) продолжают работать без 500!
        actingAs($operator);
        Livewire::test(ListAnalyses::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$screeningAnalysis, $synth['analysis']]);

        Livewire::test(ViewAnalysis::class, ['record' => $synth['analysis']->id])
            ->assertSuccessful()
            ->assertSee('Ограниченный режим (без полного тела обзора)');

        // 2. Базовый поиск 01.3 (BaselineSearchRepository по agelto) продолжает работать без 500!
        $scope = new PackageReadScope(
            procurements: Procurement::query(),
            documents: Document::query(),
            analyses: Analysis::query(),
            estimates: Estimate::query(),
        );
        $baseline = (new BaselineSearchRepository)->search(
            $scope,
            new BaselineSearchQuery(mode: BaselineSearchMode::B1, search: 'ДГУ-250'),
        );
        expect($baseline->total)->toBe(1)
            ->and($baseline->allProcurementIds)->toBe([$procurement->id]);

        // 3. IntelSearchService при недоступности intel мягко деградирует без 500.
        $intelDegraded = (new IntelSearchService)->search(
            new IntelSearchCriteria(query: 'ДГУ-250'),
            actor: $analyst,
        );
        expect($intelDegraded->totalProcurements)->toBe(0)
            ->and($intelDegraded->totalFacts)->toBe(0)
            ->and($intelDegraded->isPartial)->toBeTrue()
            ->and($intelDegraded->partialReason)->toBe('intel_unavailable')
            ->and($intelDegraded->completeTotalAvailable)->toBeFalse();
    } finally {
        DB::purge('intel');
        config(['database.connections.intel' => $originalIntelConfig]);
        DB::purge('intel');
    }
});
