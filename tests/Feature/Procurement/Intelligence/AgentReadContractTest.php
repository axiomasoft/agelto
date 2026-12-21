<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\Procurement\PurchaseItem;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Agent\AgentSelectionRepository;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEvent;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionInput;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkRelationCode;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewInput;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AgentReadFacade;
use App\Services\Procurement\Intelligence\Agent\AgentSelectionExpiredException;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use App\Services\Procurement\Intelligence\Diff\PackageDiffService;
use App\Services\Procurement\Intelligence\Search\IntelArchiveTakedownService;
use App\Services\Procurement\Intelligence\Search\IntelFactProjector;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshesIntelDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class);

/**
 * Создаёт документ, версию, активный синтез в `agelto_intel` и квитанцию `intel-pointer/1` в `prc_ai_analyses`.
 *
 * @param  list<array<string, mixed>>  $claims
 * @param  list<array<string, mixed>>  $sentences
 * @return array{document: Document, version: DocumentVersion, analysis: Analysis, synthesis_id: string, epoch_month: string}
 */
function agentTestCreateTechSpecSynthesis(
    Procurement $procurement,
    array $claims,
    array $sentences = [],
    string $title = 'Техническое задание.pdf',
): array {
    $epochMonth = CarbonImmutable::instance($procurement->published_at ?? now())->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $document = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => $title,
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);

    $version = DocumentVersion::factory()->for($document)->create([
        'filename' => $title,
        'content_hash' => hash('sha256', 'agent-doc-'.$document->id.'-'.Str::uuid7()),
    ]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $envelope = new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => 'tech_spec',
                'fragment_span' => ['start_page' => 1, 'end_page' => 3],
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
        coverage: ['pages_total' => 3, 'pages_covered' => 3],
        sourceObservedAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
    );

    $synthesisRepo = app(IntelSynthesisRepository::class);
    $runId = ProcessUuid::derived('agent-run-'.$version->id.'-'.Str::uuid7());
    $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of('agent-content-'.$version->id),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('agent-recipe-'.$version->id),
        envelope: $envelope,
        piiState: PiiStateCode::Redacted,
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
        'epoch_month' => $epochMonth,
    ];
}

function agentTestRecordMembership(
    int $procurementId,
    int $documentId,
    ?int $versionId,
    MembershipEventKind $kind,
    CarbonImmutable $observedAt,
    ?string $contentHash = null,
    ?string $revisionRef = null,
): void {
    $utc = $observedAt->utc();
    app(IntelPartitionManager::class)->ensure($utc);

    app(PackageMembershipEventRepository::class)->recordBatchFailOpen([
        new MembershipEvent(
            epochMonth: $utc,
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procurementId,
            documentId: $documentId,
            eventKind: $kind,
            observedAt: $utc,
            documentVersionId: $versionId,
            contentHash: $contentHash,
            sourceRevisionRef: $revisionRef,
        ),
    ]);
}

test('AC-1 и откат: intel_agent_selections соблюдает CHECK(tenant_id IS NULL), индекс (created_by, created_at DESC) и чистый down()', function (): void {
    $intel = DB::connection('intel');
    $pgsql = DB::connection('pgsql');

    // Таблица существует только в agelto_intel и отсутствует в agelto.
    expect($pgsql->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t")->t)->toBeNull()
        ->and($intel->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t")->t)->toBe('intel_agent_selections');

    // Индекс (created_by, created_at DESC) присутствует.
    $indexDef = $intel->selectOne(
        "SELECT indexdef FROM pg_indexes WHERE tablename = 'intel_agent_selections' AND indexname = 'intel_agent_selections_created_by_created_at_idx'"
    );
    expect($indexDef)->not->toBeNull()
        ->and((string) $indexDef->indexdef)->toContain('created_by')
        ->and((string) $indexDef->indexdef)->toContain('created_at DESC');

    // DB CHECK (tenant_id IS NULL) физически отклоняет ненулевой UUID tenant_id (23514).
    try {
        $intel->table('intel_agent_selections')->insert([
            'id' => (string) Str::uuid7(),
            'created_by' => 42,
            'tenant_id' => (string) Str::uuid7(),
            'query_spec' => json_encode(['query' => 'насос'], JSON_THROW_ON_ERROR),
            'subject_refs' => json_encode([], JSON_THROW_ON_ERROR),
            'subjects_count' => 0,
            'expires_at' => null,
        ]);
        $this->fail('Expected CHECK (tenant_id IS NULL) violation.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }

    // Откат миграции 06.1a (динамический --step до 2026_12_21_000004 включительно) чисто удаляет
    // intel_agent_selections (и зависимые последующие миграции), не затрагивая более ранние таблицы.
    $stepsToSelections = (int) $intel->table('migrations')
        ->where('migration', '>=', '2026_12_21_000004_create_intel_agent_selections_table')
        ->count();
    expect($stepsToSelections)->toBeGreaterThanOrEqual(1);

    expect(Artisan::call('migrate:rollback', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--step' => $stepsToSelections,
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    expect($intel->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t")->t)->toBeNull()
        ->and($intel->selectOne("SELECT to_regclass('public.intel_package_reviews') AS t")->t)->toBe('intel_package_reviews')
        ->and($intel->selectOne("SELECT to_regclass('public.intel_searchable_facts') AS t")->t)->toBe('intel_searchable_facts');

    // Повторное накатывание полностью восстанавливает таблицу.
    expect(Artisan::call('migrate', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    expect($intel->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t")->t)->toBe('intel_agent_selections');
});

test('AC-1 и негатив: побитовая идентичность видимости между Filament и 4 операциями агента на полной и урезанной ролях (Procurement+Estimate без Document/Analysis)', function (): void {
    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(2);
    $t2 = $t1->addHours(2);

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка насосного оборудования КНС-7',
        'published_at' => $t1,
        'currency' => 'RUB',
        'initial_price' => '500000.00',
    ]);

    // Скрытая training-закупка: никогда не должна попадать ни в Filament, ни в агента.
    $trainingPlatform = Platform::query()->firstOrCreate(
        attributes: ['code' => Platform::TRAINING_CODE],
        values: Platform::factory()->training()->raw(),
    );
    $trainingRegistry = Registry::factory()->for($trainingPlatform)->create();
    $trainingProc = Procurement::factory()->create([
        'platform_id' => $trainingPlatform->id,
        'registry_id' => $trainingRegistry->id,
        'title' => 'ОБУЧАЮЩАЯ_ЗАКУПКА_НАСОС_ЦН40',
        'published_at' => $t1,
    ]);
    PurchaseItem::factory()->create([
        'procurement_id' => $trainingProc->id,
        'position_number' => 1,
        'name' => 'Насос центробежный ЦН-40 обучающий',
        'quantity' => '10',
        'unit' => 'шт',
    ]);

    // Карточка публичной закупки.
    $cardItem = PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Насос центробежный ЦН-40',
        'quantity' => '4',
        'unit' => 'шт',
    ]);

    // Смета (2 версии для compare).
    $estDoc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $estHash1 = hash('sha256', 'est-v1');
    $estHash2 = hash('sha256', 'est-v2');
    $estVer1 = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx', 'content_hash' => $estHash1]);
    $estVer2 = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx', 'content_hash' => $estHash2]);
    $estDoc->forceFill(['current_version_id' => $estVer2->id])->save();

    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $estVer1->id,
        'estimate_number' => 'ЛСР-ЦН40',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '200000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'duplicate_of_estimate_id' => null,
    ]);
    $estimateV2 = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $estVer2->id,
        'estimate_number' => 'ЛСР-ЦН40',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '320000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'duplicate_of_estimate_id' => null,
    ]);
    $estimateItem = EstimateItem::factory()->create([
        'estimate_id' => $estimateV2->id,
        'row_index' => 1,
        'code' => 'ФССЦ-01',
        'name' => 'Монтаж насоса центробежного ЦН-40',
        'unit' => 'шт',
        'quantity' => 4,
    ]);

    // ТЗ + синтез в agelto_intel + квитанция в prc_ai_analyses.
    $synth = agentTestCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'claim-pump-cn40',
                'value_kind' => 'numeric_range',
                'item' => 'Насос центробежный ЦН-40',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'parameter_code' => 'flow_per_unit',
                'num_min' => '40',
                'unit' => 'м³/ч',
                'evidence' => [
                    [
                        'fragment_id' => 'sec-7-3',
                        'quote' => 'Пункт 7.3 СЕКРЕТНОГО ТЗ: подрядчик поставляет насос ЦН-40 с подачей не менее 40 м³/ч.',
                    ],
                ],
            ],
        ],
        sentences: [
            [
                'text' => 'СЕКРЕТНАЯ_ФРАЗА_ОБЗОРА: подрядчик поставляет насос ЦН-40 по ТЗ.',
                'claim_ids' => ['claim-pump-cn40'],
            ],
        ],
        title: 'СЕКРЕТНОЕ_ТЗ_ЦН40.pdf',
    );

    // Ревизии и H3-min события + PackageReview для compare и package.
    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Поставка насосного оборудования КНС-7 (ред. 1)', 'currency' => 'RUB'],
        'detected_at' => $t1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Поставка насосного оборудования КНС-7 (ред. 2)', 'currency' => 'RUB'],
        'detected_at' => $t2,
    ]);

    agentTestRecordMembership($procurement->id, $estDoc->id, $estVer1->id, MembershipEventKind::Added, $t1, $estHash1, '1');
    agentTestRecordMembership($procurement->id, $synth['document']->id, $synth['version']->id, MembershipEventKind::Added, $t1, (string) $synth['version']->content_hash, '1');
    agentTestRecordMembership($procurement->id, $estDoc->id, $estVer2->id, MembershipEventKind::HashChanged, $t2, $estHash2, '2');

    $reviewRepo = app(PackageReviewRepository::class);
    $reviewRepo->saveActiveReview(
        input: new PackageReviewInput(
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procurement->id,
            procurementId: $procurement->id,
            lotId: null,
            sourcePackageFingerprint: hash('sha256', 'agent-parity-r1'),
            rulesVersion: 'reconcile/1',
            coverage: ['documents_total' => 2],
            conflictsCount: 0,
            summaryJson: [
                'reconciled_items' => [
                    [
                        'link_key' => 'req:secret-tz-pump',
                        'name' => 'СЕКРЕТНАЯ_ПОЗИЦИЯ_ТЗ_НАСОС',
                        'effective_actor' => 'customer',
                        'resolved_quantity' => '2',
                        'resolved_unit' => 'шт',
                        'document_version_ids' => [$synth['version']->id],
                    ],
                ],
            ],
            demandLines: [],
            observedAt: $t1->toDateTimeImmutable(),
            forceRebuild: true,
        ),
    );
    $reviewRepo->saveActiveReview(
        input: new PackageReviewInput(
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procurement->id,
            procurementId: $procurement->id,
            lotId: null,
            sourcePackageFingerprint: hash('sha256', 'agent-parity-r2'),
            rulesVersion: 'reconcile/1',
            coverage: ['documents_total' => 2],
            conflictsCount: 1,
            summaryJson: [
                'reconciled_items' => [
                    [
                        'link_key' => 'req:secret-tz-pump',
                        'name' => 'СЕКРЕТНАЯ_ПОЗИЦИЯ_ТЗ_НАСОС',
                        'effective_actor' => 'contractor',
                        'resolved_quantity' => '4',
                        'resolved_unit' => 'шт',
                        'document_version_ids' => [$synth['version']->id],
                    ],
                    [
                        'link_key' => 'est:pump-cn40',
                        'name' => 'Сметная позиция насос ЦН-40',
                        'effective_actor' => 'contractor',
                        'resolved_quantity' => '4',
                        'resolved_unit' => 'шт',
                        'document_version_ids' => [$estVer2->id],
                    ],
                ],
            ],
            demandLines: [],
            observedAt: $t2->toDateTimeImmutable(),
            forceRebuild: true,
        ),
        linkDecisions: [
            new LinkDecisionInput(
                linkKey: 'req:secret-tz-pump',
                status: LinkDecisionStatus::Conflict,
                conflictKind: 'quantity_mismatch',
                relation: LinkRelationCode::Contradicts,
                leftEvidenceRef: ['document_version_id' => $synth['version']->id, 'quote' => 'СЕКРЕТНЫЙ_КОНФЛИКТ_ТЗ'],
                rightEvidenceRef: ['document_version_id' => $estVer2->id, 'quote' => '4 шт'],
                sourceVersionsHash: hash('sha256', 'conflict-v2'),
                ruleVersion: 'reconcile/1',
                questionText: 'Уточнить количество насоса ЦН-40 по ТЗ и смете',
            ),
        ],
    );

    // Проецируем обе закупки в поисковую витрину agelto_intel.
    $projector = new IntelFactProjector;
    $projector->projectProcurement($procurement->id);
    $projector->projectProcurement($trainingProc->id);

    $techSpecFactId = (int) DB::connection('intel')->table('intel_searchable_facts')
        ->where('procurement_id', $procurement->id)
        ->where('document_version_id', $synth['version']->id)
        ->value('id');
    $estimateFactId = (int) DB::connection('intel')->table('intel_searchable_facts')
        ->where('procurement_id', $procurement->id)
        ->where('document_version_id', $estVer2->id)
        ->value('id');
    $sentenceId = (string) DB::connection('intel')->table('intel_review_sentences')
        ->where('procurement_id', $procurement->id)
        ->value('id');

    expect($techSpecFactId)->toBeGreaterThan(0)
        ->and($estimateFactId)->toBeGreaterThan(0)
        ->and($sentenceId)->not->toBe('');

    $facade = app(AgentReadFacade::class);
    $gate = app(AuthorizedIntelligenceReadGate::class);

    // --- Профиль 1: Полный аналитик (Filament vs Agent parity) ---
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $filamentProcIds = ProcurementResource::ownerVisibilityQuery()->orderBy('id')->pluck('id')->map(fn ($v): int => (int) $v)->all();
    expect($gate->visibleProcurementIds($analyst))->toBe($filamentProcIds)
        ->and($filamentProcIds)->toContain($procurement->id)
        ->and($filamentProcIds)->not->toContain($trainingProc->id);

    $analystSearch = $facade->search($analyst, [
        'query' => 'ЦН-40',
        'filters' => ['include_review_sentences' => true],
    ]);
    expect($analystSearch->status)->toBe(AgentOperationStatus::Ok)
        ->and($analystSearch->selectionId)->not->toBeNull()
        ->and($analystSearch->data['total_procurements'])->toBe(1)
        ->and($analystSearch->data['cards'][0]['procurement_id'])->toBe($procurement->id)
        ->and($analystSearch->data['total_facts'])->toBe(3)
        ->and($analystSearch->data['cards'][0]['review_sentences'])->toHaveCount(1);

    $analystPkg = $facade->package($analyst, $procurement->id, ['selection_id' => $analystSearch->selectionId]);
    $filamentEstSummary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);
    expect($analystPkg->status)->toBe(AgentOperationStatus::Ok)
        ->and(count($analystPkg->data['documents']))->toBe(2)
        ->and(collect($analystPkg->data['estimates'])->pluck('estimate_id')->all())
        ->toBe(collect($filamentEstSummary['estimates'])->pluck('id')->all())
        ->and($analystPkg->data['conflicts'])->toHaveCount(1)
        ->and($analystPkg->data['review_sentences'])->toHaveCount(1);

    $analystEvidence = $facade->evidence($analyst, [
        'card_item:'.$cardItem->id,
        'estimate:'.$estimateV2->id,
        'estimate_item:'.$estimateItem->id,
        'synthesis:'.$synth['synthesis_id'].':claim-pump-cn40',
        'review_sentence:'.$sentenceId,
    ], ['selection_id' => $analystSearch->selectionId]);
    expect($analystEvidence->status)->toBe(AgentOperationStatus::Ok)
        ->and($analystEvidence->data['fragments'])->toHaveCount(5);
    $synthFrag = collect($analystEvidence->data['fragments'])->firstWhere('kind', 'synthesis');
    expect($synthFrag['quote'] ?? '')->toContain('Пункт 7.3 СЕКРЕТНОГО ТЗ');

    $analystCompare = $facade->compare($analyst, $procurement->id, [
        'before_revision' => 1,
        'after_revision' => 2,
        'selection_id' => $analystSearch->selectionId,
    ]);
    $filamentDiff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $analyst);
    expect($analystCompare->status)->toBe(AgentOperationStatus::Ok)
        ->and(count($analystCompare->data['card_changes']))->toBe(count($filamentDiff->cardChanges))
        ->and(count($analystCompare->data['document_changes']))->toBe(count($filamentDiff->documentChanges))
        ->and(count($analystCompare->data['estimate_changes']))->toBe(count($filamentDiff->estimateChanges))
        ->and(count($analystCompare->data['item_changes']))->toBe(count($filamentDiff->itemChanges));

    // --- Профиль 2 (НЕГАТИВ): ProcurementPermission::View + EstimatePermission::View БЕЗ Document/Analysis ---
    $restrictedUser = User::factory()->create();
    $this->actingAsWithPermissions($restrictedUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $restrictedFilamentSummary = app(ProcurementEstimateSummaryService::class)->summarize($procurement);
    $restrictedFilamentDiff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $restrictedUser);

    // 1) search: только карточка + смета, 0 заголовков документов, 0 ТЗ, 0 обзорных фраз.
    $restrictedSearch = $facade->search($restrictedUser, [
        'query' => 'ЦН-40',
        'filters' => ['include_review_sentences' => true],
    ]);
    $restrictedSearchJson = json_encode($restrictedSearch->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($restrictedSearch->data['total_procurements'])->toBe(1)
        ->and($restrictedSearch->data['total_facts'])->toBe(2)
        ->and($restrictedSearch->data['cards'][0]['review_sentences'])->toBe([])
        ->and($restrictedSearchJson)->not->toContain('СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx')
        ->and($restrictedSearchJson)->not->toContain('СЕКРЕТНОЕ_ТЗ_ЦН40.pdf')
        ->and($restrictedSearchJson)->not->toContain('Пункт 7.3 СЕКРЕТНОГО ТЗ')
        ->and($restrictedSearchJson)->not->toContain('СЕКРЕТНАЯ_ФРАЗА_ОБЗОРА');

    foreach ($restrictedSearch->data['cards'][0]['matches'] as $match) {
        expect($match['document_title'])->toBeNull()
            ->and($match['document_version_id'])->toBeNull()
            ->and($match['source_family'])->not->toBe('tech_spec');
    }

    // 2) package: совпадает со сводкой Filament — есть сметы без document_title, 0 документов, 0 ТЗ/конфликтов/фраз.
    $restrictedPkg = $facade->package($restrictedUser, $procurement->id, ['selection_id' => $restrictedSearch->selectionId]);
    $restrictedPkgJson = json_encode($restrictedPkg->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($restrictedPkg->data['documents'])->toBe([])
        ->and(count($restrictedPkg->data['estimates']))->toBe(count($restrictedFilamentSummary['estimates']))
        ->and($restrictedPkg->data['estimates'][0]['document_title'])->toBeNull()
        ->and($restrictedPkg->data['estimates'][0]['document_id'])->toBeNull()
        ->and($restrictedPkg->data['conflicts'])->toBe([])
        ->and($restrictedPkg->data['review_sentences'])->toBe([])
        ->and($restrictedPkgJson)->not->toContain('СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx')
        ->and($restrictedPkgJson)->not->toContain('СЕКРЕТНОЕ_ТЗ_ЦН40.pdf')
        ->and($restrictedPkgJson)->not->toContain('СЕКРЕТНАЯ_ПОЗИЦИЯ_ТЗ_НАСОС')
        ->and($restrictedPkgJson)->not->toContain('СЕКРЕТНЫЙ_КОНФЛИКТ_ТЗ')
        ->and($restrictedPkgJson)->not->toContain('СЕКРЕТНАЯ_ФРАЗА_ОБЗОРА');

    // 3) evidence: карточка и смета доступны без заголовков документов; ТЗ-факт, синтез и обзорная фраза жёстко отклонены!
    $restrictedAllowedEv = $facade->evidence($restrictedUser, [
        'card_item:'.$cardItem->id,
        'estimate:'.$estimateV2->id,
        'estimate_item:'.$estimateItem->id,
        'fact:'.$estimateFactId,
    ], ['selection_id' => $restrictedSearch->selectionId]);
    $restrictedAllowedEvJson = json_encode($restrictedAllowedEv->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($restrictedAllowedEv->status)->toBe(AgentOperationStatus::Ok)
        ->and($restrictedAllowedEv->data['fragments'])->toHaveCount(4)
        ->and($restrictedAllowedEvJson)->not->toContain('СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx');
    foreach ($restrictedAllowedEv->data['fragments'] as $frag) {
        expect($frag['document_title'])->toBeNull()
            ->and($frag['document_id'])->toBeNull();
    }

    $restrictedDeniedEv = $facade->evidence($restrictedUser, [
        'fact:'.$techSpecFactId,
        'synthesis:'.$synth['synthesis_id'].':claim-pump-cn40',
        'review_sentence:'.$sentenceId,
    ], ['selection_id' => $restrictedSearch->selectionId]);
    $restrictedDeniedEvJson = json_encode($restrictedDeniedEv->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($restrictedDeniedEv->status)->toBe(AgentOperationStatus::Denied)
        ->and($restrictedDeniedEv->data['fragments'])->toBe([])
        ->and($restrictedDeniedEvJson)->not->toContain('СЕКРЕТНОЕ_ТЗ_ЦН40.pdf')
        ->and($restrictedDeniedEvJson)->not->toContain('Пункт 7.3 СЕКРЕТНОГО ТЗ')
        ->and($restrictedDeniedEvJson)->not->toContain('СЕКРЕТНАЯ_ФРАЗА_ОБЗОРА');

    // 4) compare: совпадает с PackageDiffService — diff карточки + дельта сметы без document_title, 0 документов и 0 ТЗ-позиций!
    $restrictedCompare = $facade->compare($restrictedUser, $procurement->id, [
        'before_revision' => 1,
        'after_revision' => 2,
        'selection_id' => $restrictedSearch->selectionId,
    ]);
    $restrictedCompareJson = json_encode($restrictedCompare->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect(count($restrictedCompare->data['card_changes']))->toBe(count($restrictedFilamentDiff->cardChanges))
        ->and($restrictedCompare->data['document_changes'])->toBe([])
        ->and(count($restrictedCompare->data['estimate_changes']))->toBe(count($restrictedFilamentDiff->estimateChanges))
        ->and($restrictedCompare->data['estimate_changes'][0]['document_title'])->toBeNull()
        ->and($restrictedCompare->data['estimate_changes'][0]['document_id'])->toBeNull()
        ->and($restrictedCompare->data['estimate_changes'][0]['delta_amount'])->toBe('120000.00')
        ->and(count($restrictedCompare->data['item_changes']))->toBe(count($restrictedFilamentDiff->itemChanges))
        ->and(collect($restrictedCompare->data['item_changes'])->pluck('origin')->unique()->all())->toBe(['estimate'])
        ->and(collect($restrictedCompare->data['item_changes'])->pluck('old_ref')->unique()->all())->toBe([null])
        ->and(collect($restrictedCompare->data['item_changes'])->pluck('new_ref')->unique()->all())->toBe([null])
        ->and($restrictedCompareJson)->not->toContain('СЕКРЕТНАЯ_СМЕТА_ЦН40.xlsx')
        ->and($restrictedCompareJson)->not->toContain('СЕКРЕТНОЕ_ТЗ_ЦН40.pdf')
        ->and($restrictedCompareJson)->not->toContain('СЕКРЕТНАЯ_ПОЗИЦИЯ_ТЗ_НАСОС');

    // --- Профиль 3: Пользователь без ProcurementPermission::View получает жёсткий отказ на всех 4 операциях ---
    $guest = User::factory()->create();
    actingAs($guest);

    expect(fn () => $facade->search($guest, ['query' => 'ЦН-40']))->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->package($guest, $procurement->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->evidence($guest, ['card_item:'.$cardItem->id]))->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->compare($guest, $procurement->id, ['before_revision' => 1, 'after_revision' => 2]))->toThrow(AuthorizationException::class);
});

test('AC-2 негатив: чужой selection_id другого пользователя жёстко отклоняется даже для SuperAdmin с 0 утечкой состава', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole(AnalystRole::class);

    $otherUser = User::factory()->create();
    $otherUser->assignRole(SuperAdminRole::class);

    $procurement = Procurement::factory()->create([
        'title' => 'Приватная выборка компрессора',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $cardItem = PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Компрессор приватный КП-10',
        'quantity' => '1',
        'unit' => 'шт',
    ]);
    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Компрессор ред 1'],
        'detected_at' => now()->subHour(),
    ]);

    (new IntelFactProjector)->projectProcurement($procurement->id);

    $facade = app(AgentReadFacade::class);
    $selectionRepo = app(AgentSelectionRepository::class);

    actingAs($owner);
    $searchRes = $facade->search($owner, ['query' => 'КП-10']);
    $selectionId = (string) $searchRes->selectionId;

    expect($selectionId)->not->toBe('')
        ->and($selectionRepo->findOwnedForActor($selectionId, (int) $owner->id))->not->toBeNull()
        ->and($selectionRepo->findOwnedForActor($selectionId, (int) $otherUser->id))->toBeNull();

    // Чужой пользователь получает жёсткий AuthorizationException во всех точках входа.
    actingAs($otherUser);
    expect(fn () => $selectionRepo->requireOwnedForActor($selectionId, (int) $otherUser->id))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->package($otherUser, $procurement->id, ['selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->evidence($otherUser, ['card_item:'.$cardItem->id], ['selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->compare($otherUser, $procurement->id, ['selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class);
});

test('AC-2 негатив: 152-ФЗ takedown и снятая связь removed_at не возвращаются ни одной из 4 операций', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(4);
    $t2 = $t1->addHours(2);

    $procurement = Procurement::factory()->create([
        'title' => 'Котельная модернизация КВ-900',
        'published_at' => $t1,
    ]);

    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Котельная ред 1'],
        'detected_at' => $t1,
    ]);
    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Котельная ред 2'],
        'detected_at' => $t2,
    ]);

    // 1. Активный документ (должен остаться видимым до отзыва всей закупки).
    $keepSynth = agentTestCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [[
            'id' => 'c-keep',
            'value_kind' => 'categorical',
            'item' => 'Котёл активный КВ-900',
            'role' => 'required',
            'actor' => 'contractor',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'value' => 'КВ-900',
            'evidence' => [['fragment_id' => 'f-keep', 'quote' => 'Котёл активный КВ-900 остаётся в пакете.']],
        ]],
        sentences: [['text' => 'Котёл активный КВ-900.', 'claim_ids' => ['c-keep']]],
        title: 'АКТИВНОЕ_ТЗ_КВ900.pdf',
    );

    // 2. Документ, который будет отозван по 152-ФЗ (version-level).
    $takedownSynth = agentTestCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [[
            'id' => 'c-td',
            'value_kind' => 'categorical',
            'item' => 'Горелка отозванная КВ-900-152ФЗ',
            'role' => 'required',
            'actor' => 'contractor',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'value' => 'КВ-900-152ФЗ',
            'evidence' => [['fragment_id' => 'f-td', 'quote' => 'ОТОЗВАННЫЙ_152ФЗ_ФРАГМЕНТ КВ-900.']],
        ]],
        sentences: [['text' => 'ОТОЗВАННАЯ_152ФЗ_ФРАЗА КВ-900.', 'claim_ids' => ['c-td']]],
        title: 'ОТОЗВАННЫЙ_152ФЗ_ДОКУМЕНТ.pdf',
    );

    // 3. Документ, у которого будет снята связь prc_procurement_documents.removed_at.
    $removedLinkSynth = agentTestCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [[
            'id' => 'c-rm',
            'value_kind' => 'categorical',
            'item' => 'Клапан снятый КВ-900-REMOVED',
            'role' => 'required',
            'actor' => 'contractor',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'value' => 'КВ-900-REMOVED',
            'evidence' => [['fragment_id' => 'f-rm', 'quote' => 'СНЯТАЯ_СВЯЗЬ_ФРАГМЕНТ КВ-900.']],
        ]],
        sentences: [['text' => 'СНЯТАЯ_СВЯЗЬ_ФРАЗА КВ-900.', 'claim_ids' => ['c-rm']]],
        title: 'СНЯТАЯ_СВЯЗЬ_ДОКУМЕНТ.pdf',
    );

    agentTestRecordMembership($procurement->id, $keepSynth['document']->id, $keepSynth['version']->id, MembershipEventKind::Added, $t1, (string) $keepSynth['version']->content_hash, '1');
    agentTestRecordMembership($procurement->id, $takedownSynth['document']->id, $takedownSynth['version']->id, MembershipEventKind::Added, $t2, (string) $takedownSynth['version']->content_hash, '2');
    agentTestRecordMembership($procurement->id, $removedLinkSynth['document']->id, $removedLinkSynth['version']->id, MembershipEventKind::Added, $t2, (string) $removedLinkSynth['version']->content_hash, '2');

    (new IntelFactProjector)->projectProcurement($procurement->id);

    $takedownFactId = (int) DB::connection('intel')->table('intel_searchable_facts')
        ->where('document_version_id', $takedownSynth['version']->id)
        ->value('id');
    $removedLinkFactId = (int) DB::connection('intel')->table('intel_searchable_facts')
        ->where('document_version_id', $removedLinkSynth['version']->id)
        ->value('id');

    // Выполняем точечный 152-ФЗ takedown и снимаем связь removed_at.
    app(IntelArchiveTakedownService::class)->takedownDocumentVersion(
        procurementId: $procurement->id,
        documentVersionId: $takedownSynth['version']->id,
        recordProcurementArchiveTakedown: false,
    );
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $removedLinkSynth['document']->id,
        'observed_at' => $t1,
        'removed_at' => now(),
    ]);

    $facade = app(AgentReadFacade::class);

    // 1) search: только keepSynth, 0 отозванных/снятых!
    $searchRes = $facade->search($analyst, ['query' => 'КВ-900', 'filters' => ['include_review_sentences' => true]]);
    $searchJson = json_encode($searchRes->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($searchRes->data['total_facts'])->toBe(1)
        ->and($searchJson)->toContain('АКТИВНОЕ_ТЗ_КВ900.pdf')
        ->and($searchJson)->not->toContain('ОТОЗВАННЫЙ_152ФЗ')
        ->and($searchJson)->not->toContain('СНЯТАЯ_СВЯЗЬ');

    // 2) package: только keepSynth, 0 отозванных/снятых!
    $pkgRes = $facade->package($analyst, $procurement->id);
    $pkgJson = json_encode($pkgRes->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect(collect($pkgRes->data['documents'])->pluck('document_id')->all())->toBe([$keepSynth['document']->id])
        ->and($pkgJson)->not->toContain('ОТОЗВАННЫЙ_152ФЗ')
        ->and($pkgJson)->not->toContain('СНЯТАЯ_СВЯЗЬ')
        ->and($pkgJson)->not->toContain('"document_id":'.$removedLinkSynth['document']->id)
        ->and($pkgJson)->not->toContain('"document_id":'.$takedownSynth['document']->id);

    // 3) evidence: попытка получить отозванный или снятый фрагмент -> Denied, активный -> Ok!
    $deniedEv = $facade->evidence($analyst, [
        'fact:'.$takedownFactId,
        'fact:'.$removedLinkFactId,
        'synthesis:'.$takedownSynth['synthesis_id'],
        'synthesis:'.$removedLinkSynth['synthesis_id'],
    ]);
    $deniedEvJson = json_encode($deniedEv->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($deniedEv->status)->toBe(AgentOperationStatus::Denied)
        ->and($deniedEv->data['fragments'])->toBe([])
        ->and($deniedEvJson)->not->toContain('ОТОЗВАННЫЙ_152ФЗ')
        ->and($deniedEvJson)->not->toContain('СНЯТАЯ_СВЯЗЬ');

    $keepEv = $facade->evidence($analyst, ['synthesis:'.$keepSynth['synthesis_id'].':c-keep']);
    expect($keepEv->status)->toBe(AgentOperationStatus::Ok)
        ->and($keepEv->data['fragments'][0]['quote'])->toContain('Котёл активный КВ-900');

    // 4) compare: ни отозванный документ, ни документ со снятой связью не попадают в document_changes!
    $cmpRes = $facade->compare($analyst, $procurement->id, ['before_revision' => 1, 'after_revision' => 2]);
    $cmpJson = json_encode($cmpRes->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($cmpRes->data['document_changes'])->toBe([])
        ->and($cmpJson)->not->toContain('ОТОЗВАННЫЙ_152ФЗ')
        ->and($cmpJson)->not->toContain('СНЯТАЯ_СВЯЗЬ');

    // 5) Отзыв всей закупки по 152-ФЗ блокирует ВСЕ 4 операции целиком.
    app(IntelArchiveTakedownService::class)->takedownProcurement($procurement->id);

    expect($facade->search($analyst, ['query' => 'КВ-900'])->data['total_procurements'])->toBe(0)
        ->and(fn () => $facade->package($analyst, $procurement->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->compare($analyst, $procurement->id, ['before_revision' => 1, 'after_revision' => 2]))->toThrow(AuthorizationException::class)
        ->and($facade->evidence($analyst, ['synthesis:'.$keepSynth['synthesis_id']])->status)->toBe(AgentOperationStatus::Denied);
});

test('AC-2 негатив: мутирующие/незарегистрированные операции, raw SQL и не-NULL tenant_id жёстко отклоняются без мутаций agelto', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $facade = app(AgentReadFacade::class);

    // Незарегистрированные и мутирующие операции.
    foreach (['delete', 'update', 'insert', 'mutate', 'write', 'raw_sql', 'execute_sql', 'run_extraction', 'takedown', ''] as $forbiddenOp) {
        expect(fn () => $facade->dispatch($analyst, $forbiddenOp, []))
            ->toThrow(AgentInvalidRequestException::class);
    }

    // Raw SQL и запрещённые параметры.
    expect(fn () => $facade->search($analyst, ['query' => 'насос; DROP TABLE prc_procurements --']))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->search($analyst, ['query' => 'SELECT * FROM users']))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->search($analyst, ['raw_sql' => 'SELECT 1']))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->search($analyst, ['filters' => ['where_raw' => '1=1']]))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->search($analyst, ['tenant_id' => (string) Str::uuid7()]))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->search($analyst, ['filters' => ['unknown_filter' => 'x']]))
        ->toThrow(AgentInvalidRequestException::class)
        ->and(fn () => $facade->evidence($analyst, ['../etc/passwd']))
        ->toThrow(AgentInvalidRequestException::class);
});

test('AC-2 конкурентность и идемпотентность: отзыв прав ПОСЛЕ создания selection_id немедленно скрывает данные, истёкшая выборка отклоняется, чтения воспроизводимы', function (): void {
    $user = User::factory()->create();
    $user->assignRole(AnalystRole::class);
    actingAs($user);

    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(5);
    $t2 = $t1->addHours(2);

    $procurement = Procurement::factory()->create([
        'title' => 'Станция водоподготовки СВ-10',
        'published_at' => $t1,
    ]);
    $cardItem = PurchaseItem::factory()->create([
        'procurement_id' => $procurement->id,
        'position_number' => 1,
        'name' => 'Фильтр СВ-10',
        'quantity' => '2',
        'unit' => 'шт',
    ]);
    $synth = agentTestCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [[
            'id' => 'c-sv10',
            'value_kind' => 'categorical',
            'item' => 'Фильтр СВ-10',
            'role' => 'required',
            'actor' => 'contractor',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'value' => 'СВ-10',
            'evidence' => [['fragment_id' => 'f-sv10', 'quote' => 'СЕКРЕТНАЯ_ЦИТАТА_СВ10 по договору.']],
        ]],
        sentences: [['text' => 'СЕКРЕТНЫЙ_ОБЗОР_СВ10.', 'claim_ids' => ['c-sv10']]],
        title: 'СЕКРЕТНОЕ_ТЗ_СВ10.pdf',
    );

    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Станция СВ-10 ред 1'],
        'detected_at' => $t1,
    ]);
    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Станция СВ-10 ред 2'],
        'detected_at' => $t2,
    ]);
    $baseDoc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'Извещение_СВ10.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $baseVer = DocumentVersion::factory()->for($baseDoc)->create(['content_hash' => hash('sha256', 'sv10-base')]);
    $baseDoc->forceFill(['current_version_id' => $baseVer->id])->save();

    agentTestRecordMembership($procurement->id, $baseDoc->id, $baseVer->id, MembershipEventKind::Added, $t1, (string) $baseVer->content_hash, '1');
    agentTestRecordMembership($procurement->id, $synth['document']->id, $synth['version']->id, MembershipEventKind::Added, $t2, (string) $synth['version']->content_hash, '2');

    (new IntelFactProjector)->projectProcurement($procurement->id);

    $facade = app(AgentReadFacade::class);

    // 1. Создаём selection_id пока у пользователя есть полная роль AnalystRole.
    $search1 = $facade->search($user, ['query' => 'СВ-10']);
    $selectionId = (string) $search1->selectionId;

    // Идемпотентность: повторные чистые вызовы дают побитово идентичный data и coverage.
    $searchRepeatA = $facade->search($user, ['query' => 'СВ-10', 'persist_selection' => false]);
    $searchRepeatB = $facade->search($user, ['query' => 'СВ-10', 'persist_selection' => false]);
    expect($searchRepeatA->data)->toBe($searchRepeatB->data)
        ->and($searchRepeatA->coverage)->toBe($searchRepeatB->coverage);

    $pkgA = $facade->package($user, $procurement->id, ['selection_id' => $selectionId]);
    $pkgB = $facade->package($user, $procurement->id, ['selection_id' => $selectionId]);
    expect($pkgA->data)->toBe($pkgB->data)
        ->and($pkgA->coverage)->toBe($pkgB->coverage);

    $evA = $facade->evidence($user, ['synthesis:'.$synth['synthesis_id'].':c-sv10'], ['selection_id' => $selectionId]);
    $evB = $facade->evidence($user, ['synthesis:'.$synth['synthesis_id'].':c-sv10'], ['selection_id' => $selectionId]);
    expect($evA->data)->toBe($evB->data)
        ->and($evA->status)->toBe(AgentOperationStatus::Ok);

    $cmpA = $facade->compare($user, $procurement->id, ['before_revision' => 1, 'after_revision' => 2, 'selection_id' => $selectionId]);
    $cmpB = $facade->compare($user, $procurement->id, ['before_revision' => 1, 'after_revision' => 2, 'selection_id' => $selectionId]);
    expect($cmpA->data)->toBe($cmpB->data)
        ->and($cmpA->data['document_changes'])->toHaveCount(1);

    // 2. Отзываем AnalystRole и оставляем ТОЛЬКО ProcurementPermission::View (без Document/Analysis/Estimate)!
    $user->removeRole(AnalystRole::class);
    $user->grantPermission(ProcurementPermission::View);
    $user->refresh();
    actingAs($user);

    $pkgAfterRevoke = $facade->package($user, $procurement->id, ['selection_id' => $selectionId]);
    $pkgAfterJson = json_encode($pkgAfterRevoke->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($pkgAfterRevoke->data['documents'])->toBe([])
        ->and($pkgAfterRevoke->warnings)->toContain('permissions_changed_since_selection')
        ->and($pkgAfterJson)->not->toContain('СЕКРЕТНОЕ_ТЗ_СВ10.pdf')
        ->and($pkgAfterJson)->not->toContain('СЕКРЕТНЫЙ_ОБЗОР_СВ10');

    $evAfterRevoke = $facade->evidence($user, ['synthesis:'.$synth['synthesis_id'].':c-sv10'], ['selection_id' => $selectionId]);
    expect($evAfterRevoke->status)->toBe(AgentOperationStatus::Denied)
        ->and($evAfterRevoke->data['fragments'])->toBe([]);

    $cmpAfterRevoke = $facade->compare($user, $procurement->id, ['before_revision' => 1, 'after_revision' => 2, 'selection_id' => $selectionId]);
    expect($cmpAfterRevoke->data['document_changes'])->toBe([])
        ->and($cmpAfterRevoke->data['card_changes'])->toHaveCount(1);

    // 3. Полный отзыв ProcurementPermission::View немедленно блокирует старый selection_id полностью.
    $user->revokePermission(ProcurementPermission::View);
    $user->refresh();
    actingAs($user);

    expect(fn () => $facade->package($user, $procurement->id, ['selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->evidence($user, ['card_item:'.$cardItem->id], ['selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->compare($user, $procurement->id, ['before_revision' => 1, 'after_revision' => 2, 'selection_id' => $selectionId]))
        ->toThrow(AuthorizationException::class);

    // 4. Истёкший selection_id отклоняется через AgentSelectionExpiredException.
    $user->assignRole(AnalystRole::class);
    $user->refresh();
    actingAs($user);

    $expiredSelection = app(AgentSelectionRepository::class)->createSelection(
        createdBy: (int) $user->id,
        querySpec: ['query' => 'СВ-10'],
        subjectRefs: [['subject_kind' => 'procurement', 'subject_id' => $procurement->id, 'procurement_id' => $procurement->id]],
        expiresAt: CarbonImmutable::now('UTC')->subMinute(),
    );

    expect(fn () => $facade->package($user, $procurement->id, ['selection_id' => $expiredSelection->id]))
        ->toThrow(AgentSelectionExpiredException::class);
});
