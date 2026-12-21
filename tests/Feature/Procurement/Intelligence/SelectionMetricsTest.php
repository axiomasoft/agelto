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
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Estimate\Resource as EstimateResource;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Agent\AgentCalculationRepository;
use App\Repositories\Procurement\Intelligence\Agent\AgentSelectionRepository;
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
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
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
 * Создаёт документ, версию, активный синтез в `agelto_intel` и квитанцию `intel-pointer/1` в `agelto`.
 *
 * @param  list<array<string, mixed>>  $claims
 * @return array{document: Document, version: DocumentVersion, analysis: Analysis, synthesis_id: string}
 */
function metricsTestCreateTechSpec(
    Procurement $procurement,
    array $claims,
    string $title = 'Техническое задание.pdf',
    ?string $contentHash = null,
    string $sectionRole = 'tech_spec',
): array {
    $epochMonth = CarbonImmutable::instance($procurement->published_at ?? now())->utc()->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $hash = $contentHash ?? hash('sha256', 'metrics-doc-'.$procurement->id.'-'.Str::uuid7());

    $document = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => $title,
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);

    $version = DocumentVersion::factory()->for($document)->create([
        'filename' => $title,
        'content_hash' => $hash,
    ]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $envelope = new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => $sectionRole,
                'fragment_span' => ['start_page' => 1, 'end_page' => 2],
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'status' => 'accepted',
                'null_reason' => null,
                'prompt_version' => 'v1',
                'claims_count' => count($claims),
                'issues_count' => 0,
                'payload' => [
                    'schema' => TechSpecReview::SCHEMA_VERSION,
                    'summary_text' => 'Синтез '.$title,
                    'active_claims' => $claims,
                    'sentences' => [],
                ],
            ],
        ],
        coverage: ['pages_total' => 2, 'pages_covered' => 2],
        sourceObservedAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
    );

    $synthesisRepo = app(IntelSynthesisRepository::class);
    $runId = ProcessUuid::derived('metrics-run-'.$version->id.'-'.Str::uuid7());
    $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: new ContentHash($hash),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('metrics-recipe-'.$version->id),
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
    ];
}

/**
 * Создаёт выборку `intel_agent_selections` напрямую для детерминированного теста метрик.
 *
 * @param  list<int>  $procurementIds
 * @param  array<string, mixed>  $querySpec
 */
function metricsTestCreateSelection(User $actor, array $procurementIds, array $querySpec = []): string
{
    $refs = array_map(
        static fn (int $id): array => [
            'subject_kind' => 'procurement',
            'subject_id' => $id,
            'procurement_id' => $id,
        ],
        $procurementIds,
    );

    return app(AgentSelectionRepository::class)->createSelection(
        createdBy: (int) $actor->id,
        querySpec: $querySpec,
        subjectRefs: $refs,
        expiresAt: CarbonImmutable::now('UTC')->addHour(),
    )->id;
}

test('AC-1 и откат: intel_agent_calculations соблюдает FK ON DELETE CASCADE, UNIQUE, bytea(32), CHECK(tenant_id IS NULL) и чистый down()', function (): void {
    $intel = DB::connection('intel');
    $pgsql = DB::connection('pgsql');

    expect($pgsql->selectOne("SELECT to_regclass('public.intel_agent_calculations') AS t")->t)->toBeNull()
        ->and($intel->selectOne("SELECT to_regclass('public.intel_agent_calculations') AS t")->t)->toBe('intel_agent_calculations');

    // Создаём родительскую выборку и расчёт; проверяем ON DELETE CASCADE.
    $user = User::factory()->create();
    $selectionId = metricsTestCreateSelection($user, []);
    $calcRepo = app(AgentCalculationRepository::class);
    $hashHex = hash('sha256', 'ddl-cascade-check');

    $calc = $calcRepo->upsertIdempotent(
        selectionId: $selectionId,
        createdBy: (int) $user->id,
        metricKey: 'coverage',
        metricVersion: 1,
        reproducibleInputsHashHex: $hashHex,
        resultPayload: ['status' => 'empty_denominator', 'value' => null],
        contributorsPayload: ['items' => []],
    );

    expect($calcRepo->findOwnedForActor($calc->id, (int) $user->id))->not->toBeNull();

    // Проверка CHECK (tenant_id IS NULL) на уровне БД (код 23514).
    try {
        $intel->statement(
            "INSERT INTO intel_agent_calculations (id, selection_id, created_by, tenant_id, metric_key, metric_version, reproducible_inputs_hash, result_payload, contributors_payload)
             VALUES (?::uuid, ?::uuid, ?, ?::uuid, 'coverage', 1, decode(?, 'hex'), '{}'::jsonb, '{}'::jsonb)",
            [(string) Str::uuid7(), $selectionId, (int) $user->id, (string) Str::uuid7(), hash('sha256', 'tenant-check')],
        );
        $this->fail('Expected CHECK (tenant_id IS NULL) violation.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }

    // Проверка CHECK (octet_length(reproducible_inputs_hash) = 32).
    try {
        $intel->statement(
            "INSERT INTO intel_agent_calculations (id, selection_id, created_by, tenant_id, metric_key, metric_version, reproducible_inputs_hash, result_payload, contributors_payload)
             VALUES (?::uuid, ?::uuid, ?, NULL, 'coverage', 1, decode('deadbeef', 'hex'), '{}'::jsonb, '{}'::jsonb)",
            [(string) Str::uuid7(), $selectionId, (int) $user->id],
        );
        $this->fail('Expected CHECK (octet_length = 32) violation.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }

    // Удаление selection каскадно удаляет расчёт (ON DELETE CASCADE).
    app(AgentSelectionRepository::class)->deleteOwnedForActor($selectionId, (int) $user->id);
    expect($calcRepo->findOwnedForActor($calc->id, (int) $user->id))->toBeNull();

    // Динамический откат миграции 06.1b чисто удаляет intel_agent_calculations, НЕ затрагивая intel_agent_selections!
    $stepsToCalculations = (int) $intel->table('migrations')
        ->where('migration', '>=', '2026_12_21_000005_create_intel_agent_calculations_table')
        ->count();
    expect($stepsToCalculations)->toBeGreaterThanOrEqual(1);

    expect(Artisan::call('migrate:rollback', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--step' => $stepsToCalculations,
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    expect($intel->selectOne("SELECT to_regclass('public.intel_agent_calculations') AS t")->t)->toBeNull()
        ->and($intel->selectOne("SELECT to_regclass('public.intel_agent_selections') AS t")->t)->toBe('intel_agent_selections');

    // Повторное накатывание восстанавливает таблицу.
    expect(Artisan::call('migrate', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    expect($intel->selectOne("SELECT to_regclass('public.intel_agent_calculations') AS t")->t)->toBe('intel_agent_calculations');
});

test('AC-1: coverage/1 разделяет covered/partial/missing/unverified, держит 100% Zero Silent Loss и считает уникальные content_sha256', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $sharedHash = hash('sha256', 'shared-techspec-binary');

    // 1. Covered: 1 документ с принятым анализом.
    $pCovered = Procurement::factory()->create(['title' => 'Закупка Covered', 'published_at' => now()]);
    metricsTestCreateTechSpec($pCovered, [], 'ТЗ_Covered.pdf', $sharedHash);

    // 2. Partial: 1 документ с тем же SHA-256 (проанализирован) + 1 документ pending (без версии/анализа).
    $pPartial = Procurement::factory()->create(['title' => 'Закупка Partial', 'published_at' => now()]);
    metricsTestCreateTechSpec($pPartial, [], 'ТЗ_Partial_копия.pdf', $sharedHash);
    Document::factory()->create([
        'platform_id' => $pPartial->platform_id,
        'procurement_id' => $pPartial->id,
        'title' => 'Ожидает_разбора.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Discovered,
    ]);

    // 3. Missing: 0 документов.
    $pMissing = Procurement::factory()->create(['title' => 'Закупка Missing', 'published_at' => now()]);

    $selectionId = metricsTestCreateSelection($analyst, [$pCovered->id, $pPartial->id, $pMissing->id]);
    $facade = app(AgentReadFacade::class);

    $res = $facade->aggregate($analyst, $selectionId, 'coverage/1');

    expect($res->status)->toBe(AgentOperationStatus::Partial)
        ->and($res->data['metric'])->toBe('coverage/1')
        ->and($res->data['denominator'])->toBe(3)
        ->and($res->data['buckets'])->toEqual([
            'covered' => 1,
            'partial' => 1,
            'missing' => 1,
            'unverified' => 0,
        ])
        ->and($res->data['unique_documents_by_sha256'])->toBe(1)
        ->and($res->data['value'])->toBe('0.333333');

    // Инвариант Zero Silent Loss: сумма 5 статусов равна total_docs.
    $zsl = $res->data['zero_silent_loss'];
    expect($zsl['analyzed'] + $zsl['classified_skip'] + $zsl['pending'] + $zsl['tool_failure'] + $zsl['source_unavailable'])
        ->toBe($zsl['total_docs'])
        ->and($zsl['total_docs'])->toBe(3)
        ->and($zsl['analyzed'])->toBe(2);

    // Пользователь БЕЗ DocumentPermission/AnalysisPermission получает unverified для всех видимых закупок (0 утечки).
    $limitedUser = User::factory()->create();
    $this->actingAsWithPermissions($limitedUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
    ]);
    $limitedSelection = metricsTestCreateSelection($limitedUser, [$pCovered->id, $pPartial->id]);
    $limitedRes = $facade->aggregate($limitedUser, $limitedSelection, 'coverage/1');

    expect($limitedRes->data['buckets'])->toEqual([
        'covered' => 0,
        'partial' => 0,
        'missing' => 0,
        'unverified' => 2,
    ])
        ->and($limitedRes->data['zero_silent_loss']['total_docs'])->toBe(0)
        ->and($limitedRes->data['unique_documents_by_sha256'])->toBe(0);
});

test('AC-1 и негатив: requirement_share/1 при знаменателе 0 возвращает status=empty_denominator и value=null; при непустом знаменателе считает закупку ровно один раз и исключает offer/KAC', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $facade = app(AgentReadFacade::class);

    // 1. НЕГАТИВ: пустая выборка (знаменатель 0) -> status='empty_denominator', value=null (0 DivisionByZeroError / NaN).
    $emptySelId = metricsTestCreateSelection($analyst, []);
    $emptyRes = $facade->aggregate($analyst, $emptySelId, 'requirement_share/1');

    expect($emptyRes->data['status'])->toBe('empty_denominator')
        ->and($emptyRes->data['value'])->toBeNull()
        ->and($emptyRes->data['numerator'])->toBe(0)
        ->and($emptyRes->data['denominator'])->toBe(0)
        ->and($emptyRes->warnings)->toContain('empty_denominator');

    // 2. НЕГАТИВ: закупка без проверенного раздела -> знаменатель всё равно 0 -> empty_denominator + value=null.
    $pNoSection = Procurement::factory()->create(['title' => 'Без разделов', 'published_at' => now()]);
    $noSectionSelId = metricsTestCreateSelection($analyst, [$pNoSection->id]);
    $noSectionRes = $facade->aggregate($analyst, $noSectionSelId, 'requirement_share/1');

    expect($noSectionRes->data['status'])->toBe('empty_denominator')
        ->and($noSectionRes->data['value'])->toBeNull()
        ->and($noSectionRes->data['unknown_procurements'])->toBe(1);

    // 3. Эталон:
    // - Закупка A: 5 явных требований подрядчика (должна посчитаться ОДИН раз в числителе!).
    // - Закупка B: проверенный раздел ТЗ, но только role=offer (НЕ явное требование -> в знаменателе, НЕ в числителе!).
    // - Закупка C: нет проверенного раздела -> unknown (НЕ в знаменателе!).
    $pA = Procurement::factory()->create(['title' => 'Закупка A с 5 насосами', 'published_at' => now()]);
    $fiveClaims = [];
    for ($i = 1; $i <= 5; $i++) {
        $fiveClaims[] = [
            'id' => 'pump-req-'.$i,
            'value_kind' => 'numeric_range',
            'item' => 'Насос ЦН-40 поз.'.$i,
            'role' => 'required',
            'actor' => 'contractor',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'parameter' => 'flow_per_unit',
            'value' => '45',
            'unit_raw' => 'м³/ч',
            'evidence' => [['fragment_id' => 'p-'.$i, 'quote' => 'Поставка насоса ЦН-40 подачей >= 45 м³/ч']],
        ];
    }
    metricsTestCreateTechSpec($pA, $fiveClaims, 'ТЗ_A.pdf');

    $pB = Procurement::factory()->create(['title' => 'Закупка B только КП/пример', 'published_at' => now()]);
    metricsTestCreateTechSpec($pB, [[
        'id' => 'pump-offer-1',
        'value_kind' => 'numeric_range',
        'item' => 'Насос пример КП',
        'role' => 'offer',
        'actor' => 'contractor',
        'polarity' => 'affirmed',
        'provenance_tier' => 'text',
        'parameter' => 'flow_per_unit',
        'value' => '50',
        'unit_raw' => 'м³/ч',
        'evidence' => [['fragment_id' => 'p-offer', 'quote' => 'Предложение КП']],
    ]], 'ТЗ_B.pdf');

    $projector = new IntelFactProjector;
    $projector->projectProcurement($pA->id);
    $projector->projectProcurement($pB->id);

    $selId = metricsTestCreateSelection($analyst, [$pA->id, $pB->id, $pNoSection->id]);
    $shareRes = $facade->aggregate($analyst, $selId, 'requirement_share/1', [
        'filters' => [
            'actor' => 'contractor',
            'parameter_code' => 'flow_per_unit',
            'min_value_si' => '0.011',
        ],
    ]);

    expect($shareRes->data['numerator'])->toBe(1)
        ->and($shareRes->data['denominator'])->toBe(2)
        ->and($shareRes->data['value'])->toBe('0.5')
        ->and($shareRes->data['percentage'])->toBe('50')
        ->and($shareRes->data['unknown_procurements'])->toBe(1);

    // Неподдержанная метрика (pi-030) отклоняется с unsupported_metric.
    expect(fn () => $facade->aggregate($analyst, $selId, 'median_price/1'))
        ->toThrow(AgentInvalidRequestException::class);
});

test('AC-1 и негатив: confirmed_supply_qty/1 исключает is_deductible, offer_example, duplicate_of_estimate_id и спорные; разделяет несовместимые единицы по бакетам и сходится с contributors', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    // --- Закупка A: каноническая ЛСР с совместимыми единицами (шт + м + мм), is_deductible, offer_example и duplicate_of_estimate_id ---
    $procA = Procurement::factory()->create(['title' => 'Поставка насосов и кабеля A', 'published_at' => now()]);

    // Каноническая смета (ЛСР).
    $docMain = Document::factory()->create([
        'platform_id' => $procA->platform_id,
        'procurement_id' => $procA->id,
        'title' => 'ЛСР-01.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verMain = DocumentVersion::factory()->for($docMain)->create(['filename' => 'ЛСР-01.xlsx', 'content_hash' => hash('sha256', 'lsr-main')]);
    $docMain->forceFill(['current_version_id' => $verMain->id])->save();

    $estMain = Estimate::factory()->create([
        'procurement_id' => $procA->id,
        'platform_id' => $procA->platform_id,
        'document_version_id' => $verMain->id,
        'estimate_number' => 'ЛСР-01',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '100000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'duplicate_of_estimate_id' => null,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);

    // 1) Позиция-поставка: 4 шт (должна войти в бакет count:шт = 4).
    $itemPump = EstimateItem::factory()->create([
        'estimate_id' => $estMain->id,
        'row_index' => 1,
        'code' => 'ОБ-01',
        'name' => 'Насос центробежный ЦН-40',
        'unit' => 'шт',
        'quantity' => 4,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // 2) Совместимые единицы длины: 10 м + 2500 мм (= 2.5 м) -> бакет length:м = 12.5 (НИКОГДА не складывается с 4 шт!).
    EstimateItem::factory()->create([
        'estimate_id' => $estMain->id,
        'row_index' => 2,
        'code' => 'ФССЦ-10',
        'name' => 'Труба стальная DN50',
        'unit' => 'м',
        'quantity' => 10,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estMain->id,
        'row_index' => 3,
        'code' => 'ФССЦ-11',
        'name' => 'Патрубок стальной DN50',
        'unit' => 'мм',
        'quantity' => 2500,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // 3) Исключаемая позиция is_deductible=true (100 шт — НЕ должна попасть в итог!).
    EstimateItem::factory()->create([
        'estimate_id' => $estMain->id,
        'row_index' => 4,
        'code' => 'ОБ-DED',
        'name' => 'Насос исключаемый возврат',
        'unit' => 'шт',
        'quantity' => 100,
        'attributes' => ['is_supply' => true, 'is_deductible' => true],
    ]);

    // 4) Отдельная позиция работы + ресурс is_deductible=true (50 шт — НЕ должен попасть в итог!).
    $workItem = EstimateItem::factory()->create([
        'estimate_id' => $estMain->id,
        'row_index' => 5,
        'code' => 'ФЕР-16-01',
        'name' => 'Монтаж фланцевого соединения',
        'unit' => 'шт',
        'quantity' => 1,
    ]);
    EstimateResource::factory()->create([
        'item_id' => $workItem->id,
        'resource_type' => ResourceType::Material->value,
        'code' => 'МАТ-DED',
        'name' => 'Фланец возвратный',
        'unit' => 'шт',
        'quantity' => 50,
        'is_deductible' => true,
    ]);

    // 5) Дубль сметы (duplicate_of_estimate_id = $estMain->id, 999 шт — НЕ должен попасть в итог!).
    $docDup = Document::factory()->create([
        'platform_id' => $procA->platform_id,
        'procurement_id' => $procA->id,
        'title' => 'ЛСР-01_дубль.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verDup = DocumentVersion::factory()->for($docDup)->create(['filename' => 'ЛСР-01_дубль.pdf', 'content_hash' => hash('sha256', 'lsr-dup')]);
    $docDup->forceFill(['current_version_id' => $verDup->id])->save();

    $estDup = Estimate::factory()->create([
        'procurement_id' => $procA->id,
        'platform_id' => $procA->platform_id,
        'document_version_id' => $verDup->id,
        'estimate_number' => 'ЛСР-01',
        'ordinal' => 2,
        'currency' => 'RUB',
        'total_amount' => '100000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'duplicate_of_estimate_id' => $estMain->id,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estDup->id,
        'row_index' => 1,
        'code' => 'ОБ-01',
        'name' => 'Насос центробежный ЦН-40 (дубль)',
        'unit' => 'шт',
        'quantity' => 999,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // 6) offer_example смета (КАЦ / MarketAnalysis, 777 шт — НЕ должна попасть в итог!).
    $docKac = Document::factory()->create([
        'platform_id' => $procA->platform_id,
        'procurement_id' => $procA->id,
        'title' => 'КАЦ_насос.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verKac = DocumentVersion::factory()->for($docKac)->create(['filename' => 'КАЦ_насос.xlsx', 'content_hash' => hash('sha256', 'kac-offer')]);
    $docKac->forceFill(['current_version_id' => $verKac->id])->save();

    $estKac = Estimate::factory()->create([
        'procurement_id' => $procA->id,
        'platform_id' => $procA->platform_id,
        'document_version_id' => $verKac->id,
        'estimate_number' => 'КАЦ-01',
        'ordinal' => 3,
        'currency' => 'RUB',
        'total_amount' => '50000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'duplicate_of_estimate_id' => null,
        'passport' => ['type' => EstimateType::MarketAnalysis->value],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $estKac->id,
        'row_index' => 1,
        'code' => 'КП-01',
        'name' => 'Насос КП пример',
        'unit' => 'шт',
        'quantity' => 777,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // --- Закупка B (S06 конфликт): спорная позиция («Нужно уточнить» / LinkDecisionStatus::Conflict, 2 vs 6 шт) ---
    $procConflict = Procurement::factory()->create(['title' => 'Спорная закупка насосов B', 'published_at' => now()]);
    app(PackageReviewRepository::class)->saveActiveReview(
        input: new PackageReviewInput(
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procConflict->id,
            procurementId: $procConflict->id,
            lotId: null,
            sourcePackageFingerprint: hash('sha256', 'conflict-proc-b'),
            rulesVersion: 'reconcile/1',
            coverage: ['documents_total' => 2],
            conflictsCount: 1,
            summaryJson: [
                'reconciled_items' => [
                    [
                        'link_key' => 'req:pump-conflict-b',
                        'name' => 'Насос ЦН-40 спорный',
                        'effective_actor' => 'contractor',
                        'resolved_quantity' => '6',
                        'resolved_unit' => 'шт',
                        'status' => 'conflict',
                    ],
                ],
            ],
            demandLines: [],
            observedAt: CarbonImmutable::now('UTC')->toDateTimeImmutable(),
            forceRebuild: true,
        ),
        linkDecisions: [
            new LinkDecisionInput(
                linkKey: 'req:pump-conflict-b',
                status: LinkDecisionStatus::Conflict,
                conflictKind: 'quantity_mismatch',
                relation: LinkRelationCode::Contradicts,
                leftEvidenceRef: ['quote' => 'ТЗ: 2 шт'],
                rightEvidenceRef: ['quote' => 'Смета: 6 шт'],
                sourceVersionsHash: hash('sha256', 'conflict-b-hash'),
                ruleVersion: 'reconcile/1',
                questionText: 'Уточнить количество насосов ЦН-40 (2 или 6 шт)',
            ),
        ],
    );

    $selId = metricsTestCreateSelection($analyst, [$procA->id, $procConflict->id]);
    $facade = app(AgentReadFacade::class);

    // 1. Расчёт без целевой единицы -> два РАЗДЕЛЬНЫХ бакета (count:шт = 4, length:м = 12.5) + список несовместимых строк!
    $agg = $facade->aggregate($analyst, $selId, 'confirmed_supply_qty/1');

    expect($agg->status)->toBe(AgentOperationStatus::Partial)
        ->and($agg->data['buckets'])->toHaveKeys(['count:pcs', 'length:m'])
        ->and($agg->data['buckets']['count:pcs']['known_subtotal'])->toBe('4')
        ->and($agg->data['buckets']['count:pcs']['complete_total'])->toBeNull()
        ->and($agg->data['buckets']['length:m']['known_subtotal'])->toBe('12.5')
        ->and($agg->data['buckets']['length:m']['complete_total'])->toBeNull()
        ->and($agg->data['incompatible_units_detected'])->toBeTrue()
        ->and($agg->data['incompatible_lines'])->not->toBeEmpty()
        ->and($agg->data['conflict_procurements'])->toBe(1)
        ->and($agg->warnings)->toContain('incompatible_units')
        ->and($agg->warnings)->toContain('quantity_conflict')
        ->and($agg->data['exclusions_by_reason'])->toHaveKey('is_deductible')
        ->and($agg->data['exclusions_by_reason'])->toHaveKey('offer_example')
        ->and($agg->data['exclusions_by_reason'])->toHaveKey('quantity_mismatch');

    // 2. Расчёт с целевой единицей unit='шт' -> в values только count:шт = 4, строки в м/мм в incompatible_lines!
    $aggPcs = $facade->aggregate($analyst, $selId, 'confirmed_supply_qty/1', ['unit' => 'шт']);
    expect($aggPcs->data['buckets'])->toHaveKeys(['count:pcs'])
        ->and($aggPcs->data['buckets'])->not->toHaveKey('length:m')
        ->and($aggPcs->data['buckets']['count:pcs']['known_subtotal'])->toBe('4')
        ->and($aggPcs->data['incompatible_units_detected'])->toBeTrue()
        ->and(count($aggPcs->data['incompatible_lines']))->toBe(2);

    // 3. Независимый пересчёт по всем страницам contributors (limit=1!) побитово сходится с aggregate!
    $calcId = (string) $agg->data['calculation_id'];
    $cursor = null;
    $recomputedByBucket = [];
    $pagesVisited = 0;

    do {
        $page = $facade->contributors($analyst, $calcId, [
            'status' => 'included',
            'limit' => 1,
            'cursor' => $cursor,
        ]);
        expect($page->status)->toBe(AgentOperationStatus::Ok);
        foreach ($page->data['items'] as $row) {
            $bk = (string) $row['bucket_key'];
            $val = (string) $row['normalized_value_si'];
            $recomputedByBucket[$bk] = CanonicalUnit::trimTrailingZeros(bcadd($recomputedByBucket[$bk] ?? '0', $val, 6));
        }
        $cursor = $page->cursor;
        $pagesVisited++;
    } while ($cursor !== null);

    expect($pagesVisited)->toBe(3)
        ->and($recomputedByBucket)->toBe([
            'count:pcs' => '4',
            'length:m' => '12.5',
        ]);
});

test('AC-1 конкурентность и идемпотентность: повторный вызов aggregate возвращает тот же calculation_id (0 дублей) и побитово идентичный payload', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $proc = Procurement::factory()->create(['title' => 'Идемпотентная закупка', 'published_at' => now()]);
    metricsTestCreateTechSpec($proc, [], 'ТЗ_Идемпотент.pdf');
    $selId = metricsTestCreateSelection($analyst, [$proc->id]);

    $facade = app(AgentReadFacade::class);

    $first = $facade->aggregate($analyst, $selId, 'coverage/1');
    $second = $facade->aggregate($analyst, $selId, 'coverage/1');

    expect($second->data['calculation_id'])->toBe($first->data['calculation_id'])
        ->and($second->data['reproducible_inputs_hash'])->toBe($first->data['reproducible_inputs_hash'])
        ->and($second->data['buckets'])->toBe($first->data['buckets'])
        ->and($second->data['value'])->toBe($first->data['value']);

    // В таблице intel_agent_calculations ровно 1 строка (0 дублей).
    $count = DB::connection('intel')->table('intel_agent_calculations')
        ->where('selection_id', $selId)
        ->where('metric_key', 'coverage')
        ->where('metric_version', 1)
        ->count();
    expect($count)->toBe(1);

    // Прямой конкурентный повторный upsertIdempotent с новым UUID возвращает старый calculation_id.
    $calcRepo = app(AgentCalculationRepository::class);
    $concurrent = $calcRepo->upsertIdempotent(
        selectionId: $selId,
        createdBy: (int) $analyst->id,
        metricKey: 'coverage',
        metricVersion: 1,
        reproducibleInputsHashHex: (string) $first->data['reproducible_inputs_hash'],
        resultPayload: ['mutated' => true],
        contributorsPayload: ['items' => []],
        calculationId: (string) Str::uuid7(),
    );

    expect($concurrent->id)->toBe($first->data['calculation_id'])
        ->and($concurrent->resultPayload)->not->toHaveKey('mutated');
});

test('AC-2 негатив: перепроверка прав AzGuard и 152-ФЗ в aggregate и contributors, 0 утечки скрытых закупок/заголовков, чужой selection_id/calculation_id отклонён', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole(AnalystRole::class);

    $otherSuperAdmin = User::factory()->create();
    $otherSuperAdmin->assignRole(SuperAdminRole::class);

    // Публичная видимая закупка (4 шт).
    $publicProc = Procurement::factory()->create(['title' => 'Публичная закупка насосов', 'published_at' => now()]);
    $pubDoc = Document::factory()->create([
        'platform_id' => $publicProc->platform_id,
        'procurement_id' => $publicProc->id,
        'title' => 'СЕКРЕТНОЕ_ИМЯ_ФАЙЛА_СМЕТЫ.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $pubVer = DocumentVersion::factory()->for($pubDoc)->create(['filename' => 'СЕКРЕТНОЕ_ИМЯ_ФАЙЛА_СМЕТЫ.xlsx', 'content_hash' => hash('sha256', 'pub-est')]);
    $pubDoc->forceFill(['current_version_id' => $pubVer->id])->save();
    $pubEst = Estimate::factory()->create([
        'procurement_id' => $publicProc->id,
        'platform_id' => $publicProc->platform_id,
        'document_version_id' => $pubVer->id,
        'estimate_number' => 'ЛСР-ПУБ',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '10000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $pubEst->id,
        'row_index' => 1,
        'code' => 'ОБ-ПУБ',
        'name' => 'Насос публичный',
        'unit' => 'шт',
        'quantity' => 4,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // Скрытая training-закупка (1000 шт — НИКОГДА не должна попасть в aggregate/contributors!).
    $trainingPlatform = Platform::query()->firstOrCreate(
        attributes: ['code' => Platform::TRAINING_CODE],
        values: Platform::factory()->training()->raw(),
    );
    $trainingRegistry = Registry::factory()->for($trainingPlatform)->create();
    $hiddenProc = Procurement::factory()->create([
        'platform_id' => $trainingPlatform->id,
        'registry_id' => $trainingRegistry->id,
        'title' => 'СКРЫТАЯ_TRAINING_ЗАКУПКА_9999',
        'published_at' => now(),
    ]);
    $hidDoc = Document::factory()->create([
        'platform_id' => $hiddenProc->platform_id,
        'procurement_id' => $hiddenProc->id,
        'title' => 'СКРЫТАЯ_СМЕТА_TRAINING.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $hidVer = DocumentVersion::factory()->for($hidDoc)->create(['filename' => 'СКРЫТАЯ_СМЕТА_TRAINING.xlsx', 'content_hash' => hash('sha256', 'hid-est')]);
    $hidDoc->forceFill(['current_version_id' => $hidVer->id])->save();
    $hidEst = Estimate::factory()->create([
        'procurement_id' => $hiddenProc->id,
        'platform_id' => $hiddenProc->platform_id,
        'document_version_id' => $hidVer->id,
        'estimate_number' => 'ЛСР-СКРЫТ',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '999999.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $hidEst->id,
        'row_index' => 1,
        'code' => 'ОБ-СКРЫТ',
        'name' => 'СЕКРЕТНЫЙ_НАСОС_TRAINING',
        'unit' => 'шт',
        'quantity' => 1000,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // Закупка, которая будет отозвана по 152-ФЗ (500 шт — не должна попасть после takedown!).
    $takedownProc = Procurement::factory()->create(['title' => 'ОТОЗВАННАЯ_152ФЗ_ЗАКУПКА', 'published_at' => now()]);
    $tdDoc = Document::factory()->create([
        'platform_id' => $takedownProc->platform_id,
        'procurement_id' => $takedownProc->id,
        'title' => 'ОТОЗВАННАЯ_СМЕТА_152ФЗ.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $tdVer = DocumentVersion::factory()->for($tdDoc)->create(['filename' => 'ОТОЗВАННАЯ_СМЕТА_152ФЗ.xlsx', 'content_hash' => hash('sha256', 'td-est')]);
    $tdDoc->forceFill(['current_version_id' => $tdVer->id])->save();
    $tdEst = Estimate::factory()->create([
        'procurement_id' => $takedownProc->id,
        'platform_id' => $takedownProc->platform_id,
        'document_version_id' => $tdVer->id,
        'estimate_number' => 'ЛСР-152ФЗ',
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '500000.00',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    EstimateItem::factory()->create([
        'estimate_id' => $tdEst->id,
        'row_index' => 1,
        'code' => 'ОБ-152ФЗ',
        'name' => 'НАСОС_ОТОЗВАННЫЙ_152ФЗ',
        'unit' => 'шт',
        'quantity' => 500,
        'attributes' => ['is_supply' => true, 'confirmed_supply' => true],
    ]);

    // Подкладываем все 3 закупки в выборку owner; затем применяем 152-ФЗ takedown к $takedownProc.
    actingAs($owner);
    $selId = metricsTestCreateSelection($owner, [$publicProc->id, $hiddenProc->id, $takedownProc->id]);
    app(IntelArchiveTakedownService::class)->takedownProcurement($takedownProc->id);

    $facade = app(AgentReadFacade::class);
    $agg = $facade->aggregate($owner, $selId, 'confirmed_supply_qty/1');
    $aggJson = json_encode($agg->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    // Расчёт идёт СТРОГО по 1 доступной закупке ($publicProc = 4 шт); 0 утечки скрытой и отозванной!
    expect($agg->coverage['base_procurements'])->toBe(1)
        ->and($agg->data['buckets']['count:pcs']['known_subtotal'])->toBe('4')
        ->and($aggJson)->not->toContain('СКРЫТАЯ_TRAINING')
        ->and($aggJson)->not->toContain('СЕКРЕТНЫЙ_НАСОС_TRAINING')
        ->and($aggJson)->not->toContain('ОТОЗВАННАЯ_152ФЗ')
        ->and($aggJson)->not->toContain('НАСОС_ОТОЗВАННЫЙ_152ФЗ');

    $calcId = (string) $agg->data['calculation_id'];
    $contrib = $facade->contributors($owner, $calcId);
    $contribJson = json_encode($contrib->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($contrib->status)->toBe(AgentOperationStatus::Ok)
        ->and($contrib->data['total_items'])->toBe(1)
        ->and($contribJson)->not->toContain('СКРЫТАЯ_TRAINING')
        ->and($contribJson)->not->toContain('ОТОЗВАННАЯ_152ФЗ');

    // Чужой selection_id и чужой calculation_id отклоняются даже для SuperAdmin!
    actingAs($otherSuperAdmin);
    expect(fn () => $facade->aggregate($otherSuperAdmin, $selId, 'confirmed_supply_qty/1'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $facade->contributors($otherSuperAdmin, $calcId))
        ->toThrow(AuthorizationException::class);

    // Отзыв роли ПОСЛЕ aggregate и ПЕРЕД contributors обесценивает прежний расчёт целиком (S06)!
    $owner->removeRole(AnalystRole::class);
    $owner->grantPermission(ProcurementPermission::View);
    $owner->grantPermission(EstimatePermission::View);
    $owner->refresh();
    actingAs($owner);

    $invalidatedContrib = $facade->contributors($owner, $calcId);
    expect($invalidatedContrib->status)->toBe(AgentOperationStatus::Denied)
        ->and($invalidatedContrib->errorCode)->toBe('calculation_invalidated')
        ->and($invalidatedContrib->data['recalculation_required'])->toBeTrue()
        ->and($invalidatedContrib->data['items'])->toBe([]);

    // Повторный aggregate под урезанными правами (Procurement+Estimate БЕЗ Document) создаёт новый calculation_id без утечки заголовка файла!
    $reAgg = $facade->aggregate($owner, $selId, 'confirmed_supply_qty/1');
    $reAggJson = json_encode($reAgg->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($reAgg->data['calculation_id'])->not->toBe($calcId)
        ->and($reAgg->data['buckets']['count:pcs']['known_subtotal'])->toBe('4')
        ->and($reAggJson)->not->toContain('СЕКРЕТНОЕ_ИМЯ_ФАЙЛА_СМЕТЫ.xlsx');
});
