<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Listing\ListingDetailReference;
use App\Dto\Procurement\Acquisition\Listing\ListingReceipt;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Repositories\Procurement\Crawler\RefreshRepository;
use App\Services\Procurement\Acquisition\Status\StatusRefreshHandler;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\DetailFixtures as F;
use Tests\Support\ProcessCore\DetailFixtureSource;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ListingFixtures;

pest()->group('listing-coverage', 'acquisition-operations');

test('DetailSnapshotRepository является единственным SQL writer prc_detail_snapshots, а ListingStoreRepository не содержит прямого INSERT', function (): void {
    $appDir = base_path('app');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir));
    $writers = [];

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = file_get_contents($file->getPathname());
        assert(is_string($contents));
        if (preg_match('/\bINSERT\s+INTO\s+"?prc_detail_snapshots"?\b/i', $contents) === 1) {
            $writers[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    sort($writers);

    $listingStoreSource = file_get_contents(base_path('app/Repositories/Procurement/Crawler/ListingStoreRepository.php'));
    assert(is_string($listingStoreSource));

    expect($writers)->toBe(['app/Repositories/Procurement/Crawler/DetailSnapshotRepository.php'])
        ->and(preg_match('/\bINSERT\s+INTO\s+"?prc_detail_snapshots"?\b/i', $listingStoreSource))->toBe(0)
        ->and(str_contains($listingStoreSource, 'prc_detail_snapshots'))->toBeFalse();
});

test('миграция устанавливает COMPRESSION lz4 на result_ref, добавляет nullable payload_hash (32 байта) и чисто откатывается down()/up()', function (): void {
    $attCompression = static fn (): string => (string) DB::selectOne(
        "SELECT attcompression::text AS c FROM pg_attribute WHERE attrelid = 'public.prc_detail_snapshots'::regclass AND attname = 'result_ref'",
    )->c;

    $hasPayloadHashColumn = static fn (): bool => DB::selectOne(
        "SELECT 1 AS found FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'prc_detail_snapshots' AND column_name = 'payload_hash'",
    ) !== null;

    expect($attCompression())->toBe('l')
        ->and($hasPayloadHashColumn())->toBeTrue();

    F::bind();
    $fixture = F::work(value: 'lz4-migration-check');
    $procurementId = $fixture['p']->id;

    // 1. Nullable payload_hash (NULL допустим для 482K существующих строк), но неверная длина (16 байт) отвергается CHECK.
    $legacyIntent = LedgerFixtures::uuid();
    $legacyRef = new ListingDetailReference(
        intentId: $legacyIntent,
        procurementId: $procurementId,
        fingerprint: ContentHash::of('fp-legacy-mig'),
        sourceRevision: 'rev-legacy',
        locator: new CursorEnvelope('eis.card', 1, 'cursor-legacy-mig'),
    );
    $legacyId = ListingStoreRepository::id('reference:'.$legacyIntent->value);
    DB::insert(
        "INSERT INTO prc_detail_snapshots (id, procurement_id, input_revision, part_key, completeness, result_ref, result_ref_schema_version, source_version, payload_hash, created_at)
         VALUES (?, ?, 1, ?, 'not_applicable', ?::jsonb, 1, ?, NULL, clock_timestamp())",
        [$legacyId->value, $procurementId, $legacyIntent->value.':reference', $legacyRef->json(), $legacyRef->sourceRevision],
    );

    $badHashState = LedgerFixtures::sqlState(function () use ($procurementId): void {
        DB::insert(
            "INSERT INTO prc_detail_snapshots (id, procurement_id, input_revision, part_key, completeness, result_ref, result_ref_schema_version, source_version, payload_hash, created_at)
             VALUES (?, ?, 1, 'bad-hash:part', 'complete', '{\"ok\":true}'::jsonb, 1, NULL, decode(?, 'hex'), clock_timestamp())",
            [LedgerFixtures::uuid()->value, $procurementId, str_repeat('ab', 16)],
        );
    });
    expect($badHashState)->toBe('23514');

    // 2. Откат down() сбрасывает payload_hash и compression default, не ломая читателей; повторный up() восстанавливает схему.
    $migration = require base_path('database/migrations/2026_12_20_120000_prc_detail_snapshots_compression_and_dedup.php');
    assert($migration instanceof Migration);

    try {
        DB::transaction(static fn () => $migration->down());

        expect($hasPayloadHashColumn())->toBeFalse()
            ->and($attCompression())->toBe('')
            ->and(app(ListingStoreRepository::class)->detailReference($legacyIntent)?->locator?->serializedPayload)
            ->toBe('cursor-legacy-mig')
            ->and(app(DetailSnapshotRepository::class)->findRequest($procurementId, $fixture['input']->intentId))
            ->not->toBeNull();
    } finally {
        if (! $hasPayloadHashColumn() || $attCompression() !== 'l') {
            DB::transaction(static fn () => $migration->up());
        }
    }

    expect($hasPayloadHashColumn())->toBeTrue()
        ->and($attCompression())->toBe('l')
        ->and(app(ListingStoreRepository::class)->detailReference($legacyIntent)?->locator?->serializedPayload)
        ->toBe('cursor-legacy-mig');
});

test('повтор идентичного payload (в т.ч. с переставленными ключами) — идемпотентный no-op, а конфликтный payload бросает LogicException без перезаписи', function (): void {
    F::bind();
    $fixture = F::work(value: 'key-order-idempotency');
    $procurementId = $fixture['p']->id;
    $repo = app(DetailSnapshotRepository::class);
    $tx = app(ProcessTransaction::class);

    $partKey = LedgerFixtures::uuid()->value.':1:attributes';
    $payloadA = '{"z":2,"a":{"second":20,"first":10},"list":[1,2,3]}';
    $payloadAPermuted = '{"list":[1,2,3],"a":{"first":10,"second":20},"z":2}';
    $payloadDifferent = '{"list":[1,2,3],"a":{"first":99,"second":20},"z":2}';

    expect(DetailSnapshotRepository::payloadHashHex($payloadA))
        ->toBe(DetailSnapshotRepository::payloadHashHex($payloadAPermuted))
        ->and(DetailSnapshotRepository::payloadHashHex($payloadA))
        ->not->toBe(DetailSnapshotRepository::payloadHashHex($payloadDifferent));

    // Первая запись вставляет строку с 32-байтным payload_hash.
    $first = $tx->run(fn (): bool => $repo->insert($procurementId, 1, $partKey, 'complete', $payloadA, 'rev-1'));
    expect($first)->toBeTrue();

    // Повтор с переставленными ключами — идемпотентный no-op, 1 строка в БД.
    $second = $tx->run(fn (): bool => $repo->insert($procurementId, 1, $partKey, 'complete', $payloadAPermuted, 'rev-1'));
    expect($second)->toBeFalse();

    $rows = DB::select(
        "SELECT encode(payload_hash, 'hex') AS hash_hex, octet_length(payload_hash) AS hash_len, result_ref::text AS ref
         FROM prc_detail_snapshots
         WHERE procurement_id = ? AND input_revision = 1 AND part_key = ?",
        [$procurementId, $partKey],
    );
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->hash_hex)->toBe(DetailSnapshotRepository::payloadHashHex($payloadA))
        ->and((int) $rows[0]->hash_len)->toBe(32);

    // Конфликтный payload для того же (procurement_id, input_revision, part_key) -> LogicException без перезаписи.
    expect(fn () => $tx->run(fn (): bool => $repo->insert($procurementId, 1, $partKey, 'complete', $payloadDifferent, 'rev-1')))
        ->toThrow(LogicException::class, 'Immutable detail checkpoint conflict.');

    $afterConflict = DB::selectOne(
        "SELECT encode(payload_hash, 'hex') AS hash_hex, result_ref = ?::jsonb AS unchanged
         FROM prc_detail_snapshots
         WHERE procurement_id = ? AND input_revision = 1 AND part_key = ?",
        [$payloadA, $procurementId, $partKey],
    );
    expect($afterConflict->hash_hex)->toBe(DetailSnapshotRepository::payloadHashHex($payloadA))
        ->and((bool) $afterConflict->unchanged)->toBeTrue();

    // Совместимость со старой строкой (payload_hash IS NULL): повтор идентичного JSON (с перестановкой ключей) — no-op, другой JSON — LogicException.
    $legacyPart = LedgerFixtures::uuid()->value.':1:legacy';
    DB::insert(
        "INSERT INTO prc_detail_snapshots (id, procurement_id, input_revision, part_key, completeness, result_ref, result_ref_schema_version, source_version, payload_hash, created_at)
         VALUES (?, ?, 1, ?, 'complete', ?::jsonb, 1, 'rev-old', NULL, clock_timestamp())",
        [ListingStoreRepository::id('snapshot:'.$procurementId.':1:'.$legacyPart)->value, $procurementId, $legacyPart, $payloadA],
    );

    expect($tx->run(fn (): bool => $repo->insert($procurementId, 1, $legacyPart, 'complete', $payloadAPermuted, 'rev-old')))
        ->toBeFalse();
    expect(fn () => $tx->run(fn (): bool => $repo->insert($procurementId, 1, $legacyPart, 'complete', $payloadDifferent, 'rev-old')))
        ->toThrow(LogicException::class, 'Immutable detail checkpoint conflict.');
});

test('skip-дубля по payload_hash пропускает неизменённые :published и :status, защищает :request и :reference, а DetailFinalizer и StatusFinalizer пишут payload_hash', function (): void {
    F::bind();
    $fixture = F::work(value: 'dedup-published-status-protect-request');
    $procurementId = $fixture['p']->id;
    $repo = app(DetailSnapshotRepository::class);
    $tx = app(ProcessTransaction::class);

    // 1. :published — повтор неизменённого payload (с переставленными ключами) под новым intent пропускается; изменённый payload записывается.
    $pub1 = LedgerFixtures::uuid()->value.':published';
    $pub2 = LedgerFixtures::uuid()->value.':published';
    $pub3 = LedgerFixtures::uuid()->value.':published';
    $pubPayload1 = '{"title":"Закупка","meta":{"stage":"Подача заявок","price":"100.00"}}';
    $pubPayload1Permuted = '{"meta":{"price":"100.00","stage":"Подача заявок"},"title":"Закупка"}';
    $pubPayload2 = '{"title":"Закупка","meta":{"stage":"Работа комиссии","price":"100.00"}}';

    expect($tx->run(fn (): bool => $repo->insert($procurementId, 1, $pub1, 'complete', $pubPayload1, 'rev-1')))->toBeTrue()
        ->and($tx->run(fn (): bool => $repo->insert($procurementId, 2, $pub2, 'complete', $pubPayload1Permuted, 'rev-1')))->toBeFalse()
        ->and(DB::table('prc_detail_snapshots')->where('procurement_id', $procurementId)->where('part_key', 'like', '%:published')->count())->toBe(1)
        ->and($tx->run(fn (): bool => $repo->insert($procurementId, 3, $pub3, 'complete', $pubPayload2, 'rev-2')))->toBeTrue()
        ->and(DB::table('prc_detail_snapshots')->where('procurement_id', $procurementId)->where('part_key', 'like', '%:published')->count())->toBe(2);

    // Конфликт на уже записанном (procurement_id, input_revision, part_key) для :published всё равно бросает LogicException!
    expect(fn () => $tx->run(fn (): bool => $repo->insert($procurementId, 1, $pub1, 'complete', $pubPayload2, 'rev-1')))
        ->toThrow(LogicException::class, 'Immutable detail checkpoint conflict.');

    // 2. :status — повтор неизменённого payload пропускается, изменённый записывается.
    $st1 = LedgerFixtures::uuid()->value.':status';
    $st2 = LedgerFixtures::uuid()->value.':status';
    $st3 = LedgerFixtures::uuid()->value.':status';
    $stPayload1 = '{"stage":"Подача заявок","title":"Закупка"}';
    $stPayload1Permuted = '{"title":"Закупка","stage":"Подача заявок"}';
    $stPayload2 = '{"stage":"Закупка завершена","title":"Закупка"}';

    expect($tx->run(fn (): bool => $repo->insert($procurementId, 1, $st1, 'complete', $stPayload1, 'rev-s1')))->toBeTrue()
        ->and($tx->run(fn (): bool => $repo->insert($procurementId, 2, $st2, 'complete', $stPayload1Permuted, 'rev-s1')))->toBeFalse()
        ->and(DB::table('prc_detail_snapshots')->where('procurement_id', $procurementId)->where('part_key', 'like', '%:status')->count())->toBe(1)
        ->and($tx->run(fn (): bool => $repo->insert($procurementId, 3, $st3, 'complete', $stPayload2, 'rev-s2')))->toBeTrue()
        ->and(DB::table('prc_detail_snapshots')->where('procurement_id', $procurementId)->where('part_key', 'like', '%:status')->count())->toBe(2);

    // 3. :request защищён — два разных intent с идентичным DetailRequest оба сохраняются и находятся через findRequest().
    $reqIntentA = LedgerFixtures::uuid();
    $reqIntentB = LedgerFixtures::uuid();
    $tx->run(function () use ($repo, $procurementId, $reqIntentA, $reqIntentB, $fixture): void {
        $repo->saveRequest($procurementId, 1, $reqIntentA, $fixture['request']);
        $repo->saveRequest($procurementId, 2, $reqIntentB, $fixture['request']);
    });

    expect($repo->findRequest($procurementId, $reqIntentA)?->identity->toArray())->toBe($fixture['request']->identity->toArray())
        ->and($repo->findRequest($procurementId, $reqIntentB)?->identity->toArray())->toBe($fixture['request']->identity->toArray())
        ->and(DB::table('prc_detail_snapshots')->where('procurement_id', $procurementId)->whereIn('part_key', [
            $reqIntentA->value.':request',
            $reqIntentB->value.':request',
        ])->count())->toBe(2);
});

test('DetailFinalizer и StatusFinalizer пишут 32-байтный payload_hash через унифицированный DetailSnapshotRepository', function (): void {
    F::bind();
    $e2e = F::work(value: 'finalizers-write-payload-hash');
    $repo = app(DetailSnapshotRepository::class);
    $snapshot = F::snapshot($e2e['request'], 'attributes');
    $detailLease = FinalizeFixtures::running($e2e['work']);
    app(WorkFinalizer::class)->finish(
        $detailLease,
        new StageSucceeded(new DetailResult($snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)),
    );

    DB::update('UPDATE prc_procurements SET next_status_due_at = clock_timestamp() WHERE id = ?', [$e2e['p']->id]);
    $statusWork = app(RefreshRepository::class)->scheduleStatus($e2e['p']->id) ?? throw new LogicException('Missing status work');
    $statusLease = FinalizeFixtures::running($statusWork);
    $statusHandler = new StatusRefreshHandler(
        app(RefreshRepository::class),
        $repo,
        new DetailFixtureSource([new DetailFetched($snapshot)], ['attributes']),
        new FetchOutcomeBridge,
    );
    $statusOutcome = $statusHandler->execute(F::input($statusWork), app(ExecutionContextFactory::class)->open($statusLease));
    app(WorkFinalizer::class)->finish($statusLease, $statusOutcome);

    $publishedRow = DB::selectOne(
        "SELECT octet_length(payload_hash) AS hash_len FROM prc_detail_snapshots WHERE procurement_id = ? AND part_key LIKE '%:published'",
        [$e2e['p']->id],
    );
    $statusRow = DB::selectOne(
        "SELECT octet_length(payload_hash) AS hash_len FROM prc_detail_snapshots WHERE procurement_id = ? AND part_key LIKE '%:status'",
        [$e2e['p']->id],
    );
    expect((int) $publishedRow->hash_len)->toBe(32)
        ->and((int) $statusRow->hash_len)->toBe(32);
});

test('ListingStoreRepository::detailReference() одинаково находит старые (payload_hash IS NULL) и новые :reference строки, а конфликт бросает LogicException', function (): void {
    F::bind();
    ListingFixtures::bind();

    $fixture = F::work(value: 'reference-compat-check');
    $procurement = $fixture['p'];
    $run = ListingFixtures::run(from: '2026-01-01', registry: $procurement->registry);

    $legacyIntent = LedgerFixtures::uuid();
    $legacyRef = new ListingDetailReference(
        intentId: $legacyIntent,
        procurementId: $procurement->id,
        fingerprint: ContentHash::of('fp-legacy-ref'),
        sourceRevision: 'rev-legacy-1',
        locator: new CursorEnvelope('eis.card', 1, 'legacy-locator'),
    );
    $legacyId = ListingStoreRepository::id('reference:'.$legacyIntent->value);

    // Старая строка :reference с payload_hash IS NULL.
    DB::insert(
        "INSERT INTO prc_detail_snapshots (id, procurement_id, input_revision, part_key, completeness, result_ref, result_ref_schema_version, source_version, payload_hash, created_at)
         VALUES (?, ?, 1, ?, 'not_applicable', ?::jsonb, 1, ?, NULL, clock_timestamp())",
        [$legacyId->value, $procurement->id, $legacyIntent->value.':reference', $legacyRef->json(), $legacyRef->sourceRevision],
    );

    // Новая строка :reference, записанная через ListingStoreRepository::receipt() -> DetailSnapshotRepository::storeReference().
    $newIntent = LedgerFixtures::uuid();
    $newRef = new ListingDetailReference(
        intentId: $newIntent,
        procurementId: $procurement->id,
        fingerprint: ContentHash::of('fp-new-ref'),
        sourceRevision: 'rev-new-1',
        locator: new CursorEnvelope('eis.card', 1, 'new-locator'),
    );
    $newId = ListingStoreRepository::id('reference:'.$newIntent->value);

    $listings = app(ListingStoreRepository::class);
    $snapshots = app(DetailSnapshotRepository::class);
    $tx = app(ProcessTransaction::class);

    $tx->run(function () use ($listings, $run, $newRef): void {
        $listings->receipt(
            $run['input'],
            new ListingReceipt(ContentHash::of('ids-ref'), [ContentHash::of('obs-ref')], 'complete', details: [$newRef]),
        );
    });

    // Обе строки читаются через ListingStoreRepository::detailReference() без потери совместимости ID.
    $readLegacy = $listings->detailReference($legacyIntent);
    $readNew = $listings->detailReference($newIntent);

    expect($readLegacy?->locator?->serializedPayload)->toBe('legacy-locator')
        ->and($readLegacy?->sourceRevision)->toBe('rev-legacy-1')
        ->and($readNew?->locator?->serializedPayload)->toBe('new-locator')
        ->and($readNew?->sourceRevision)->toBe('rev-new-1');

    // Проверяем deterministic ID и заполненный 32-байтный payload_hash на новой строке.
    $storedNew = DB::selectOne(
        "SELECT id, encode(payload_hash, 'hex') AS hash_hex, octet_length(payload_hash) AS hash_len
         FROM prc_detail_snapshots
         WHERE id = ?",
        [$newId->value],
    );
    expect($storedNew)->not->toBeNull()
        ->and($storedNew->id)->toBe($newId->value)
        ->and((int) $storedNew->hash_len)->toBe(32)
        ->and($storedNew->hash_hex)->toBe(DetailSnapshotRepository::payloadHashHex($newRef->json()));

    // Идемпотентный повтор storeReference() для старой и новой строки -> false (no-op).
    expect($tx->run(fn (): bool => $snapshots->storeReference($legacyRef)))->toBeFalse()
        ->and($tx->run(fn (): bool => $snapshots->storeReference($newRef)))->toBeFalse();

    // Конфликт на :reference (другой sourceRevision или locator) -> LogicException без перезаписи.
    $conflictingRef = new ListingDetailReference(
        intentId: $newIntent,
        procurementId: $procurement->id,
        fingerprint: ContentHash::of('fp-new-ref'),
        sourceRevision: 'rev-tampered',
        locator: new CursorEnvelope('eis.card', 1, 'new-locator'),
    );
    expect(fn () => $tx->run(fn (): bool => $snapshots->storeReference($conflictingRef)))
        ->toThrow(LogicException::class, 'Immutable listing detail reference conflict.');
    expect($listings->detailReference($newIntent)?->sourceRevision)->toBe('rev-new-1');
});

test('конкурентный ON CONFLICT для одного (procurement_id, input_revision, part_key) не бросает 23505 и верифицирует совпадение payload_hash/result_ref', function (): void {
    $result = ConcurrentTransactions::execute(<<<'PHP'
\Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
$registry = null;
$platform = null;
try {
    \Tests\Support\ProcessCore\DetailFixtures::bind();
    $platform = \App\Models\Procurement\Platform\Platform::query()->firstOrCreate(
        ['code' => 'eis'],
        ['name' => 'Единая информационная система', 'base_url' => 'https://zakupki.gov.ru', 'is_active' => true, 'is_public' => true],
    );
    $registry = \App\Models\Procurement\Platform\Registry::factory()->for($platform)->create();
    $fixture = \Tests\Support\ProcessCore\DetailFixtures::work($registry, value: 'concurrent-snapshot-dedup');
    $procurementId = $fixture['p']->id;

    $makeWorker = static function (int $procId, string $partKey, string $payload): string {
        $procExport = var_export($procId, true);
        $partExport = var_export($partKey, true);
        $payloadExport = var_export($payload, true);

        return <<<WORKER
            try {
                return \\Illuminate\\Support\\Facades\\DB::transaction(static function (): array {
                    \$pid = (int) \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
                    \$inserted = app(\\App\\Repositories\\Procurement\\Crawler\\DetailSnapshotRepository::class)->insert(
                        {$procExport},
                        1,
                        {$partExport},
                        'complete',
                        {$payloadExport},
                        'rev-conc',
                    );

                    return ['status' => 'ok', 'inserted' => \$inserted, 'pid' => \$pid];
                });
            } catch (\\LogicException \$e) {
                return ['status' => 'conflict', 'message' => \$e->getMessage()];
            }
            WORKER;
    };

    // 1. Два конкурентных процесса вставляют один и тот же (procurement_id, input_revision, part_key) с переставленными ключами JSON.
    $samePartKey = \Tests\Support\ProcessCore\LedgerFixtures::uuid()->value.':1:concurrent-same';
    $payloadA = '{"alpha":1,"nested":{"b":2,"a":1},"beta":"ok"}';
    $payloadB = '{"beta":"ok","nested":{"a":1,"b":2},"alpha":1}';

    $sameResults = \Tests\Support\Postgres\ConcurrentTransactions::concurrently([
        'worker_a' => $makeWorker($procurementId, $samePartKey, $payloadA),
        'worker_b' => $makeWorker($procurementId, $samePartKey, $payloadB),
    ]);

    $sameRow = \Illuminate\Support\Facades\DB::selectOne(
        "SELECT count(*) AS cnt, MIN(encode(payload_hash, 'hex')) AS hash_hex
         FROM prc_detail_snapshots
         WHERE procurement_id = ? AND input_revision = 1 AND part_key = ?",
        [$procurementId, $samePartKey],
    );

    // 2. Два конкурентных процесса вставляют один и тот же (procurement_id, input_revision, part_key) с РАЗНЫМИ payload.
    $conflictPartKey = \Tests\Support\ProcessCore\LedgerFixtures::uuid()->value.':1:concurrent-conflict';
    $conflictPayloadA = '{"value":"winner-a"}';
    $conflictPayloadB = '{"value":"winner-b"}';

    $conflictResults = \Tests\Support\Postgres\ConcurrentTransactions::concurrently([
        'worker_a' => $makeWorker($procurementId, $conflictPartKey, $conflictPayloadA),
        'worker_b' => $makeWorker($procurementId, $conflictPartKey, $conflictPayloadB),
    ]);

    $conflictRow = \Illuminate\Support\Facades\DB::selectOne(
        "SELECT count(*) AS cnt, MIN(encode(payload_hash, 'hex')) AS hash_hex
         FROM prc_detail_snapshots
         WHERE procurement_id = ? AND input_revision = 1 AND part_key = ?",
        [$procurementId, $conflictPartKey],
    );

    return [
        'same_results' => $sameResults,
        'same_count' => (int) $sameRow->cnt,
        'same_hash' => $sameRow->hash_hex,
        'expected_same_hash' => \App\Repositories\Procurement\Crawler\DetailSnapshotRepository::payloadHashHex($payloadA),
        'conflict_results' => $conflictResults,
        'conflict_count' => (int) $conflictRow->cnt,
        'conflict_hash' => $conflictRow->hash_hex,
        'hash_conflict_a' => \App\Repositories\Procurement\Crawler\DetailSnapshotRepository::payloadHashHex($conflictPayloadA),
        'hash_conflict_b' => \App\Repositories\Procurement\Crawler\DetailSnapshotRepository::payloadHashHex($conflictPayloadB),
    ];
} finally {
    \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
    \Illuminate\Support\Facades\DB::statement('TRUNCATE prc_procurements CASCADE');
    $registry?->delete();
    if ($platform?->wasRecentlyCreated) {
        $platform->delete();
    }
}
PHP);

    expect($result['same_results']['worker_a']['status'])->toBe('ok')
        ->and($result['same_results']['worker_b']['status'])->toBe('ok')
        ->and($result['same_results']['worker_a']['pid'])->not->toBe($result['same_results']['worker_b']['pid'])
        ->and([$result['same_results']['worker_a']['inserted'], $result['same_results']['worker_b']['inserted']])
        ->toEqualCanonicalizing([true, false])
        ->and($result['same_count'])->toBe(1)
        ->and($result['same_hash'])->toBe($result['expected_same_hash']);

    $statuses = [$result['conflict_results']['worker_a']['status'], $result['conflict_results']['worker_b']['status']];
    expect($statuses)->toEqualCanonicalizing(['ok', 'conflict']);

    $loser = $result['conflict_results']['worker_a']['status'] === 'conflict'
        ? $result['conflict_results']['worker_a']
        : $result['conflict_results']['worker_b'];
    $expectedWinnerHash = $result['conflict_results']['worker_a']['status'] === 'ok'
        ? $result['hash_conflict_a']
        : $result['hash_conflict_b'];

    expect($loser['message'])->toBe('Immutable detail checkpoint conflict.')
        ->and($result['conflict_count'])->toBe(1)
        ->and($result['conflict_hash'])->toBe($expectedWinnerHash);
});
