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
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\PurchaseItem;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\SavedSearch\SavedSearchRecord;
use App\Repositories\Procurement\Intelligence\SavedSearch\SavedSearchRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\SavedSearch\SavedSearchChangePolicy;
use App\Services\Procurement\Intelligence\SavedSearch\SavedSearchExecutionStatus;
use App\Services\Procurement\Intelligence\SavedSearch\SavedSearchRetractionReason;
use App\Services\Procurement\Intelligence\SavedSearch\SavedSearchService;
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

uses(RefreshesIntelDatabase::class);

/**
 * Создаёт документ, версию, активный синтез в `agelto_intel` и квитанцию `intel-pointer/1` в `prc_ai_analyses`.
 *
 * @param  list<array<string, mixed>>  $claims
 * @param  list<array<string, mixed>>  $sentences
 * @return array{document: Document, version: DocumentVersion, analysis: Analysis, synthesis_id: string, epoch_month: string}
 */
function savedSearchCreateTechSpecSynthesis(
    Procurement $procurement,
    array $claims,
    array $sentences = [],
    string $title = 'Техническое задание.pdf',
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

    $version = DocumentVersion::factory()->for($document)->create([
        'filename' => $title,
        'content_hash' => hash('sha256', 'saved-search-doc-'.$document->id.'-'.Str::uuid7()),
    ]);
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
    $runId = ProcessUuid::derived('saved-search-run-'.$version->id.'-'.Str::uuid7());
    $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of('saved-search-content-'.$version->id),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('saved-search-recipe-'.$version->id),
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

test('AC-1 и откат: intel_saved_searches соблюдает CHECK(tenant_id IS NULL), индекс (owner_user_id, created_at DESC) и чистый down()', function (): void {
    $intel = DB::connection('intel');
    $pgsql = DB::connection('pgsql');

    // Таблица существует только в agelto_intel и отсутствует в agelto.
    $pgTable = $pgsql->selectOne("SELECT to_regclass('public.intel_saved_searches') AS t");
    $intelTable = $intel->selectOne("SELECT to_regclass('public.intel_saved_searches') AS t");
    expect(is_object($pgTable) ? ($pgTable->t ?? null) : '__missing__')->toBeNull()
        ->and(is_object($intelTable) ? ($intelTable->t ?? null) : null)->toBe('intel_saved_searches');

    // Индекс (owner_user_id, created_at DESC) присутствует.
    $indexDef = $intel->selectOne(
        "SELECT indexdef FROM pg_indexes WHERE tablename = 'intel_saved_searches' AND indexname = 'intel_saved_searches_owner_user_id_created_at_idx'"
    );
    expect($indexDef)->toBeObject();
    $indexSql = is_object($indexDef) && is_string($indexDef->indexdef ?? null) ? $indexDef->indexdef : '';
    expect($indexSql)->toContain('owner_user_id')
        ->and($indexSql)->toContain('created_at DESC');

    // DB CHECK (tenant_id IS NULL) физически отклоняет ненулевой UUID tenant_id (23514).
    try {
        $intel->table('intel_saved_searches')->insert([
            'id' => (string) Str::uuid7(),
            'owner_user_id' => 101,
            'tenant_id' => (string) Str::uuid7(),
            'title' => 'Запрещённый тенант',
            'query_spec' => json_encode(['query' => 'насос'], JSON_THROW_ON_ERROR),
            'last_snapshot_refs' => json_encode([], JSON_THROW_ON_ERROR),
            'retracted_count' => 0,
        ]);
        throw new RuntimeException('Expected CHECK (tenant_id IS NULL) violation.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }

    // DB CHECK (retracted_count >= 0) отклоняет отрицательные значения (23514).
    try {
        $intel->table('intel_saved_searches')->insert([
            'id' => (string) Str::uuid7(),
            'owner_user_id' => 101,
            'tenant_id' => null,
            'title' => 'Отрицательный счётчик',
            'query_spec' => json_encode(['query' => 'насос'], JSON_THROW_ON_ERROR),
            'last_snapshot_refs' => json_encode([], JSON_THROW_ON_ERROR),
            'retracted_count' => -1,
        ]);
        throw new RuntimeException('Expected CHECK (retracted_count >= 0) violation.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }

    // Откат миграции 06.2 чисто удаляет intel_saved_searches без затрагивания других таблиц.
    $migration = '2026_12_21_000006_create_intel_saved_searches_table';
    $steps = $intel->table('migrations')->where('migration', '>=', $migration)->orderBy('migration')->pluck('migration');
    expect($steps->first())->toBe($migration);

    expect(Artisan::call('migrate:rollback', [
        '--database' => 'intel',
        '--path' => "database/migrations/intel/{$migration}.php",
        '--step' => $steps->count(),
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    expect($intel->getSchemaBuilder()->hasTable('intel_document_ir'))->toBeTrue();
    $savedAfterRollback = $intel->selectOne("SELECT to_regclass('public.intel_saved_searches') AS t");
    $calcsAfterRollback = $intel->selectOne("SELECT to_regclass('public.intel_agent_calculations') AS t");
    $selectionsAfterRollback = $intel->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t");
    $factsAfterRollback = $intel->selectOne("SELECT to_regclass('public.intel_searchable_facts') AS t");
    expect(is_object($savedAfterRollback) ? ($savedAfterRollback->t ?? null) : '__missing__')->toBeNull()
        ->and(is_object($calcsAfterRollback) ? ($calcsAfterRollback->t ?? null) : null)->toBe('intel_agent_calculations')
        ->and(is_object($selectionsAfterRollback) ? ($selectionsAfterRollback->t ?? null) : null)->toBe('intel_agent_selections')
        ->and(is_object($factsAfterRollback) ? ($factsAfterRollback->t ?? null) : null)->toBe('intel_searchable_facts');

    // Повторное накатывание полностью восстанавливает таблицу.
    expect(Artisan::call('migrate', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    $savedAfterRemigrate = $intel->selectOne("SELECT to_regclass('public.intel_saved_searches') AS t");
    expect(is_object($savedAfterRemigrate) ? ($savedAfterRemigrate->t ?? null) : null)->toBe('intel_saved_searches');
});

test('AC-1 и негатив: сохранённый поиск доступен только владельцу, чужой пользователь получает жёсткий отказ с 0 утечкой', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole(AnalystRole::class);

    $otherAdmin = User::factory()->create();
    $otherAdmin->assignRole(SuperAdminRole::class);

    $noAccessUser = User::factory()->create();

    app(IntelTaxonomyRepository::class)->upsertTerm(
        slug: 'pumps-centrifugal',
        kind: TaxonomyAxisCode::Equipment,
        label: 'Насосы центробежные',
        aliases: ['центробежный насос'],
    );

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка насоса КМ-80 с секретным титулом',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    savedSearchCreateTechSpecSynthesis(
        procurement: $procurement,
        claims: [
            [
                'id' => 'c-km80',
                'value_kind' => 'numeric_range',
                'item' => 'Насос центробежный КМ-80',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'parameter_code' => 'flow',
                'min_value' => '45',
                'unit' => 'м3/ч',
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Подрядчик поставляет насос КМ-80 с подачей от 45 м3/ч.'],
                ],
            ],
        ],
        title: 'Секретное_ТЗ_КМ80.pdf',
    );
    app(IntelFactProjector::class)->projectProcurement($procurement->id);

    $service = app(SavedSearchService::class);
    $repo = app(SavedSearchRepository::class);

    // Пользователь без прав не может сохранить поиск.
    expect(fn () => $service->save($noAccessUser, 'Нет прав', ['query' => 'насос']))
        ->toThrow(AuthorizationException::class);

    // Запрещён ненулевой tenant_id и raw SQL.
    expect(fn () => $service->save($owner, 'Чужой тенант', ['query' => 'насос', 'tenant_id' => (string) Str::uuid7()]))
        ->toThrow(AgentInvalidRequestException::class);
    expect(fn () => $service->save($owner, 'SQL инъекция', ['query' => 'SELECT * FROM users']))
        ->toThrow(AgentInvalidRequestException::class);

    // Владелец сохраняет поиск: фиксируются dictionary_version, change_policy, visibility_version, без заголовков в snapshot_refs.
    $saved = $service->save(
        actor: $owner,
        title: 'Контроль насосов КМ-80',
        querySpecInput: [
            'query' => 'КМ-80',
            'mode' => 'requirements',
            'filters' => ['actors' => ['contractor']],
        ],
        changePolicy: SavedSearchChangePolicy::NotifyOnChange,
    );

    expect($saved->status)->toBe(SavedSearchExecutionStatus::Ok)
        ->and($saved->totalProcurements)->toBe(1)
        ->and($saved->savedSearch->ownerUserId)->toBe($owner->id)
        ->and($saved->savedSearch->dictionaryVersion())->toStartWith('taxonomy-v1:')
        ->and($saved->savedSearch->changePolicy())->toBe('notify_on_change')
        ->and($saved->savedSearch->visibilityVersion())->not->toBeNull();

    // В last_snapshot_refs в БД нет заголовков, имён файлов и цитат.
    $rawSnapshotJson = json_encode($saved->savedSearch->lastSnapshotRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($rawSnapshotJson)->not->toContain('секретным титулом')
        ->and($rawSnapshotJson)->not->toContain('Секретное_ТЗ_КМ80.pdf')
        ->and($rawSnapshotJson)->not->toContain('подачей от 45');

    // Чужой пользователь (даже SuperAdmin) получает жёсткий отказ на findOwned / reopen / delete — 0 утечек.
    expect($repo->findOwned($saved->savedSearch->id, $otherAdmin->id))->toBeNull()
        ->and($repo->deleteOwned($saved->savedSearch->id, $otherAdmin->id))->toBeFalse();

    expect(fn () => $service->findOwned($otherAdmin, $saved->savedSearch->id))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->reopen($otherAdmin, $saved->savedSearch->id))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->delete($otherAdmin, $saved->savedSearch->id))
        ->toThrow(AuthorizationException::class);

    // Запись владельца не пострадала и может быть удалена только самим владельцем.
    expect($service->findOwned($owner, $saved->savedSearch->id)->id)->toBe($saved->savedSearch->id);
    $service->delete($owner, $saved->savedSearch->id);
    expect($repo->findOwned($saved->savedSearch->id, $owner->id))->toBeNull();
});

test('AC-2 и негатив (AzGuard): removeRole и отзыв DocumentPermission::View немедленно скрывают сущности, заголовки и фиксируют retraction', function (): void {
    // --- Сценарий 1: полный отзыв роли (removeRole / потеря ProcurementPermission::View) ---
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procA = Procurement::factory()->create([
        'title' => 'Секретная закупка Насос-Альфа-900',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procB = Procurement::factory()->create([
        'title' => 'Секретная закупка Насос-Бета-900',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    savedSearchCreateTechSpecSynthesis(
        procurement: $procA,
        claims: [
            [
                'id' => 'c-alpha',
                'value_kind' => 'categorical',
                'item' => 'Насос Альфа-900',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Альфа-900',
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Секретный фрагмент ТЗ Альфа-900 для насосной станции.'],
                ],
            ],
        ],
        title: 'Секретное_ТЗ_Альфа900.pdf',
    );
    PurchaseItem::factory()->create([
        'procurement_id' => $procB->id,
        'position_number' => 1,
        'name' => 'Насос Бета-900 промышленный',
        'quantity' => '3',
        'unit' => 'шт',
    ]);

    app(IntelFactProjector::class)->projectProcurement($procA->id);
    app(IntelFactProjector::class)->projectProcurement($procB->id);

    $service = app(SavedSearchService::class);
    $savedAll = $service->save($analyst, 'Насосы 900', ['query' => 'Насос']);
    expect($savedAll->totalProcurements)->toBe(2)
        ->and($savedAll->savedSearch->retractedCount)->toBe(0);

    // Снимаем AnalystRole -> пользователь теряет все права AzGuard.
    $analyst->removeRole(AnalystRole::class);

    $reopenedAfterRemoveRole = $service->reopen($analyst, $savedAll->savedSearch->id);
    $payloadAfterRemoveRole = json_encode($reopenedAfterRemoveRole->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($reopenedAfterRemoveRole->status)->toBe(SavedSearchExecutionStatus::Retracted)
        ->and($reopenedAfterRemoveRole->cards)->toBe([])
        ->and($reopenedAfterRemoveRole->totalProcurements)->toBe(0)
        ->and($reopenedAfterRemoveRole->retraction->newlyRetractedCount)->toBe(2)
        ->and($reopenedAfterRemoveRole->retraction->totalRetractedCount)->toBe(2)
        ->and($reopenedAfterRemoveRole->retraction->reasons)->toBe([SavedSearchRetractionReason::PermissionRevoked])
        ->and($reopenedAfterRemoveRole->retraction->permissionsChanged)->toBeTrue()
        ->and($reopenedAfterRemoveRole->savedSearch->retractedCount)->toBe(2)
        ->and($reopenedAfterRemoveRole->savedSearch->lastSnapshotRefs)->toBe([])
        ->and($reopenedAfterRemoveRole->notifications)->not->toBeEmpty()
        ->and($reopenedAfterRemoveRole->notifications[0]['channel'])->toBe('product_inbox')
        // 0 утечек заголовков закупок, имён документов и фрагментов!
        ->and($payloadAfterRemoveRole)->not->toContain('Насос-Альфа-900')
        ->and($payloadAfterRemoveRole)->not->toContain('Насос-Бета-900')
        ->and($payloadAfterRemoveRole)->not->toContain('Секретное_ТЗ_Альфа900.pdf')
        ->and($payloadAfterRemoveRole)->not->toContain('Секретный фрагмент ТЗ');

    // --- Сценарий 2: частичный отзыв DocumentPermission::View при сохранении ProcurementPermission::View + EstimatePermission::View ---
    $granularUser = User::factory()->create();
    $granularUser->grantPermission(ProcurementPermission::View);
    $granularUser->grantPermission(DocumentPermission::View);
    $granularUser->grantPermission(AnalysisPermission::View);
    $granularUser->grantPermission(EstimatePermission::View);

    $procTechSpec = Procurement::factory()->create([
        'title' => 'Закупка только с ТЗ Турбина-77',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procEstimate = Procurement::factory()->create([
        'title' => 'Закупка со сметой Турбина-77',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    savedSearchCreateTechSpecSynthesis(
        procurement: $procTechSpec,
        claims: [
            [
                'id' => 'c-turb77',
                'value_kind' => 'categorical',
                'item' => 'Турбина-77',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Турбина-77',
                'evidence' => [
                    ['fragment_id' => 'p1', 'quote' => 'Закрытая цитата Турбина-77 из ТЗ.'],
                ],
            ],
        ],
        title: 'Закрытое_ТЗ_Турбина77.pdf',
    );

    $estDoc = Document::factory()->create([
        'platform_id' => $procEstimate->platform_id,
        'procurement_id' => $procEstimate->id,
        'title' => 'Закрытая_Смета_Турбина77.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $estVer = DocumentVersion::factory()->for($estDoc)->create(['filename' => 'Закрытая_Смета_Турбина77.xlsx']);
    $estDoc->forceFill(['current_version_id' => $estVer->id])->save();
    $estimate = Estimate::factory()->create([
        'procurement_id' => $procEstimate->id,
        'platform_id' => $procEstimate->platform_id,
        'document_version_id' => $estVer->id,
        'ordinal' => 1,
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'row_index' => 1,
        'name' => 'Поставка агрегата Турбина-77',
        'unit' => 'шт',
        'quantity' => 2,
    ]);

    app(IntelFactProjector::class)->projectProcurement($procTechSpec->id);
    app(IntelFactProjector::class)->projectProcurement($procEstimate->id);

    $savedPartial = $service->save($granularUser, 'Турбина-77', ['query' => 'Турбина-77']);
    expect($savedPartial->totalProcurements)->toBe(2);

    // Отзываем ТОЛЬКО DocumentPermission::View (Procurement + Estimate остаются).
    $granularUser->revokePermission(DocumentPermission::View);

    $reopenedNoDocs = $service->reopen($granularUser, $savedPartial->savedSearch->id);
    $payloadNoDocs = json_encode($reopenedNoDocs->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    $estimateMatches = $reopenedNoDocs->cards[0]['matches'] ?? null;
    $firstEstimateMatch = is_array($estimateMatches) && is_array($estimateMatches[0] ?? null) ? $estimateMatches[0] : null;

    expect($reopenedNoDocs->status)->toBe(SavedSearchExecutionStatus::Retracted)
        ->and($reopenedNoDocs->totalProcurements)->toBe(1)
        ->and($reopenedNoDocs->cards)->toHaveCount(1)
        ->and($reopenedNoDocs->cards[0]['procurement_id'])->toBe($procEstimate->id)
        ->and($firstEstimateMatch)->not->toBeNull()
        ->and($firstEstimateMatch['document_title'] ?? null)->toBeNull()
        ->and($firstEstimateMatch['document_version_id'] ?? null)->toBeNull()
        ->and($reopenedNoDocs->retraction->newlyRetractedCount)->toBe(2)
        ->and($reopenedNoDocs->retraction->reasons)->toBe([SavedSearchRetractionReason::PermissionRevoked])
        ->and($reopenedNoDocs->savedSearch->retractedCount)->toBe(2)
        // Ни заголовка скрытой закупки ТЗ, ни имён обоих документов, ни закрытой цитаты нет в выдаче!
        ->and($payloadNoDocs)->not->toContain('Закупка только с ТЗ Турбина-77')
        ->and($payloadNoDocs)->not->toContain('Закрытое_ТЗ_Турбина77.pdf')
        ->and($payloadNoDocs)->not->toContain('Закрытая_Смета_Турбина77.xlsx')
        ->and($payloadNoDocs)->not->toContain('Закрытая цитата Турбина-77');
});

test('AC-2 и негатив (152-ФЗ takedown и removed_at): отозванные и снятые сущности исчезают немедленно с фиксацией retraction и 0 утечек', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procTakedown = Procurement::factory()->create([
        'title' => 'Персональная закупка Компрессор-ПДн-152',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procDocRemoved = Procurement::factory()->create([
        'title' => 'Закупка с удалённым документом Компрессор-Р1',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procLinkRemoved = Procurement::factory()->create([
        'title' => 'Закупка со снятой связью Компрессор-Р2',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procActive = Procurement::factory()->create([
        'title' => 'Действующая закупка Компрессор-Актив',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    savedSearchCreateTechSpecSynthesis(
        procurement: $procTakedown,
        claims: [
            [
                'id' => 'c-td',
                'value_kind' => 'categorical',
                'item' => 'Компрессор-ПДн-152',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'ПДн-152',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Скрытая цитата ПДн-152 для отзыва.']],
            ],
        ],
        title: 'Секретный_Файл_152ФЗ.pdf',
    );
    $removedDocSynth = savedSearchCreateTechSpecSynthesis(
        procurement: $procDocRemoved,
        claims: [
            [
                'id' => 'c-r1',
                'value_kind' => 'categorical',
                'item' => 'Компрессор-Р1',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Р1',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Скрытая цитата удалённого документа Р1.']],
            ],
        ],
        title: 'Удалённый_Документ_Р1.pdf',
    );
    $removedLinkSynth = savedSearchCreateTechSpecSynthesis(
        procurement: $procLinkRemoved,
        claims: [
            [
                'id' => 'c-r2',
                'value_kind' => 'categorical',
                'item' => 'Компрессор-Р2',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Р2',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Скрытая цитата снятой связи Р2.']],
            ],
        ],
        title: 'Снятая_Связь_Р2.pdf',
    );
    savedSearchCreateTechSpecSynthesis(
        procurement: $procActive,
        claims: [
            [
                'id' => 'c-act',
                'value_kind' => 'categorical',
                'item' => 'Компрессор-Актив',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Актив',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Действующее требование по компрессору Актив.']],
            ],
        ],
        title: 'Активное_ТЗ.pdf',
    );

    // Фиксируем активную связь prc_procurement_documents для третьего документа.
    DB::connection('pgsql')->table('prc_procurement_documents')->insert([
        'procurement_id' => $procLinkRemoved->id,
        'document_id' => $removedLinkSynth['document']->id,
        'observed_at' => now(),
        'removed_at' => null,
    ]);

    $projector = app(IntelFactProjector::class);
    $projector->projectProcurement($procTakedown->id);
    $projector->projectProcurement($procDocRemoved->id);
    $projector->projectProcurement($procLinkRemoved->id);
    $projector->projectProcurement($procActive->id);

    $service = app(SavedSearchService::class);
    $saved = $service->save($analyst, 'Мониторинг компрессоров', ['query' => 'Компрессор']);
    expect($saved->totalProcurements)->toBe(4);

    // 1) Неотвратимый 152-ФЗ takedown для первой закупки.
    app(IntelArchiveTakedownService::class)->takedownProcurement($procTakedown->id);

    // 2) prc_documents.removed_at для второй закупки (БЕЗ переиндексации витрины!).
    $removedDocSynth['document']->forceFill(['removed_at' => now()])->save();

    // 3) prc_procurement_documents.removed_at для третьей закупки (БЕЗ переиндексации витрины!).
    DB::connection('pgsql')->table('prc_procurement_documents')
        ->where('procurement_id', $procLinkRemoved->id)
        ->where('document_id', $removedLinkSynth['document']->id)
        ->update(['removed_at' => now()]);

    $reopened = $service->reopen($analyst, $saved->savedSearch->id);
    $payload = json_encode($reopened->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($reopened->status)->toBe(SavedSearchExecutionStatus::Retracted)
        ->and($reopened->totalProcurements)->toBe(1)
        ->and($reopened->cards)->toHaveCount(1)
        ->and($reopened->cards[0]['procurement_id'])->toBe($procActive->id)
        ->and($reopened->retraction->newlyRetractedCount)->toBe(3)
        ->and($reopened->retraction->totalRetractedCount)->toBe(3)
        ->and($reopened->retraction->countsByReason)->toBe([
            SavedSearchRetractionReason::SourceRemoved->value => 2,
            SavedSearchRetractionReason::LegalTakedown->value => 1,
        ])
        ->and($reopened->savedSearch->retractedCount)->toBe(3)
        ->and($reopened->savedSearch->snapshotProcurementIds())->toBe([$procActive->id])
        // 0 утечек скрытых заголовков, имён документов и цитат!
        ->and($payload)->not->toContain('Компрессор-ПДн-152')
        ->and($payload)->not->toContain('Секретный_Файл_152ФЗ.pdf')
        ->and($payload)->not->toContain('Скрытая цитата ПДн-152')
        ->and($payload)->not->toContain('Компрессор-Р1')
        ->and($payload)->not->toContain('Удалённый_Документ_Р1.pdf')
        ->and($payload)->not->toContain('Скрытая цитата удалённого документа Р1')
        ->and($payload)->not->toContain('Компрессор-Р2')
        ->and($payload)->not->toContain('Снятая_Связь_Р2.pdf')
        ->and($payload)->not->toContain('Скрытая цитата снятой связи Р2');
});

test('различение снятия требования (requirement_removed) от retraction + статусы appeared/changed/needs_review', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procRequirement = Procurement::factory()->create([
        'title' => 'Закупка с изменяемым требованием Вентилятор-500',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    $initialSynth = savedSearchCreateTechSpecSynthesis(
        procurement: $procRequirement,
        claims: [
            [
                'id' => 'c-fan-v1',
                'value_kind' => 'categorical',
                'item' => 'Вентилятор-500',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Вентилятор-500',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Требуется Вентилятор-500.']],
            ],
        ],
        title: 'ТЗ_Вентилятор_v1.pdf',
    );
    app(IntelFactProjector::class)->projectProcurement($procRequirement->id);

    $service = app(SavedSearchService::class);
    $saved = $service->save($analyst, 'Вентиляторы', [
        'query' => 'Вентилятор-500',
        'mode' => 'requirements',
    ]);
    expect($saved->totalProcurements)->toBe(1);

    // Закупка остаётся доступной, документ обновляется до v2 без требования (снятие требования, НЕ отзыв прав и НЕ removed_at).
    savedSearchCreateTechSpecSynthesis(
        procurement: $procRequirement,
        claims: [
            [
                'id' => 'c-fan-v2',
                'value_kind' => 'categorical',
                'item' => 'Решётка вентиляционная',
                'role' => 'context',
                'actor' => 'customer',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Решётка',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Только контекстное упоминание решётки.']],
            ],
        ],
        title: 'ТЗ_Вентилятор_v2.pdf',
        existingDocument: $initialSynth['document'],
    );
    app(IntelFactProjector::class)->projectProcurement($procRequirement->id);

    // Появляется новая закупка с тем же запросом.
    $procNew = Procurement::factory()->create([
        'title' => 'Новая закупка Вентилятор-500',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    savedSearchCreateTechSpecSynthesis(
        procurement: $procNew,
        claims: [
            [
                'id' => 'c-fan-new',
                'value_kind' => 'categorical',
                'item' => 'Вентилятор-500',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'conditional',
                'provenance_tier' => 'text',
                'value' => 'Вентилятор-500',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Вентилятор-500 при согласовании с заказчиком.']],
            ],
        ],
        title: 'ТЗ_Новый_Вентилятор.pdf',
    );
    app(IntelFactProjector::class)->projectProcurement($procNew->id);

    $reopened = $service->reopen($analyst, $saved->savedSearch->id);

    expect($reopened->status)->toBe(SavedSearchExecutionStatus::Ok)
        ->and($reopened->retraction->newlyRetractedCount)->toBe(0)
        ->and($reopened->retraction->totalRetractedCount)->toBe(0)
        ->and($reopened->diff->excluded)->toBe([
            ['procurement_id' => $procRequirement->id, 'reason' => 'requirement_removed'],
        ])
        ->and($reopened->diff->appeared)->toBe([$procNew->id])
        ->and($reopened->diff->needsReview)->toBe([$procNew->id])
        ->and($reopened->savedSearch->retractedCount)->toBe(0);
});

test('идемпотентность и конкурентность: повторный reopen() при неизменных данных побитово идентичен, а повторное открытие после takedown не дублирует retracted_count', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);

    $procKeep = Procurement::factory()->create([
        'title' => 'Стабильная закупка Генератор-300',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);
    $procDrop = Procurement::factory()->create([
        'title' => 'Отзываемая закупка Генератор-300',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    savedSearchCreateTechSpecSynthesis(
        procurement: $procKeep,
        claims: [
            [
                'id' => 'c-gen-keep',
                'value_kind' => 'categorical',
                'item' => 'Генератор-300',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Генератор-300',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Поставка Генератор-300.']],
            ],
        ],
    );
    savedSearchCreateTechSpecSynthesis(
        procurement: $procDrop,
        claims: [
            [
                'id' => 'c-gen-drop',
                'value_kind' => 'categorical',
                'item' => 'Генератор-300',
                'role' => 'required',
                'actor' => 'contractor',
                'polarity' => 'affirmed',
                'provenance_tier' => 'text',
                'value' => 'Генератор-300',
                'evidence' => [['fragment_id' => 'p1', 'quote' => 'Скрытая поставка Генератор-300.']],
            ],
        ],
    );

    app(IntelFactProjector::class)->projectProcurement($procKeep->id);
    app(IntelFactProjector::class)->projectProcurement($procDrop->id);

    $service = app(SavedSearchService::class);
    $saved = $service->save($analyst, 'Генератор-300', ['query' => 'Генератор-300']);

    // 1. Повторный reopen() при неизменных правах и данных даёт побитово идентичную выдачу.
    $reopenStable1 = $service->reopen($analyst, $saved->savedSearch->id);
    $reopenStable2 = $service->reopen($analyst, $saved->savedSearch->id);

    $jsonStable1 = json_encode($reopenStable1->toDeterministicArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $jsonStable2 = json_encode($reopenStable2->toDeterministicArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($jsonStable1)->toBe($jsonStable2)
        ->and($reopenStable1->savedSearch->retractedCount)->toBe(0)
        ->and($reopenStable2->savedSearch->retractedCount)->toBe(0);

    // 2. 152-ФЗ takedown + конкурентные / повторные reopen(): retracted_count фиксируется ровно 1 раз, без гонок и без старого кэша.
    app(IntelArchiveTakedownService::class)->takedownProcurement($procDrop->id);

    $reopenAfterTakedown1 = $service->reopen($analyst, $saved->savedSearch->id);
    $reopenAfterTakedown2 = $service->reopen($analyst, $saved->savedSearch->id);
    $reopenAfterTakedown3 = $service->reopen($analyst, $saved->savedSearch->id);

    expect($reopenAfterTakedown1->retraction->newlyRetractedCount)->toBe(1)
        ->and($reopenAfterTakedown1->retraction->totalRetractedCount)->toBe(1)
        ->and($reopenAfterTakedown1->savedSearch->retractedCount)->toBe(1)
        ->and($reopenAfterTakedown2->retraction->newlyRetractedCount)->toBe(0)
        ->and($reopenAfterTakedown2->retraction->totalRetractedCount)->toBe(1)
        ->and($reopenAfterTakedown2->savedSearch->retractedCount)->toBe(1)
        ->and($reopenAfterTakedown3->savedSearch->retractedCount)->toBe(1)
        ->and($reopenAfterTakedown3->savedSearch->snapshotProcurementIds())->toBe([$procKeep->id]);

    // После схождения снимка повторные reopen() также побитово идентичны.
    $jsonAfter2 = json_encode($reopenAfterTakedown2->toDeterministicArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $jsonAfter3 = json_encode($reopenAfterTakedown3->toDeterministicArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($jsonAfter2)->toBe($jsonAfter3);

    // 3. Проверка атомарной блокировки applyExecutionSnapshotAtomic при конкурентном чтении устаревшего снимка:
    // второй вызов внутри FOR UPDATE видит уже обновлённый last_snapshot_refs и не дублирует retracted_count.
    $repo = app(SavedSearchRepository::class);
    $lockedObservedRefs = null;
    $updatedAtomic = $repo->applyExecutionSnapshotAtomic(
        id: $saved->savedSearch->id,
        userId: $analyst->id,
        reconcile: static function (SavedSearchRecord $locked) use (&$lockedObservedRefs): array {
            $lockedObservedRefs = $locked->snapshotProcurementIds();

            return [
                'last_snapshot_refs' => $locked->lastSnapshotRefs,
                'retracted_count' => $locked->retractedCount,
            ];
        },
    );

    expect($lockedObservedRefs)->toBe([$procKeep->id])
        ->and($updatedAtomic->retractedCount)->toBe(1);
});
