<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Intelligence\Demand\DemandLedger;
use App\Dto\Procurement\Intelligence\Demand\DemandLine;
use App\Dto\Procurement\Intelligence\Demand\NormalizedQuantity;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item as EstimateItem;
use App\Models\Procurement\Lot;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileBindingCode;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileInput;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewSentenceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftEnvelopeBuilder;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Reconcile\ConflictKind;
use App\Services\Procurement\Intelligence\Reconcile\PackageReconcileService;
use App\Services\Procurement\Intelligence\Search\IntelArchiveTakedownService;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

/**
 * Создаёт документ, версию и активный мульти-ролевой синтез в `agelto_intel`.
 *
 * @param  list<array<string, mixed>>  $sections
 * @return array{document: Document, version: DocumentVersion, synthesis_id: string, epoch_month: string}
 */
function reconcileCreateSynthesis(
    Procurement $procurement,
    array $sections,
    string $title = 'Документ.pdf',
    ?Document $existingDocument = null,
    ?int $lotId = null,
    ?string $contentSeed = null,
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

    $seed = $contentSeed ?? ('reconcile-doc-'.$document->id.'-'.Str::uuid7());
    $version = DocumentVersion::factory()->for($document)->create([
        'filename' => $title,
        'content_hash' => hash('sha256', $seed),
    ]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $envelope = new DocumentExtractionEnvelope(
        sections: $sections,
        coverage: ['pages_total' => 2, 'pages_covered' => 2],
        sourceObservedAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
    );

    $synthesisRepo = app(IntelSynthesisRepository::class);
    $runId = ProcessUuid::derived('reconcile-run-'.$version->id.'-'.Str::uuid7());
    $synthesisRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: $lotId,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of($seed),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('reconcile-recipe-'.$version->id),
        envelope: $envelope,
        piiState: PiiStateCode::Clean,
    );

    $activated = $synthesisRepo->activateSynthesis(
        epochMonth: $epochMonth,
        documentVersionId: $version->id,
        analysisRunId: $runId,
    );

    return [
        'document' => $document,
        'version' => $version,
        'synthesis_id' => $activated['synthesis_id']->value,
        'epoch_month' => $epochMonth,
    ];
}

/**
 * Создаёт опубликованную основную смету ЛСР с набором позиций в `agelto`.
 *
 * @param  list<array{name: string, unit: string, quantity: numeric-string|int|float, code?: string, attributes?: array<string, mixed>}>  $items
 */
function reconcileCreateEstimate(
    Procurement $procurement,
    array $items,
    string $title = 'ЛСР-01.xlsx',
    string $estimateNumber = '01-01',
): Estimate {
    $doc = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => $title,
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create([
        'filename' => $title,
        'content_hash' => hash('sha256', 'est-'.$doc->id.'-'.Str::uuid7()),
    ]);
    $doc->forceFill(['current_version_id' => $ver->id])->save();

    $estimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'ordinal' => 1,
        'estimate_number' => $estimateNumber,
        'validation_status' => EstimateValidationStatus::Valid,
        'duplicate_of_estimate_id' => null,
        'passport' => ['estimate_level' => 'local'],
    ]);

    foreach ($items as $idx => $item) {
        EstimateItem::factory()->create([
            'estimate_id' => $estimate->id,
            'row_index' => $idx + 1,
            'source_position_number' => (string) ($idx + 1),
            'code' => $item['code'] ?? sprintf('ФССЦ-%02d', $idx + 1),
            'name' => $item['name'],
            'unit' => $item['unit'],
            'quantity' => $item['quantity'],
            'attributes' => $item['attributes'] ?? ['is_supply' => true],
        ]);
    }

    return $estimate;
}

/**
 * Строит синтетический `DemandLedger` с N строками для проверки порога 500 -> S3 zstd.
 */
function reconcileSyntheticLedger(int $procurementId, int $lineCount): DemandLedger
{
    $unit = (new CanonicalUnitRegistry)->resolve('шт');
    expect($unit)->not->toBeNull();

    $lines = [];
    for ($i = 1; $i <= $lineCount; $i++) {
        $qty = new NormalizedQuantity(
            rawQuantity: '2',
            normalizedInputQuantity: '2',
            unitRaw: 'шт',
            unitBase: 'шт',
            declaredMultiplier: '1',
            appliedMultiplier: '1',
            canonicalUnit: $unit,
            canonicalUnitCode: $unit?->canonicalUnitCode,
            unitId: $unit !== null ? $unit->unitId : 0,
            dimension: $unit?->dimension,
            baseSiUnit: $unit?->baseSiUnit,
            valueInCanonicalUnit: '2',
            valueSi: '2',
            basis: QuantityBasis::Physical,
            isDeductible: false,
            isSummable: true,
            alreadyNormalizedToBase: true,
            exclusionReason: null,
        );

        $lines[] = new DemandLine(
            lineKey: sprintf('est:1:item:%d', $i),
            procurementId: $procurementId,
            estimateId: 1,
            documentId: 100,
            documentVersionId: 200,
            documentTitle: 'ЛСР-большая.xlsx',
            estimateNumber: '01',
            estimateLevel: EstimateLevel::Local,
            sourceFormat: EstimateSourceFormat::Xlsx,
            clusterKey: 'local:01',
            clusterStatus: DuplicateClusterStatus::Canonical,
            canonicalEstimateId: 1,
            sourceOrigin: 'estimate_item',
            itemId: $i,
            resourceId: null,
            rowIndex: $i,
            sourcePositionNumber: (string) $i,
            sectionTitle: 'Раздел 1',
            workTypeTitle: null,
            code: sprintf('ФССЦ-%04d', $i),
            name: sprintf('Арматура запорная позиция %04d', $i),
            demandKind: DemandKind::Supply,
            demandSubkind: DemandSubkind::SupplyEquipment,
            quantity: $qty,
            unitPriceCurr: '1000.00',
            totalPriceCurr: '2000.00',
            currency: 'RUB',
            bucket: DemandSheetBucket::Confirmed,
            includedInSupplyTotals: true,
            includedInMoneyTotals: true,
        );
    }

    return new DemandLedger(
        procurementId: $procurementId,
        sources: [],
        clusters: [],
        lines: $lines,
        lsrMoneyTotalsByCurrency: [],
        summaryLevelTotalsByCurrency: [],
        objectLevelTotalsByCurrency: [],
        supplyQuantityTotalsByDimension: [],
    );
}

test('AC-1: DDL intel_package_reviews и intel_link_decisions, partial UNIQUE, CHECK demand_lines_storage и чистый откат down() без потери intel_lot_profiles', function (): void {
    $intel = DB::connection('intel');

    // Обе таблицы существуют строго в agelto_intel и отсутствуют в основной БД pgsql.
    $intelTables = [];
    foreach ($intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind = 'r' AND relname IN ('intel_package_reviews', 'intel_link_decisions') ORDER BY relname") as $row) {
        if (is_object($row)) {
            $relname = get_object_vars($row)['relname'] ?? null;
            if (is_string($relname)) {
                $intelTables[] = $relname;
            }
        }
    }
    $coreTables = DB::connection('pgsql')->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname IN ('intel_package_reviews', 'intel_link_decisions')");

    expect($intelTables)->toBe(['intel_link_decisions', 'intel_package_reviews'])
        ->and($coreTables)->toBe([]);

    $reviewId1 = (string) Str::uuid7();
    $reviewId2 = (string) Str::uuid7();
    $sha = str_repeat('a', 64);

    // 1. CHECK (demand_lines_storage IN (1, 2)) отклоняет значение 3.
    expect(fn () => $intel->insert(
        'INSERT INTO intel_package_reviews (id, subject_kind_id, subject_id, procurement_id, is_active, source_package_fingerprint, demand_lines_storage, demand_lines_count, demand_lines_jsonb, payload_sha256) VALUES (?, 1, 9001, 9001, true, ?, 3, 0, \'{}\'::jsonb, ?)',
        [$reviewId1, $sha, $sha],
    ))->toThrow(QueryException::class);

    // 2. Partial UNIQUE (subject_kind_id, subject_id) WHERE is_active = true допускает <= 1 активный обзор.
    $intel->insert(
        'INSERT INTO intel_package_reviews (id, subject_kind_id, subject_id, procurement_id, is_active, source_package_fingerprint, demand_lines_storage, demand_lines_count, demand_lines_jsonb, payload_sha256) VALUES (?, 1, 9001, 9001, true, ?, 1, 0, \'{"lines":[]}\'::jsonb, ?)',
        [$reviewId1, $sha, $sha],
    );

    expect(fn () => $intel->insert(
        'INSERT INTO intel_package_reviews (id, subject_kind_id, subject_id, procurement_id, is_active, source_package_fingerprint, demand_lines_storage, demand_lines_count, demand_lines_jsonb, payload_sha256) VALUES (?, 1, 9001, 9001, true, ?, 1, 0, \'{"lines":[]}\'::jsonb, ?)',
        [$reviewId2, $sha, $sha],
    ))->toThrow(QueryException::class);

    // Неактивная (superseded) запись для того же субъекта допускается.
    $intel->insert(
        'INSERT INTO intel_package_reviews (id, subject_kind_id, subject_id, procurement_id, is_active, source_package_fingerprint, demand_lines_storage, demand_lines_count, demand_lines_jsonb, payload_sha256, superseded_at) VALUES (?, 1, 9001, 9001, false, ?, 1, 0, \'{"lines":[]}\'::jsonb, ?, now())',
        [$reviewId2, $sha, $sha],
    );

    // 3. ON DELETE CASCADE на intel_link_decisions.
    $intel->insert(
        'INSERT INTO intel_link_decisions (id, package_review_id, procurement_id, link_key, status, relation_id, left_evidence_ref, source_versions_hash) VALUES (?, ?, 9001, ?, ?, 1, \'{}\'::jsonb, ?)',
        [(string) Str::uuid7(), $reviewId1, 'req:pump', 'linked', $sha],
    );
    $intel->delete('DELETE FROM intel_package_reviews WHERE id = ?', [$reviewId1]);
    $remainingDecisions = $intel->scalar('SELECT COUNT(*) FROM intel_link_decisions WHERE package_review_id = ?', [$reviewId1]);
    expect(is_numeric($remainingDecisions) ? (int) $remainingDecisions : -1)->toBe(0);

    // 4. Откат down() чисто удаляет intel_link_decisions и intel_package_reviews, НЕ затрагивая intel_lot_profiles.
    $lotRepo = app(LotProfileRepository::class);
    $lotRepo->upsertProfilesFailOpen(9001, [
        new LotProfileInput(
            procurementId: 9001,
            lotId: null,
            lotExternalKey: LotProfileInput::SINGLE_PROCUREMENT_EXTERNAL_KEY,
            binding: LotProfileBindingCode::SingleProcurementScope,
            lotNumber: null,
            title: 'Неприкосновенный профиль лота',
            initialPrice: '100000.00',
            currency: 'RUB',
            status: 'published',
            okpd2Code: '28.13',
            observedAt: CarbonImmutable::now('UTC'),
        ),
    ], pruneStale: false);

    $migration = require database_path('migrations/intel/2026_12_21_000003_create_intel_package_reviews_and_links_tables.php');
    $down = [$migration, 'down'];
    $up = [$migration, 'up'];
    expect(is_callable($down) && is_callable($up))->toBeTrue();
    if (is_callable($down)) {
        $down();
    }

    $afterDown = $intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname IN ('intel_package_reviews', 'intel_link_decisions')");
    expect($afterDown)->toBe([])
        ->and($lotRepo->findForProcurement(9001))->toHaveCount(1)
        ->and($lotRepo->findForProcurement(9001)[0]['title'])->toBe('Неприкосновенный профиль лота');

    // Восстанавливаем таблицы обратно через up() для чистоты базового состояния.
    if (is_callable($up)) {
        $up();
    }
    $afterUp = [];
    foreach ($intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind = 'r' AND relname IN ('intel_package_reviews', 'intel_link_decisions') ORDER BY relname") as $row) {
        if (is_object($row)) {
            $relname = get_object_vars($row)['relname'] ?? null;
            if (is_string($relname)) {
                $afterUp[] = $relname;
            }
        }
    }
    expect($afterUp)->toBe(['intel_link_decisions', 'intel_package_reviews']);
});

test('AC-1: порог 500 DemandLine прозрачно переключает хранение 1 (inline JSONB) <-> 2 (AnalysisPayloadStore zstd S3), конкурентные пересборки держат ровно 1 is_active=true и идемпотентны', function (): void {
    Storage::fake('intel_s3');
    config()->set('intel.payload.storage', 'hybrid_s3');
    config()->set('intel.payload.disk', 'intel_s3');
    config()->set('intel.payload.inline_max_bytes', 64);

    $procurement = Procurement::factory()->create([
        'title' => 'Поставка запорной арматуры (большая ведомость)',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    $service = app(PackageReconcileService::class);
    $reviewRepo = app(PackageReviewRepository::class);

    // 1. Ровно 500 строк -> demand_lines_storage = 1 (inline), без выгрузки в S3.
    $ledger500 = reconcileSyntheticLedger($procurement->id, 500);
    $res500 = $service->reconcileProcurement($procurement->id, overrideLedger: $ledger500);

    expect($res500->review)->not->toBeNull()
        ->and($res500->reusedExisting)->toBeFalse()
        ->and($res500->review?->demandLinesStorage)->toBe(PayloadStorageCode::Inline)
        ->and($res500->review?->demandLinesCount)->toBe(500)
        ->and($res500->review?->payloadRef)->toBeNull()
        ->and($res500->review?->payloadDisk)->toBeNull();

    $loaded500 = $reviewRepo->findActiveBySubject(SubjectKindCode::Procurement, $procurement->id, includeDemandLines: true);
    expect($loaded500)->not->toBeNull()
        ->and($loaded500?->demandLinesStorage)->toBe(PayloadStorageCode::Inline)
        ->and($loaded500?->demandLines)->toHaveCount(500);

    // 2. Повторная пересборка при том же source_package_fingerprint идемпотентна.
    $res500Repeat = $service->reconcileProcurement($procurement->id, overrideLedger: $ledger500);
    expect($res500Repeat->reusedExisting)->toBeTrue()
        ->and($res500Repeat->review?->id)->toBe($res500->review?->id);

    // 3. 501 строка -> уходит в AnalysisPayloadStore zstd S3 (demand_lines_storage = 2) и читается прозрачно!
    $ledger501 = reconcileSyntheticLedger($procurement->id, 501);
    $res501 = $service->reconcileProcurement($procurement->id, overrideLedger: $ledger501);

    expect($res501->review)->not->toBeNull()
        ->and($res501->reusedExisting)->toBeFalse()
        ->and($res501->review?->id)->not->toBe($res500->review?->id)
        ->and($res501->review?->demandLinesStorage)->toBe(PayloadStorageCode::S3)
        ->and($res501->review?->demandLinesCount)->toBe(501)
        ->and($res501->review?->payloadDisk)->toBe('intel_s3')
        ->and($res501->review?->payloadRef)->not->toBeNull();

    $s3Ref = (string) $res501->review?->payloadRef;
    Storage::disk('intel_s3')->assertExists($s3Ref);

    // В БД demand_lines_jsonb строго NULL, а прежний обзор помечен superseded.
    $rawRow = DB::connection('intel')->selectOne('SELECT demand_lines_storage, demand_lines_jsonb FROM intel_package_reviews WHERE id = ?', [$res501->review?->id]);
    expect($rawRow)->toBeObject();
    $rawRowAttrs = is_object($rawRow) ? get_object_vars($rawRow) : [];
    $rawStorage = $rawRowAttrs['demand_lines_storage'] ?? null;
    expect(is_numeric($rawStorage) ? (int) $rawStorage : -1)->toBe(2)
        ->and(array_key_exists('demand_lines_jsonb', $rawRowAttrs))->toBeTrue()
        ->and($rawRowAttrs['demand_lines_jsonb'])->toBeNull();

    $loaded501 = $reviewRepo->findActiveBySubject(SubjectKindCode::Procurement, $procurement->id, includeDemandLines: true);
    $loaded501Lines = $loaded501 !== null ? ($loaded501->demandLines ?? []) : [];
    expect($loaded501)->not->toBeNull()
        ->and($loaded501?->demandLinesStorage)->toBe(PayloadStorageCode::S3)
        ->and($loaded501Lines)->toHaveCount(501)
        ->and($loaded501Lines[500]['name'] ?? null)->toBe('Арматура запорная позиция 0501');

    // Серия последовательных/конкурентных пересборок всегда оставляет ровно 1 is_active = true.
    for ($round = 0; $round < 3; $round++) {
        $service->reconcileProcurement($procurement->id, forceRebuild: true, overrideLedger: $ledger501);
    }

    $activeScalar = DB::connection('intel')->scalar(
        'SELECT COUNT(*) FROM intel_package_reviews WHERE subject_kind_id = 1 AND subject_id = ? AND is_active = true',
        [$procurement->id],
    );
    $supersededScalar = DB::connection('intel')->scalar(
        'SELECT COUNT(*) FROM intel_package_reviews WHERE subject_kind_id = 1 AND subject_id = ? AND is_active = false AND superseded_at IS NOT NULL',
        [$procurement->id],
    );
    expect(is_numeric($activeScalar) ? (int) $activeScalar : -1)->toBe(1)
        ->and(is_numeric($supersededScalar) ? (int) $supersededScalar : -1)->toBeGreaterThanOrEqual(4);

    // Повреждение 1 байта в S3 вызывает PayloadIntegrityException при чтении.
    $corrupted = (string) Storage::disk('intel_s3')->get($s3Ref);
    $corrupted[strlen($corrupted) - 1] = chr((ord($corrupted[strlen($corrupted) - 1]) + 1) % 256);
    Storage::disk('intel_s3')->put($s3Ref, $corrupted);

    expect(fn () => $reviewRepo->findActiveBySubject(SubjectKindCode::Procurement, $procurement->id, includeDemandLines: true))
        ->toThrow(PayloadIntegrityException::class);
});

test('AC-2: конфликты missing_in_estimate, расхождение количества 10 vs 12 без усреднения, изоляция offer_example и операторский override с устареванием при смене версии', function (): void {
    $operator = User::factory()->create();
    $procurement = Procurement::factory()->create([
        'title' => 'Поставка насосного и электротехнического оборудования',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    // Смета ЛСР: насос К 80-50-200 в количестве 12 шт (нет частотного преобразователя VFD-15!).
    reconcileCreateEstimate($procurement, [
        [
            'name' => 'Насос центробежный К 80-50-200',
            'unit' => 'шт',
            'quantity' => '12',
            'code' => 'ОБ-80-50-200',
        ],
    ]);

    // ТЗ + Спецификация + marketplace_offer (Ozon) на дефицитный VFD-15 и kac на насос.
    $specDoc = reconcileCreateSynthesis($procurement, [
        [
            'role' => 'tech_spec',
            'fragment_span' => ['start_page' => 1, 'end_page' => 2],
            'schema' => TechSpecReview::SCHEMA_VERSION,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 2,
            'issues_count' => 0,
            'payload' => [
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'summary_text' => 'Требования ТЗ на насос и ПЧ',
                'active_claims' => [
                    [
                        'id' => 'tz_p1',
                        'item' => 'Частотный преобразователь VFD-15',
                        'code' => 'VFD-15',
                        'quantity' => '2',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'contractor',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'ТЗ п. 3.1',
                        'evidence' => [['fragment_id' => 'tz_p1', 'quote' => 'Поставить частотный преобразователь VFD-15 — 2 шт.']],
                    ],
                    [
                        'id' => 'tz_p2',
                        'item' => 'Насос центробежный К 80-50-200',
                        'code' => 'ОБ-80-50-200',
                        'quantity' => '10',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'contractor',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'Спецификация п. 1',
                        'evidence' => [['fragment_id' => 'tz_p2', 'quote' => 'Насос центробежный К 80-50-200 — 10 шт.']],
                    ],
                ],
            ],
        ],
        [
            'role' => 'marketplace_offer',
            'fragment_span' => ['start_page' => 3, 'end_page' => 3],
            'schema' => DocumentExtractionSchemaValidator::MARKETPLACE_OFFER_SECTION_SCHEMA,
            'status' => 'accepted',
            'null_reason' => null,
            'source_channel' => 'ozon',
            'prompt_version' => 'v1',
            'claims_count' => 1,
            'issues_count' => 0,
            'payload' => [
                'schema' => DocumentExtractionSchemaValidator::MARKETPLACE_OFFER_SECTION_SCHEMA,
                'items' => [
                    [
                        'id' => 'ozon_vfd_15',
                        'name' => 'Частотный преобразователь VFD-15',
                        'article' => 'VFD-15',
                        'role' => 'offer',
                        'demand_kind' => 'offer_example',
                        'quantity' => '2',
                        'unit_raw' => 'шт',
                        'price' => '45000.00',
                        'currency' => 'RUB',
                        'evidence' => [['fragment_id' => 'p3', 'quote' => 'Ozon: VFD-15 45 000 руб.']],
                    ],
                ],
            ],
        ],
    ], title: 'ТЗ и Озон.pdf', contentSeed: 'spec-v1');

    $service = app(PackageReconcileService::class);
    $result = $service->reconcileProcurement($procurement->id);

    expect($result->review)->not->toBeNull()
        ->and($result->review?->conflictsCount)->toBe(2);

    $decisionsByKind = [];
    foreach ($result->decisions as $decision) {
        if ($decision->conflictKind !== null) {
            $decisionsByKind[$decision->conflictKind] = $decision;
        }
    }

    // 1. missing_in_estimate: VFD-15 требуется в ТЗ, отсутствует в смете, marketplace_offer Ozon НЕ закрыл дефицит!
    expect($decisionsByKind)->toHaveKey(ConflictKind::MissingInEstimate->value);
    $missingDecision = $decisionsByKind[ConflictKind::MissingInEstimate->value];
    expect($missingDecision->status)->toBe(LinkDecisionStatus::Conflict)
        ->and($missingDecision->rightEvidenceRef)->toBeNull()
        ->and($missingDecision->questionText)->toContain('ТЗ п. 3.1')
        ->and($missingDecision->questionText)->toContain('VFD-15');

    // 2. quantity_mismatch: Спецификация 10 шт vs ЛСР 12 шт -> conflict БЕЗ усреднения (не 11!).
    expect($decisionsByKind)->toHaveKey(ConflictKind::QuantityMismatch->value);
    $qtyDecision = $decisionsByKind[ConflictKind::QuantityMismatch->value];
    expect($qtyDecision->status)->toBe(LinkDecisionStatus::Conflict)
        ->and($qtyDecision->leftEvidenceRef['value_si'] ?? null)->toBe('10')
        ->and($qtyDecision->rightEvidenceRef['value_si'] ?? null)->toBe('12')
        ->and($qtyDecision->questionText)->toContain('10')
        ->and($qtyDecision->questionText)->toContain('12')
        ->and($qtyDecision->questionText)->not->toContain('11');

    $reconciledItems = $result->review?->summaryJson['reconciled_items'] ?? [];
    $pumpSummary = null;
    if (is_array($reconciledItems)) {
        foreach ($reconciledItems as $item) {
            if (is_array($item) && ($item['link_key'] ?? null) === $qtyDecision->linkKey) {
                $pumpSummary = $item;
                break;
            }
        }
    }
    expect($pumpSummary)->toBeArray()
        ->and(is_array($pumpSummary) && array_key_exists('resolved_quantity', $pumpSummary))->toBeTrue()
        ->and(is_array($pumpSummary) ? $pumpSummary['resolved_quantity'] : 'missing')->toBeNull()
        ->and(is_array($pumpSummary) ? ($pumpSummary['delta_si'] ?? null) : null)->toBe('2');

    // 3. offer_example (Ozon) изолирован и НЕ суммируется с confirmed_supply_totals.
    $offerExamples = $result->review?->summaryJson['offer_examples'] ?? [];
    $firstOffer = is_array($offerExamples) && is_array($offerExamples[0] ?? null) ? $offerExamples[0] : [];
    expect($result->review?->summaryJson['confirmed_supply_totals'] ?? null)->toBe([])
        ->and($offerExamples)->toHaveCount(1)
        ->and($firstOffer['excluded_from_supply'] ?? null)->toBeTrue();

    // 4. Ручной override оператора: подтверждает связь по насосу (например, по разъяснению заказчика).
    $overridden = $service->applyOperatorOverride(
        packageReviewId: (string) $result->review?->id,
        linkKey: $qtyDecision->linkKey,
        overrideStatus: LinkDecisionStatus::Linked,
        operatorUserId: $operator->id,
        note: 'Подтверждено разъяснением заказчика №14: верное количество 12 шт.',
    );

    expect($overridden->status)->toBe(LinkDecisionStatus::Linked)
        ->and($overridden->operatorOverrideBy)->toBe($operator->id)
        ->and($overridden->overrideIsStale)->toBeFalse()
        ->and($overridden->operatorOverrideVersionsHash)->toBe($overridden->sourceVersionsHash);

    // 5. При пересборке с неизменными версиями источников override СОХРАНЯЕТСЯ активным!
    $rebuiltSameVersions = $service->reconcileProcurement($procurement->id, forceRebuild: true);
    $sameVersionDecision = app(LinkDecisionRepository::class)->findByKey(
        (string) $rebuiltSameVersions->review?->id,
        $qtyDecision->linkKey,
    );
    expect($sameVersionDecision)->not->toBeNull()
        ->and($sameVersionDecision?->status)->toBe(LinkDecisionStatus::Linked)
        ->and($sameVersionDecision?->operatorOverrideBy)->toBe($operator->id)
        ->and($sameVersionDecision?->overrideIsStale)->toBeFalse()
        ->and($rebuiltSameVersions->review?->conflictsCount)->toBe(1);

    // 6. При смене версии документа ТЗ/Спецификации (новая DocumentVersion) override помечается УСТАРЕВШИМ (stale)!
    reconcileCreateSynthesis($procurement, [
        [
            'role' => 'tech_spec',
            'fragment_span' => ['start_page' => 1, 'end_page' => 2],
            'schema' => TechSpecReview::SCHEMA_VERSION,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 2,
            'issues_count' => 0,
            'payload' => [
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'summary_text' => 'Обновлённая редакция ТЗ v2',
                'active_claims' => [
                    [
                        'id' => 'tz_p1',
                        'item' => 'Частотный преобразователь VFD-15',
                        'code' => 'VFD-15',
                        'quantity' => '2',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'contractor',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'ТЗ ред.2 п. 3.1',
                    ],
                    [
                        'id' => 'tz_p2',
                        'item' => 'Насос центробежный К 80-50-200',
                        'code' => 'ОБ-80-50-200',
                        'quantity' => '15',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'contractor',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'Спецификация ред.2 п. 1',
                    ],
                ],
            ],
        ],
    ], title: 'ТЗ и Озон.pdf', existingDocument: $specDoc['document'], contentSeed: 'spec-v2-changed');

    $rebuiltNewVersion = $service->reconcileProcurement($procurement->id);
    $staleDecision = app(LinkDecisionRepository::class)->findByKey(
        (string) $rebuiltNewVersion->review?->id,
        $qtyDecision->linkKey,
    );

    expect($staleDecision)->not->toBeNull()
        ->and($staleDecision?->overrideIsStale)->toBeTrue()
        ->and($staleDecision?->overrideStaleReason)->toBe('source_version_changed')
        ->and($staleDecision?->status)->toBe(LinkDecisionStatus::Conflict)
        ->and($staleDecision?->operatorOverrideBy)->toBe($operator->id)
        ->and($staleDecision?->sourceVersionsHash)->not->toBe($staleDecision?->operatorOverrideVersionsHash)
        ->and($rebuiltNewVersion->review?->conflictsCount)->toBe(2);
});

test('AC-2: многолотовая закупка обновляет intel_lot_profiles, сквозной пример S05 (contract_draft customer_supplied + schedule) и предложения Г2 (level_id=2) с 152-ФЗ takedown', function (): void {
    $procurement = Procurement::factory()->create([
        'title' => 'Многолотовая модернизация электрощитовых (Этаж 2 и Этаж 3)',
        'published_at' => CarbonImmutable::now('UTC'),
    ]);

    $lot1 = Lot::factory()->create([
        'procurement_id' => $procurement->id,
        'lot_number' => 1,
        'lot_guid' => 'LOT-GUID-001',
        'subject' => 'Лот 1 — Шкафы IP65 (Этаж 2)',
        'initial_price' => '450000.00',
        'currency' => 'RUB',
        'okpd2_code' => '27.12.31',
    ]);
    $lot2 = Lot::factory()->create([
        'procurement_id' => $procurement->id,
        'lot_number' => 2,
        'lot_guid' => 'LOT-GUID-002',
        'subject' => 'Лот 2 — Автоматика (Этаж 3)',
        'initial_price' => '320000.00',
        'currency' => 'RUB',
        'okpd2_code' => '27.12.32',
    ]);

    // Предварительно существующий профиль Лота 1 из H1b.2 — проверяем сохранение метаданных лота.
    $lotProfileRepo = app(LotProfileRepository::class);
    $lotProfileRepo->upsertProfilesFailOpen($procurement->id, [
        new LotProfileInput(
            procurementId: $procurement->id,
            lotId: $lot1->id,
            lotExternalKey: LotProfileInput::externalKeyForLot(1, 'LOT-GUID-001'),
            binding: LotProfileBindingCode::ExplicitLot,
            lotNumber: 1,
            title: 'Лот 1 — Шкафы IP65 (Этаж 2)',
            initialPrice: '450000.00',
            currency: 'RUB',
            status: 'published',
            okpd2Code: '27.12.31',
            observedAt: CarbonImmutable::now('UTC'),
            coverage: ['detail_synced' => true],
        ),
    ], pruneStale: false);

    // Смета: монтаж 3 шкафов IP65 на Этаже 2.
    reconcileCreateEstimate($procurement, [
        [
            'name' => 'Монтаж шкафов IP65',
            'unit' => 'шт',
            'quantity' => '3',
            'code' => 'ФЕРм-08-03',
            'attributes' => ['is_supply' => false, 'zone' => 'Этаж 2'],
        ],
    ], title: 'Смета_этаж_2.xlsx');

    // ТЗ + проект договора (`customer_supplied` для Этажа 2, `is_executed_fact = false`) + график (7 раб. дней после передачи).
    reconcileCreateSynthesis($procurement, [
        [
            'role' => 'tech_spec',
            'fragment_span' => ['start_page' => 1, 'end_page' => 1],
            'schema' => TechSpecReview::SCHEMA_VERSION,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 1,
            'issues_count' => 0,
            'payload' => [
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'active_claims' => [
                    [
                        'id' => 't1',
                        'item' => 'Заменить 3 шкафа IP65',
                        'object_ref' => 'Этаж 2',
                        'lot_id' => $lot1->id,
                        'quantity' => '3',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'unknown',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'ТЗ п. 2',
                    ],
                ],
            ],
        ],
        [
            'role' => 'contract_draft',
            'fragment_span' => ['start_page' => 2, 'end_page' => 2],
            'schema' => ContractDraftEnvelopeBuilder::CONTRACT_DRAFT_SECTION_SCHEMA,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 1,
            'issues_count' => 0,
            'payload' => [
                'schema' => ContractDraftEnvelopeBuilder::CONTRACT_DRAFT_SECTION_SCHEMA,
                'document_status' => 'draft',
                'is_executed_fact' => false,
                'terms' => [
                    [
                        'id' => 'c1',
                        'item' => 'Шкафы IP65',
                        'object_ref' => 'Этаж 2',
                        'lot_id' => $lot1->id,
                        'actor' => 'customer',
                        'clause_ref' => 'Проект договора п. 5',
                    ],
                ],
            ],
        ],
        [
            'role' => 'schedule',
            'fragment_span' => ['start_page' => 3, 'end_page' => 3],
            'schema' => ContractDraftEnvelopeBuilder::SCHEDULE_SECTION_SCHEMA,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 1,
            'issues_count' => 0,
            'payload' => [
                'schema' => ContractDraftEnvelopeBuilder::SCHEDULE_SECTION_SCHEMA,
                'schedule' => [
                    [
                        'id' => 'g1',
                        'stage_key' => 'stage_2',
                        'stage_label' => 'Монтаж шкафов IP65 (Этаж 2)',
                        'anchor_event' => 'передача оборудования заказчиком',
                        'duration_text' => '7 рабочих дней',
                        'start_date' => null,
                        'end_date' => null,
                        'clause_ref' => 'Приложение этап 2',
                    ],
                ],
            ],
        ],
    ], title: 'ТЗ_Договор_График_Лот1.pdf', lotId: $lot1->id);

    // Отдельный документ Лота 2 (содержит ПДн + позицию, отсутствующую в смете, которую затем отзовём по 152-ФЗ!).
    $lot2Doc = reconcileCreateSynthesis($procurement, [
        [
            'role' => 'tech_spec',
            'fragment_span' => ['start_page' => 1, 'end_page' => 1],
            'schema' => TechSpecReview::SCHEMA_VERSION,
            'status' => 'accepted',
            'null_reason' => null,
            'prompt_version' => 'v1',
            'claims_count' => 1,
            'issues_count' => 0,
            'payload' => [
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'active_claims' => [
                    [
                        'id' => 't_lot2',
                        'item' => 'Контроллер ПЛК-210 (контакт: ivanov@example.ru)',
                        'object_ref' => 'Этаж 3',
                        'lot_id' => $lot2->id,
                        'quantity' => '4',
                        'unit' => 'шт',
                        'role' => 'required',
                        'actor' => 'contractor',
                        'polarity' => 'affirmed',
                        'clause_ref' => 'ТЗ Лот 2 п. 1',
                    ],
                ],
            ],
        ],
    ], title: 'ТЗ_Лот2.pdf', lotId: $lot2->id);

    $service = app(PackageReconcileService::class);
    $sentenceRepo = app(PackageReviewSentenceRepository::class);

    $res = $service->reconcileProcurement($procurement->id);

    expect($res->review)->not->toBeNull()
        ->and($res->lotProfilesUpdated)->toBe(2)
        ->and($res->reviewSentencesWritten)->toBeGreaterThanOrEqual(3);

    // 1. Проверяем обновление intel_lot_profiles для обоих лотов и сохранность полей H1b.2.
    $profiles = $lotProfileRepo->findForProcurement($procurement->id);
    expect($profiles)->toHaveCount(2);

    $rawLot1Summary = $profiles[0]['summary_json'] ?? '{}';
    $rawLot1Coverage = $profiles[0]['coverage'] ?? '{}';
    $rawLot2Summary = $profiles[1]['summary_json'] ?? '{}';
    $lot1Summary = is_string($rawLot1Summary) ? json_decode($rawLot1Summary, true, 512, JSON_THROW_ON_ERROR) : [];
    $lot1Coverage = is_string($rawLot1Coverage) ? json_decode($rawLot1Coverage, true, 512, JSON_THROW_ON_ERROR) : [];
    $lot2Summary = is_string($rawLot2Summary) ? json_decode($rawLot2Summary, true, 512, JSON_THROW_ON_ERROR) : [];

    $lot1Review = is_array($lot1Summary) && is_array($lot1Summary['package_review'] ?? null) ? $lot1Summary['package_review'] : [];
    $lot2Review = is_array($lot2Summary) && is_array($lot2Summary['package_review'] ?? null) ? $lot2Summary['package_review'] : [];

    expect($profiles[0]['title'])->toBe('Лот 1 — Шкафы IP65 (Этаж 2)')
        ->and(is_array($lot1Coverage) ? ($lot1Coverage['detail_synced'] ?? null) : null)->toBeTrue()
        ->and(is_array($lot1Coverage) ? ($lot1Coverage['package_reconciled'] ?? null) : null)->toBeTrue()
        ->and($lot1Review['package_review_id'] ?? null)->toBe($res->review?->id)
        ->and($lot1Review['lot_linked_count'] ?? null)->toBe(1)
        ->and($lot1Review['lot_conflicts_count'] ?? null)->toBe(0)
        ->and($lot2Review['lot_conflicts_count'] ?? null)->toBe(1);

    // 2. Сквозной пример S05: шкафы IP65 помечены customer_supplied (исключены из поставки подрядчика),
    //    предложения Г2 (level_id = 2) записаны в intel_review_sentences, ПДн (email) отредактированы!
    expect($res->review?->summaryJson['confirmed_supply_totals'])->toBe([]);

    $sentences = $sentenceRepo->findForProcurement($procurement->id);
    $allSentenceText = implode("\n", array_column($sentences, 'text'));
    expect($sentences)->not->toBeEmpty()
        ->and(array_unique(array_column($sentences, 'level_id')))->toBe([2])
        ->and($allSentenceText)->toContain('шкаф')
        ->and($allSentenceText)->toContain('По проекту договора передаёт заказчик')
        ->and($allSentenceText)->toContain('7 рабочих дней')
        ->and($allSentenceText)->not->toContain('ivanov@example.ru')
        ->and($allSentenceText)->toContain('[EMAIL]');

    // 3. Негатив 152-ФЗ (точечный отзыв документа Лота 2): документ исключается из PackageReview и Г2!
    app(IntelArchiveTakedownService::class)->takedownDocumentVersion(
        procurementId: $procurement->id,
        documentVersionId: $lot2Doc['version']->id,
        reason: '152-FZ document takedown test',
        recordProcurementArchiveTakedown: false,
    );

    $afterDocTakedown = $service->reconcileProcurement($procurement->id);
    expect($afterDocTakedown->takedownBlocked)->toBeFalse()
        ->and($afterDocTakedown->excludedTakedownVersionsCount)->toBeGreaterThanOrEqual(1)
        ->and($afterDocTakedown->review?->conflictsCount)->toBe(0);

    $sentencesAfterDocTakedown = $sentenceRepo->findForProcurement($procurement->id);
    $textAfterDocTakedown = implode("\n", array_column($sentencesAfterDocTakedown, 'text'));
    expect($textAfterDocTakedown)->not->toContain('ПЛК-210')
        ->and($textAfterDocTakedown)->toContain('шкаф');

    // 4. Негатив 152-ФЗ (полный отзыв закупки в intel_archive_takedowns): PackageReview и level_id=2 заблокированы!
    app(IntelTakedownRepository::class)->recordTakedown($procurement->id, $lot2Doc['epoch_month'], '152-FZ full procurement takedown');
    $afterProcTakedown = $service->reconcileProcurement($procurement->id);

    expect($afterProcTakedown->takedownBlocked)->toBeTrue()
        ->and($afterProcTakedown->review)->toBeNull()
        ->and($afterProcTakedown->reviewSentencesWritten)->toBe(0)
        ->and($sentenceRepo->findForProcurement($procurement->id))->toBe([])
        ->and(app(PackageReviewRepository::class)->findActiveBySubject(SubjectKindCode::Procurement, $procurement->id))->toBeNull();
});
