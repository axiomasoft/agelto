<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummary;
use App\Dto\Procurement\Acquisition\Listing\ListingResult;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use ControLlm\Errors\OperationDenied;
use App\Models\Procurement\Platform\Registry;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Repositories\Procurement\Crawler\RefreshRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ListingFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('acquisition-operations', 'document-processing');

test('RefreshRepository::due пропускает закупки с active/pending intent и без успешного шаблона, не допуская starvation', function (): void {
    DetailFixtures::bind();
    $registry = Registry::factory()->eis()->create();

    $p1 = DetailFixtures::work($registry, '0100000000000000001');
    $p2 = DetailFixtures::work($registry, '0100000000000000002');
    $p3 = DetailFixtures::work($registry, '0100000000000000003');

    // p1: завершаем detail, затем создаём активные detail + status_refresh intents (имитация застрявшей закупки).
    $snap1 = DetailFixtures::snapshot($p1['request'], 'attributes');
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($p1['work']),
        new StageSucceeded(new DetailResult($snap1, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );
    app(ProcessTransaction::class)->run(function () use ($p1): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: LedgerFixtures::uuid(),
            intentKey: LedgerFixtures::hash('p1-active-detail'),
            stage: StageCode::Detail,
            subject: new SubjectKey(SubjectKind::Procurement, $p1['p']->id),
            semanticPolicyHash: LedgerFixtures::hash('sem'),
            accessPolicyHash: LedgerFixtures::hash('acc'),
            cycleSeq: 2,
            expectedHeadGeneration: $p1['p']->fresh()->head_generation,
            state: IntentState::Active,
        );
        app(WorkStoreRepository::class)->storeIntent(
            id: LedgerFixtures::uuid(),
            intentKey: LedgerFixtures::hash('p1-active-status'),
            stage: StageCode::StatusRefresh,
            subject: new SubjectKey(SubjectKind::Procurement, $p1['p']->id),
            semanticPolicyHash: LedgerFixtures::hash('sem'),
            accessPolicyHash: LedgerFixtures::hash('acc'),
            cycleSeq: 1,
            expectedHeadGeneration: $p1['p']->fresh()->head_generation,
            state: IntentState::Active,
        );
    });
    DB::table('prc_operation_intents')->where('id', $p1['input']->intentId->value)
        ->update(['next_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
    DB::table('prc_procurements')->where('id', $p1['p']->id)
        ->update(['next_status_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);

    // p2: detail НЕ успешен (failed_item), хотя next_status_due_at и next_due_at просрочены.
    DB::table('prc_process_work')->where('id', $p2['work']->value->value)->update([
        'state' => 'failed_item',
        'reason_code' => 'source_invalid',
        'dispatch_claim_until' => null,
    ]);
    DB::table('prc_operation_intents')->where('id', $p2['input']->intentId->value)->update([
        'state' => 'terminal',
        'next_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'"),
    ]);
    DB::table('prc_procurements')->where('id', $p2['p']->id)
        ->update(['next_status_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);

    // p3: валидная закупка с успешным detail и просроченным рефрешем, но с большим p.id.
    $snap3 = DetailFixtures::snapshot($p3['request'], 'attributes');
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($p3['work']),
        new StageSucceeded(new DetailResult($snap3, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );
    DB::table('prc_operation_intents')->where('id', $p3['input']->intentId->value)
        ->update(['next_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
    DB::table('prc_procurements')->where('id', $p3['p']->id)
        ->update(['next_status_due_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);

    // При limit = 1 старый запрос ORDER BY p.id LIMIT 1 застрял бы на p1 и вернул 0 работ.
    $allocated = app(RefreshRepository::class)->due(1);

    expect($allocated)->toHaveCount(2);
    $procIds = DB::table('prc_process_work')
        ->whereIn('id', array_map(static fn (WorkId $w): string => $w->value->value, $allocated))
        ->pluck('procurement_id')
        ->unique()
        ->values()
        ->all();
    expect($procIds)->toBe([$p3['p']->id]);
});

test('pending detail intent при активации перепривязывает expected_head_generation и work_key без Superseded и без дубликатов', function (): void {
    ExecutionFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    DetailFixtures::bindLocal();
    ListingFixtures::bindLocal();

    $registry = Registry::factory()->eis()->create();
    $number = '0200000000000000001';
    $observed = new DateTimeImmutable('2026-01-01T10:00:00Z');

    // 1. Первый листинг создаёт закупку (head_generation = 1), active detail intent I1 и работу W1.
    $run1 = ListingFixtures::run(from: '2026-01-01', registry: $registry);
    ListingFixtures::finish($run1['work'], $run1['input'], ListingFixtures::page([ListingFixtures::summary($number, 'Title v1')]));

    $procurementId = (int) DB::table('prc_procurements')->where('source_identity_value', $number)->value('id');
    $w1Row = DB::table('prc_process_work')->where('stage', 'detail')->where('procurement_id', $procurementId)->sole();
    $w1 = new WorkId(new ProcessUuid($w1Row->id));
    $i1Id = (string) $w1Row->intent_id;

    // Захватываем lease на W1 (имитация уже идущего detail), до прихода свежего листинга.
    $w1Lease = FinalizeFixtures::running($w1);

    // 2. Пока W1 активен, приходит свежий листинг с новым fingerprint -> head_generation растёт,
    // создаётся pending detail intent I2 и работа W2 с expected_head_generation = 2.
    $run2 = ListingFixtures::run(from: '2026-01-01', registry: $registry);
    $summaryV2 = new ProcurementSummary(
        new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue($number)),
        'Title v2',
        'Подача заявок',
        new DateTimeImmutable('2026-01-01'),
        new DateTimeImmutable('2026-01-02'),
        ContentHash::of('Title v2'),
        initialPrice: '2000000.00',
        currency: 'RUB',
    );
    ListingFixtures::finish($run2['work'], $run2['input'], ListingFixtures::page([$summaryV2]));

    $w2Row = DB::table('prc_process_work')
        ->where('stage', 'detail')
        ->where('procurement_id', $procurementId)
        ->where('id', '<>', $w1->value->value)
        ->sole();
    $w2 = new WorkId(new ProcessUuid($w2Row->id));
    $i2Id = (string) $w2Row->intent_id;
    expect(DB::table('prc_operation_intents')->where('id', $i2Id)->value('state'))->toBe('pending');

    // 3. W1 финализируется (уходит в Superseded т.к. head изменился -> carry перепривязывает I1 на repinned работу),
    // затем repinned работа I1 завершается с новым title (head_generation растёт снова) и активирует I2!
    $identity = new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue($number));
    $snap1 = new ProcurementSnapshot($identity, 'Title v1 detail', 'Подача заявок', [], [], [], [], [
        new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('s1'), $observed),
    ]);
    $w1Completion = app(WorkFinalizer::class)->finish($w1Lease, new StageSucceeded(new DetailResult($snap1, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))));
    expect($w1Completion->status->value)->toBe('applied')
        ->and(DB::table('prc_process_work')->where('id', $w1->value->value)->value('state'))->toBe('superseded');

    $w1RepinnedRow = DB::table('prc_process_work')
        ->where('intent_id', $i1Id)
        ->where('state', 'ready')
        ->sole();
    $w1Repinned = new WorkId(new ProcessUuid($w1RepinnedRow->id));
    $snap1Repinned = new ProcurementSnapshot($identity, 'Title v2', 'Подача заявок', [], [], [], [], [
        new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('s1r'), $observed),
    ], extension: new EisDetailExtension(ikz: '261234567890123456789012345678901234'), initialPrice: '2000000.00');
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($w1Repinned),
        new StageSucceeded(new DetailResult($snap1Repinned, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );

    // После завершения I1: I2 должен стать active, а W2 — получить актуальный expected_head_generation.
    $currentHead = (int) DB::table('prc_procurements')->where('id', $procurementId)->value('head_generation');
    $w2Input = DetailFixtures::input($w2);
    expect(DB::table('prc_operation_intents')->where('id', $i2Id)->value('state'))->toBe('active')
        ->and((int) DB::table('prc_operation_intents')->where('id', $i2Id)->value('expected_head_generation'))->toBe($currentHead)
        ->and($w2Input)->toBeInstanceOf(DetailInput::class)
        ->and($w2Input->expectedHeadGeneration)->toBe($currentHead);

    // 4. Повторный проход листинга с тем же fingerprint (например, pass 2) НЕ должен создавать дубликат работы для I2!
    $run2Pass2 = ListingFixtures::run(from: '2026-01-01', registry: $registry);
    ListingFixtures::finish($run2Pass2['work'], $run2Pass2['input'], ListingFixtures::page([$summaryV2]));
    expect(DB::table('prc_process_work')->where('intent_id', $i2Id)->count())->toBe(1);

    // 5. Активированная W2 выполняется успешно (НЕ списывается в Superseded) и добавляет новый документ.
    $snap2 = new ProcurementSnapshot(
        $identity,
        'Title v2 final',
        'Подача заявок',
        [],
        [],
        [],
        [new DocumentReference($identity, 'doc-v2', 'Смета v2.xlsx', new SafeUrl('https://eis.test/doc-v2.xlsx'), new SourceDocumentKey('doc-v2', 1))],
        [
            new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('s2a'), $observed),
            new SnapshotPart('documents', Completeness::Complete, true, ContentHash::of('s2d'), $observed),
        ],
    );
    $w2Completion = app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($w2),
        new StageSucceeded(new DetailResult($snap2, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );
    expect($w2Completion->status->value)->toBe('applied')
        ->and(DB::table('prc_documents')->where('procurement_id', $procurementId)->count())->toBe(1);
});

test('AnalysisFeeder::reconcile преодолевает >50 заблокированных кандидатов и не допускает head-of-line starvation', function (): void {
    Storage::fake('local');
    PageRuntimeFixtures::prepared();
    $baseDocId = (int) DB::table('prc_documents')->soleValue('id');
    $baseVersion = DB::table('prc_document_versions')->where('document_id', $baseDocId)->sole();
    $baseRep = DB::table('prc_document_representations')->where('document_version_id', $baseVersion->id)->sole();
    $baseDoc = DB::table('prc_documents')->where('id', $baseDocId)->sole();

    $baseVersionHashHex = bin2hex(is_resource($baseVersion->content_hash) ? (string) stream_get_contents($baseVersion->content_hash) : (string) $baseVersion->content_hash);
    $baseRepHashHex = bin2hex(is_resource($baseRep->content_hash) ? (string) stream_get_contents($baseRep->content_hash) : (string) $baseRep->content_hash);
    $basePrepHashHex = bin2hex(is_resource($baseRep->preparation_recipe_hash) ? (string) stream_get_contents($baseRep->preparation_recipe_hash) : (string) $baseRep->preparation_recipe_hash);

    // Создаём ещё 55 подготовленных документов (всего 56): первые 55 отклоняются по OperationDenied,
    // 56-й (с самым большим version_id) должен быть подхвачен AnalysisFeeder::reconcile().
    $versionIds = [(int) $baseVersion->id];
    for ($i = 1; $i <= 55; $i++) {
        $docId = DB::table('prc_documents')->insertGetId([
            'uuid' => (string) Str::uuid7(),
            'procurement_id' => $baseDoc->procurement_id,
            'platform_id' => $baseDoc->platform_id,
            'external_id' => 'starve-doc-'.$i,
            'title' => sprintf('Документ %03d.pdf', $i),
            'extension' => 'pdf',
            'source_url' => 'https://eis.test/starve-'.$i.'.pdf',
            'status' => 'prepared',
            'head_generation' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $versionRow = (array) $baseVersion;
        unset($versionRow['id']);
        $versionRow['document_id'] = $docId;
        $versionRow['current_analysis_run_id'] = null;
        $versionRow['content_hash'] = DB::raw("decode('{$baseVersionHashHex}', 'hex')");
        $versionId = DB::table('prc_document_versions')->insertGetId($versionRow);
        DB::table('prc_documents')->where('id', $docId)->update(['current_version_id' => $versionId]);
        $repRow = (array) $baseRep;
        unset($repRow['id']);
        $repRow['document_version_id'] = $versionId;
        $repRow['content_hash'] = DB::raw("decode('{$baseRepHashHex}', 'hex')");
        $repRow['preparation_recipe_hash'] = DB::raw("decode('{$basePrepHashHex}', 'hex')");
        DB::table('prc_document_representations')->insert($repRow);
        $versionIds[] = $versionId;
    }

    $allowedVersionId = max($versionIds);
    $context = new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['budget' => 0]);

    $this->app->instance(AnalysisTargetSelector::class, new class($allowedVersionId, $context) implements AnalysisTargetSelector
    {
        public function __construct(
            private readonly int $allowedVersionId,
            private readonly PinnedLlmContext $context,
        ) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            if ($candidate->documentVersionId !== $this->allowedVersionId) {
                throw new OperationDenied('route_denied_for_document');
            }

            return $this->context;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            return $this->context;
        }
    });

    $created = app(AnalysisFeeder::class)->reconcile();

    expect($created)->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $allowedVersionId)->count())->toBe(1)
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(1);
});

test('same-day обновление с дневной точностью в CSV ЕИС сокращает next_due_at и запускает повторный detail для нового документа', function (): void {
    ExecutionFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    DetailFixtures::bindLocal();
    ListingFixtures::bindLocal();

    $registry = Registry::factory()->eis()->create();
    $number = '0300000000000000001';
    $identity = new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue($number));

    // Дата обновления = сегодня с дневной точностью (updatedBefore = завтра 00:00 UTC).
    $todayStart = new DateTimeImmutable('today 00:00:00 UTC');
    $tomorrowStart = $todayStart->modify('+1 day');
    $observedNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $sameDaySummary = new ProcurementSummary(
        $identity,
        'Капитальный ремонт школы',
        'Подача заявок',
        $todayStart,
        $todayStart,
        ContentHash::of('same-day-csv-row'),
        initialPrice: '5000000.00',
        currency: 'RUB',
        updatedAtDayPrecision: true,
        updatedBefore: $tomorrowStart,
    );

    // 1. Первый свежий листинг обнаруживает закупку и создаёт detail.
    $run1 = ListingFixtures::run(from: $todayStart->format('Y-m-d'), registry: $registry);
    $lease1 = FinalizeFixtures::running($run1['work']);
    app(WorkFinalizer::class)->finish(
        $lease1,
        new StageSucceeded(new ListingResult(
            app(ListingStoreRepository::class)->task($run1['input']),
            ListingFixtures::page([$sameDaySummary]),
            observedAt: $observedNow,
        )),
    );

    $procurementId = (int) DB::table('prc_procurements')->where('source_identity_value', $number)->value('id');
    $detailWorkRow = DB::table('prc_process_work')->where('stage', 'detail')->where('procurement_id', $procurementId)->sole();
    $detailWork = new WorkId(new ProcessUuid($detailWorkRow->id));
    $detailIntentId = (string) $detailWorkRow->intent_id;

    // 2. Первый detail завершается (пока без нового документа): next_due_at должен быть ~1 час (sameDayDetailSeconds), а не 24 часа.
    $snap1 = new ProcurementSnapshot($identity, 'Капитальный ремонт школы', 'Подача заявок', [], [], [], [], [
        new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('sd1a'), $observedNow),
        new SnapshotPart('documents', Completeness::CompleteEmpty, true, ContentHash::of('sd1d'), $observedNow),
    ]);
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($detailWork),
        new StageSucceeded(new DetailResult($snap1, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );

    $secondsUntilDue = (float) DB::selectOne(
        'SELECT EXTRACT(EPOCH FROM (next_due_at - clock_timestamp())) AS sec FROM prc_operation_intents WHERE id = ?',
        [$detailIntentId],
    )->sec;
    expect($secondsUntilDue)->toBeGreaterThan(3000.0)->toBeLessThan(3700.0);

    // 3. Повторный проход листинга сразу (спустя 0 мин, pass 2) НЕ делает detail немедленно просроченным.
    $run2 = ListingFixtures::run(from: $todayStart->format('Y-m-d'), registry: $registry);
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($run2['work']),
        new StageSucceeded(new ListingResult(
            app(ListingStoreRepository::class)->task($run2['input']),
            ListingFixtures::page([$sameDaySummary]),
            observedAt: $observedNow,
        )),
    );
    expect(app(RefreshRepository::class)->scheduleDetail($procurementId))->toBeNull();

    // 4. Прошло >1 часа в тот же день: на ЕИС добавили документ, цена/этап/дата в CSV не изменились.
    DB::table('prc_process_work')->where('id', $detailWork->value->value)
        ->update(['updated_at' => DB::raw("clock_timestamp() - interval '2 hours'")]);
    DB::table('prc_operation_intents')->where('id', $detailIntentId)
        ->update(['next_due_at' => DB::raw("clock_timestamp() + interval '20 hours'")]);

    $run3 = ListingFixtures::run(from: $todayStart->format('Y-m-d'), registry: $registry);
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($run3['work']),
        new StageSucceeded(new ListingResult(
            app(ListingStoreRepository::class)->task($run3['input']),
            ListingFixtures::page([$sameDaySummary]),
            observedAt: $observedNow,
        )),
    );

    // RefreshRepository::due() немедленно планирует повторный detail!
    $refreshWork = app(RefreshRepository::class)->scheduleDetail($procurementId);
    expect($refreshWork)->not->toBeNull();

    // Повторный detail забирает новый документ -> в системе появляется документ.
    $snap2 = new ProcurementSnapshot(
        $identity,
        'Капитальный ремонт школы',
        'Подача заявок',
        [],
        [],
        [],
        [new DocumentReference($identity, 'same-day-doc-1', 'Локальная смета.xlsx', new SafeUrl('https://eis.test/smeta.xlsx'), new SourceDocumentKey('same-day-doc-1', 1))],
        [
            new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('sd2a'), $observedNow),
            new SnapshotPart('documents', Completeness::Complete, true, ContentHash::of('sd2d'), $observedNow),
        ],
    );
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($refreshWork),
        new StageSucceeded(new DetailResult($snap2, new DetailProgress, SnapshotConsistency::SourceRevisionVerified, new DateTimeImmutable('now', new DateTimeZone('UTC')))),
    );
    expect(DB::table('prc_documents')->where('procurement_id', $procurementId)->where('external_id', 'same-day-doc-1')->count())->toBe(1);
});
