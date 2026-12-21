<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Process\Diagnostics\ProcessHealthReadRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Storage\PartitionRepository;
use App\Services\PartitionCoverage;
use App\Services\Storage\OutboxPartitionPreDropHook;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

trait UnwrappedOutboxPartitionDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(UnwrappedOutboxPartitionDatabase::class);

test('AC-1: prc_process_outbox партиционирована по RANGE(created_at), созданы dedup/dead таблицы, индексы и [-1..+4d] партиции с fillfactor=75', function (): void {
    $parentKind = DB::scalar("SELECT relkind::text FROM pg_class WHERE oid = 'public.prc_process_outbox'::regclass");
    $pkDef = DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'public.prc_process_outbox'::regclass AND contype = 'p'");
    $partDef = DB::scalar("SELECT pg_get_partkeydef('public.prc_process_outbox'::regclass)");

    expect($parentKind)->toBe('p')
        ->and($partDef)->toBe('RANGE (created_at)')
        ->and($pkDef)->toBe('PRIMARY KEY (created_at, message_id)');

    // Проверка таблиц dedup и dead + их PK и индексов.
    expect(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dedup') IS NOT NULL"))->toBeTrue()
        ->and(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dead') IS NOT NULL"))->toBeTrue()
        ->and(DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'public.prc_process_outbox_dedup'::regclass AND contype = 'p'"))
        ->toBe('PRIMARY KEY (dedup_key)')
        ->and(DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'public.prc_process_outbox_dead'::regclass AND contype = 'p'"))
        ->toBe('PRIMARY KEY (message_id)');

    $indexes = collect(DB::select(
        "SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'prc_process_outbox'",
    ))->mapWithKeys(fn (object $row): array => [$row->indexname => $row->indexdef]);

    expect($indexes)->toHaveKeys([
        'prc_process_outbox_pkey',
        'prc_process_outbox_pending_idx',
        'prc_process_outbox_published_idx',
        'prc_process_outbox_quarantined_idx',
        'prc_process_outbox_pending_dedup_idx',
    ])
        ->and($indexes['prc_process_outbox_pending_dedup_idx'])->toEndWith('(dedup_key) WHERE (published_at IS NULL)');

    // Проверка отсутствия DEFAULT-партиции (обязательно для DETACH PARTITION ... CONCURRENTLY в PG19)
    // и покрытия дневными партициями [-1..+4d] с fillfactor=75 и autovacuum.
    $bounds = (new PartitionRepository)->attachedPartitionBounds('prc_process_outbox');
    expect($bounds)->not->toContain('DEFAULT');

    $today = Carbon::now('UTC')->startOfDay();
    $coverage = app(PartitionCoverage::class);
    for ($offset = -1; $offset <= 4; $offset++) {
        expect($coverage->hasCoverageFor('prc_process_outbox', $today->copy()->addDays($offset)->addHours(12)))->toBeTrue("offset={$offset}");
    }

    $childOptions = DB::select(<<<'SQL'
        SELECT c.relname, c.reloptions::text AS reloptions
        FROM pg_inherits i
        JOIN pg_class c ON c.oid = i.inhrelid
        WHERE i.inhparent = 'public.prc_process_outbox'::regclass
          AND c.relkind = 'r'
        SQL);
    expect($childOptions)->not->toBeEmpty();
    foreach ($childOptions as $child) {
        expect((string) $child->reloptions)
            ->toContain('fillfactor=75')
            ->toContain('autovacuum_vacuum_scale_factor=0.01');
    }
});

test('AC-2: дедупликация работает через границу суток (23:59 -> 00:01) для feeder_wake, work_wake и projection (SQLSTATE 23505)', function (): void {
    $today = Carbon::now('UTC')->startOfDay();
    $yesterdayLate = $today->copy()->subMinute(); // 23:59 UTC вчера
    $todayEarly = $today->copy()->addMinute();    // 00:01 UTC сегодня

    $eventId = new ProcessUuid((string) Str::uuid());
    $firstMsgId = new ProcessUuid((string) Str::uuid());
    $secondMsgId = new ProcessUuid((string) Str::uuid());
    $feederDedup = 'feed:cross-day:'.bin2hex(random_bytes(4));
    $workId = new WorkId(new ProcessUuid((string) Str::uuid()));
    $generation = new DeliveryGeneration(1);
    $outbox = app(OutboxRepository::class);

    try {
        // 1. Вчерашняя (23:59 UTC) запись в prc_process_outbox_dedup + prc_process_outbox.
        DB::transaction(function () use ($eventId, $firstMsgId, $yesterdayLate, $feederDedup, $workId, $generation): void {
            DB::insert(
                'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz), (?, ?::timestamptz), (?, ?::timestamptz)',
                [
                    'project:'.$eventId->value, $yesterdayLate->toIso8601String(),
                    $feederDedup, $yesterdayLate->toIso8601String(),
                    'wake:'.$workId->value->value.':'.$generation->value, $yesterdayLate->toIso8601String(),
                ],
            );
            DB::insert(
                "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at, created_at)
                 VALUES (?, ?, 'projection', ?::jsonb, 1, ?::timestamptz, ?::timestamptz),
                        (?, ?, 'feeder_wake', ?::jsonb, 1, ?::timestamptz, ?::timestamptz),
                        (?, ?, 'work_wake', ?::jsonb, 1, ?::timestamptz, ?::timestamptz)",
                [
                    $firstMsgId->value, 'project:'.$eventId->value, json_encode(['event_id' => $eventId->value], JSON_THROW_ON_ERROR), $yesterdayLate->toIso8601String(), $yesterdayLate->toIso8601String(),
                    (string) Str::uuid(), $feederDedup, json_encode(['lane_key' => 'download'], JSON_THROW_ON_ERROR), $yesterdayLate->toIso8601String(), $yesterdayLate->toIso8601String(),
                    (string) Str::uuid(), 'wake:'.$workId->value->value.':'.$generation->value, json_encode(['work_id' => $workId->value->value], JSON_THROW_ON_ERROR), $yesterdayLate->toIso8601String(), $yesterdayLate->toIso8601String(),
                ],
            );
        });

        // 2. Дубль feeder_wake на следующий день (00:01 UTC) ловится ON CONFLICT DO NOTHING (0 дублей).
        $coalesced = DB::select(
            'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz) ON CONFLICT (dedup_key) DO NOTHING RETURNING created_at',
            [$feederDedup, $todayEarly->toIso8601String()],
        );
        expect($coalesced)->toBe([])
            ->and(DB::table('prc_process_outbox')->where('dedup_key', $feederDedup)->count())->toBe(1);

        // Также проверяем штатный enqueueFeederWake coalescing в рамках одного 5-сек бакета.
        $lane = 'test_coalesce.lane';
        DB::transaction(function () use ($outbox, $lane): void {
            $outbox->enqueueFeederWake(new ProcessUuid((string) Str::uuid()), $lane);
            $outbox->enqueueFeederWake(new ProcessUuid((string) Str::uuid()), $lane);
        });
        expect(DB::table('prc_process_outbox')->where('dedup_key', 'like', 'feed:'.$lane.':%')->count())->toBe(1);

        // 3. Дубль enqueueProjection на следующий день даёт SQLSTATE 23505.
        $projectionSqlState = null;
        try {
            DB::transaction(function () use ($outbox, $secondMsgId, $eventId): void {
                $outbox->enqueueProjection($secondMsgId, $eventId);
            });
        } catch (QueryException $e) {
            $projectionSqlState = $e->errorInfo[0] ?? null;
        }
        expect($projectionSqlState)->toBe('23505')
            ->and(DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$eventId->value)->count())->toBe(1);

        // 4. Дубль enqueueWorkWake через границу суток также даёт SQLSTATE 23505.
        $wakeSqlState = null;
        try {
            DB::transaction(function () use ($outbox, $workId, $generation): void {
                $outbox->enqueueWorkWake(new ProcessUuid((string) Str::uuid()), $workId, $generation, StageCode::Download);
            });
        } catch (QueryException $e) {
            $wakeSqlState = $e->errorInfo[0] ?? null;
        }
        expect($wakeSqlState)->toBe('23505');
    } finally {
        DB::table('prc_process_outbox')->whereIn('dedup_key', ['project:'.$eventId->value, $feederDedup, 'wake:'.$workId->value->value.':'.$generation->value])->delete();
        DB::table('prc_process_outbox_dedup')->whereIn('dedup_key', ['project:'.$eventId->value, $feederDedup, 'wake:'.$workId->value->value.':'.$generation->value])->delete();
        DB::table('prc_process_outbox')->where('dedup_key', 'like', 'feed:test_coalesce.lane:%')->delete();
        DB::table('prc_process_outbox_dedup')->where('dedup_key', 'like', 'feed:test_coalesce.lane:%')->delete();
    }
});

test('AC-2: DROP дневной партиции с недоставленными (>72ч) переносит их в DLQ с алертом, чистит dedup и затем делает DETACH CONCURRENTLY + DROP', function (): void {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(5);
    $oldPartition = 'prc_process_outbox_'.$oldDay->format('Y_m_d');
    $publishedId = (string) Str::uuid();
    $unpublishedId = (string) Str::uuid();
    $publishedKey = 'dlq-test:published:'.$publishedId;
    $unpublishedKey = 'dlq-test:unpublished:'.$unpublishedId;

    $repo = new PartitionRepository;

    try {
        if (DB::scalar('SELECT to_regclass(?) IS NULL', [$oldPartition]) === true) {
            $repo->createDailyPartition('prc_process_outbox', $oldDay->toDateTimeImmutable());
        }

        $rowTime = $oldDay->copy()->addHours(6)->toIso8601String();
        DB::insert(
            'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz), (?, ?::timestamptz)',
            [$publishedKey, $rowTime, $unpublishedKey, $rowTime],
        );
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at, published_at, attempts, last_error_code, created_at)
             VALUES (?, ?, 'projection', '{\"event_id\":\"ok\"}'::jsonb, 1, ?::timestamptz, ?::timestamptz, 1, NULL, ?::timestamptz),
                    (?, ?, 'work_wake', '{\"work_id\":\"stuck\"}'::jsonb, 1, ?::timestamptz, NULL, 3, 'quarantined_stuck', ?::timestamptz)",
            [
                $publishedId, $publishedKey, $rowTime, $rowTime, $rowTime,
                $unpublishedId, $unpublishedKey, $rowTime, $rowTime,
            ],
        );

        Log::spy();

        $detachQueries = [];
        $detachTxLevels = [];
        DB::beforeExecuting(function (string $query) use (&$detachQueries, &$detachTxLevels, $oldPartition): void {
            if (str_contains($query, 'DETACH PARTITION') && str_contains($query, $oldPartition)) {
                $detachQueries[] = $query;
                $detachTxLevels[] = DB::transactionLevel();
            }
        });

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and($detachQueries)->toBe(["ALTER TABLE \"public\".\"prc_process_outbox\" DETACH PARTITION \"public\".\"{$oldPartition}\" CONCURRENTLY"])
            ->and($detachTxLevels)->toBe([0])
            ->and(DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$oldPartition]))->toBeFalse();

        // Недоставленное сообщение сохранено в DLQ (0 потерь), опубликованное не попало в DLQ.
        $dead = DB::table('prc_process_outbox_dead')->where('message_id', $unpublishedId)->first();
        expect($dead)->not->toBeNull()
            ->and($dead->dedup_key)->toBe($unpublishedKey)
            ->and($dead->kind)->toBe('work_wake')
            ->and((int) $dead->attempts)->toBe(3)
            ->and($dead->last_error_code)->toBe('quarantined_stuck')
            ->and($dead->source_partition)->toBe('public.'.$oldPartition)
            ->and(DB::table('prc_process_outbox_dead')->where('message_id', $publishedId)->exists())->toBeFalse();

        // Соответствующие ключи в prc_process_outbox_dedup синхронно очищены.
        expect(DB::table('prc_process_outbox_dedup')->whereIn('dedup_key', [$publishedKey, $unpublishedKey])->count())->toBe(0);

        // Алерт залогирован.
        Log::shouldHaveReceived('error')->atLeast()->once();

        // Идемпотентность повторного запуска hook и partitions:maintain.
        $hook = app(OutboxPartitionPreDropHook::class);
        $secondVerdict = $hook->verifyAndPrepareBeforeDetach(
            parentTable: 'prc_process_outbox',
            partitionName: 'public.'.$oldPartition,
            from: $oldDay->toDateTimeImmutable(),
            to: $oldDay->copy()->addDay()->toDateTimeImmutable(),
        );
        expect($secondVerdict->isAllowed())->toBeTrue()
            ->and(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::table('prc_process_outbox_dead')->where('message_id', $unpublishedId)->count())->toBe(1);
    } finally {
        DB::table('prc_process_outbox_dead')->whereIn('message_id', [$publishedId, $unpublishedId])->delete();
        DB::table('prc_process_outbox_dedup')->whereIn('dedup_key', [$publishedKey, $unpublishedKey])->delete();
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('AC-2: попытка DROP партиции моложе 48-72ч отклоняется OutboxPartitionPreDropHook даже при заниженном конфиге', function (): void {
    $today = Carbon::now('UTC')->startOfDay();
    $yesterday = $today->copy()->subDay();
    $twoDaysAgo = $today->copy()->subDays(2);
    $hook = app(OutboxPartitionPreDropHook::class);

    // 1. Партиция за вчерашний день (upper = today 00:00 -> моложе 72ч и моложе 48ч) отклоняется.
    $verdictYesterday = $hook->verifyAndPrepareBeforeDetach(
        parentTable: 'prc_process_outbox',
        partitionName: 'public.prc_process_outbox_'.$yesterday->format('Y_m_d'),
        from: $yesterday->toDateTimeImmutable(),
        to: $today->toDateTimeImmutable(),
    );
    expect($verdictYesterday->isBlocked())->toBeTrue()
        ->and($verdictYesterday->reason)->toBe('partition_younger_than_ttl');

    // 2. Партиция 2 дня назад (upper = yesterday 00:00 -> возраст ~24-47ч < 72ч) отклоняется.
    $verdictTwoDays = $hook->verifyAndPrepareBeforeDetach(
        parentTable: 'prc_process_outbox',
        partitionName: 'public.prc_process_outbox_'.$twoDaysAgo->format('Y_m_d'),
        from: $twoDaysAgo->toDateTimeImmutable(),
        to: $yesterday->toDateTimeImmutable(),
    );
    expect($verdictTwoDays->isBlocked())->toBeTrue()
        ->and($verdictTwoDays->reason)->toBe('partition_younger_than_ttl');

    // 3. Даже если в конфиге выставить retention_hours=12 (<48ч), жёсткий минимум MIN_TTL_HOURS=48 защищает партицию.
    $originalSpec = config('partitioning.tables.prc_process_outbox');
    try {
        Config::set('partitioning.tables.prc_process_outbox.retention_hours', 12);
        $verdictClamped = $hook->verifyAndPrepareBeforeDetach(
            parentTable: 'prc_process_outbox',
            partitionName: 'public.prc_process_outbox_'.$yesterday->format('Y_m_d'),
            from: $yesterday->toDateTimeImmutable(),
            to: $today->toDateTimeImmutable(),
        );
        expect($verdictClamped->isBlocked())->toBeTrue()
            ->and($verdictClamped->reason)->toBe('partition_younger_than_ttl');
    } finally {
        Config::set('partitioning.tables.prc_process_outbox', $originalSpec);
    }
});

test('AC-3: ProcessHealthReadRepository::deadTuples() агрегирует статистику дочерних партиций prc_process_outbox (не пустой 0)', function (): void {
    $ids = [];
    $keys = [];
    for ($i = 0; $i < 15; $i++) {
        $id = (string) Str::uuid();
        $key = 'dead-tuple-probe:'.$id;
        $ids[] = $id;
        $keys[] = $key;
        DB::table('prc_process_outbox')->insert([
            'message_id' => $id,
            'dedup_key' => $key,
            'kind' => 'projection',
            'payload' => '{}',
            'payload_schema_version' => 1,
            'available_at' => now()->toIso8601String(),
        ]);
    }

    // Создаём dead tuples в дочерней партиции сегодняшнего дня через UPDATE + DELETE.
    DB::table('prc_process_outbox')->whereIn('message_id', $ids)->update(['attempts' => 2]);
    DB::table('prc_process_outbox')->whereIn('message_id', $ids)->delete();

    // Сбрасываем буфер статистики PG текущего backend, чтобы pg_stat_user_tables увидел dead tuples сразу.
    DB::statement('SELECT pg_stat_force_next_flush()');
    DB::statement('SELECT pg_stat_clear_snapshot()');

    $rows = app(ProcessHealthReadRepository::class)->deadTuples();
    $byName = [];
    foreach ($rows as $row) {
        $byName[$row->string('relname')] = $row->int('n_dead_tup');
    }

    expect(array_keys($byName))->toBe(['prc_process_outbox', 'prc_process_work'])
        ->and($byName['prc_process_outbox'])->toBeGreaterThan(0);
});

test('конкурентность: атомарность work + transition + outbox + dedup в одной транзакции (commit и rollback)', function (): void {
    $eventId = new ProcessUuid((string) Str::uuid());
    $msgId = new ProcessUuid((string) Str::uuid());
    $workId = null;

    // 1. Rollback откатывает все 4 таблицы атомарно.
    try {
        DB::transaction(function () use ($eventId, $msgId, &$workId): void {
            $subject = LedgerFixtures::crawlBlock();
            $workId = LedgerFixtures::insertRawWork($subject['block']);
            DB::table('prc_process_transitions')->insert([
                'event_id' => $eventId->value,
                'entity_kind' => 'work',
                'work_id' => $workId->value,
                'entity_seq' => 1,
                'new_state' => 'ready',
                'actor_kind' => 'system',
                'schema_version' => 1,
            ]);
            app(OutboxRepository::class)->enqueueProjection($msgId, $eventId);

            throw new RuntimeException('force_rollback');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('force_rollback');
    }

    expect(DB::table('prc_process_work')->where('id', $workId->value)->exists())->toBeFalse()
        ->and(DB::table('prc_process_transitions')->where('event_id', $eventId->value)->exists())->toBeFalse()
        ->and(DB::table('prc_process_outbox')->where('message_id', $msgId->value)->exists())->toBeFalse()
        ->and(DB::table('prc_process_outbox_dedup')->where('dedup_key', 'project:'.$eventId->value)->exists())->toBeFalse();

    // 2. Commit сохраняет все 4 таблицы атомарно.
    $committedWork = null;
    $committedEvent = null;
    try {
        DB::transaction(function () use (&$committedWork, &$committedEvent): void {
            ['work' => $committedWork] = ProjectionFixtures::workInRun();
            $committedEvent = ProjectionFixtures::transition($committedWork, 'ready');
        });

        expect(DB::table('prc_process_transitions')->where('event_id', $committedEvent->value)->exists())->toBeTrue()
            ->and(DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$committedEvent->value)->exists())->toBeTrue()
            ->and(DB::table('prc_process_outbox_dedup')->where('dedup_key', 'project:'.$committedEvent->value)->exists())->toBeTrue();
    } finally {
        if ($committedEvent !== null) {
            DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$committedEvent->value)->delete();
            DB::table('prc_process_outbox_dedup')->where('dedup_key', 'project:'.$committedEvent->value)->delete();
            DB::table('prc_process_transitions')->where('event_id', $committedEvent->value)->delete();
        }
    }
});

test('конкурентность: 2 воркера (FOR UPDATE SKIP LOCKED) через границу суток (23:59/00:01 UTC) не получают одно сообщение дважды', function (): void {
    $today = Carbon::now('UTC')->startOfDay();
    $yesterdayLate = $today->copy()->subMinute(); // 23:59 UTC вчера
    $todayEarly = $today->copy()->addMinute();    // 00:01 UTC сегодня

    $createdIds = [];
    $createdKeys = [];

    foreach ([$yesterdayLate, $yesterdayLate->copy()->addSeconds(10), $todayEarly, $todayEarly->copy()->addSeconds(10)] as $idx => $ts) {
        $id = (string) Str::uuid();
        $key = 'cross-day-claim:'.$idx.':'.$id;
        $createdIds[] = $id;
        $createdKeys[] = $key;
        DB::insert(
            'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz)',
            [$key, $ts->toIso8601String()],
        );
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at, created_at)
             VALUES (?, ?, 'work_wake', ?::jsonb, 1, ?::timestamptz, ?::timestamptz)",
            [$id, $key, json_encode(['idx' => $idx], JSON_THROW_ON_ERROR), $today->copy()->subHours(2)->toIso8601String(), $ts->toIso8601String()],
        );
    }

    config(['database.connections.outbox_worker_2' => DB::connection()->getConfig()]);
    $worker2 = DB::connection('outbox_worker_2');
    $outbox = app(OutboxRepository::class);
    $token1 = ProcessUuid::random();
    $token2 = ProcessUuid::random();

    try {
        // Worker 1 захватывает 2 сообщения в открытой транзакции (держит FOR UPDATE локи).
        DB::beginTransaction();
        try {
            $claimed1 = $outbox->claim(OutboxKind::WorkWake, $token1, 2, 60);

            // Worker 2 параллельно выполняет тот же FOR UPDATE SKIP LOCKED SQL на втором соединении.
            $rows2 = $worker2->select(
                'WITH picked AS MATERIALIZED (
                     SELECT created_at, message_id FROM prc_process_outbox
                     WHERE kind = ? AND published_at IS NULL AND available_at <= clock_timestamp()
                       AND (claim_until IS NULL OR claim_until <= clock_timestamp())
                     ORDER BY available_at, message_id LIMIT ? FOR UPDATE SKIP LOCKED
                 ), claimed AS (
                     UPDATE prc_process_outbox o
                     SET claim_token = ?, claim_until = clock_timestamp() + make_interval(secs => ?), attempts = attempts + 1
                     FROM picked
                     WHERE o.created_at = picked.created_at AND o.message_id = picked.message_id
                     RETURNING o.created_at, o.message_id
                 )
                 SELECT created_at, message_id FROM claimed',
                [OutboxKind::WorkWake->value, 2, $token2->value, 60],
            );

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $ids1 = array_map(static fn (ClaimedOutboxMessage $m): string => $m->messageId->value, $claimed1);
        $ids2 = array_map(static fn (object $r): string => (string) $r->message_id, $rows2);

        expect($claimed1)->toHaveCount(2)
            ->and($ids2)->toHaveCount(2)
            ->and(array_intersect($ids1, $ids2))->toBe([])
            ->and(array_merge($ids1, $ids2))->toEqualCanonicalizing($createdIds);

        // Проверяем, что ClaimedOutboxMessage содержит createdAt и markPublished работает с partition pruning.
        foreach ($claimed1 as $msg) {
            expect($msg->createdAt)->not->toBe('')
                ->and($outbox->markPublished($msg))->toBeTrue();
        }
    } finally {
        DB::purge('outbox_worker_2');
        DB::table('prc_process_outbox')->whereIn('message_id', $createdIds)->delete();
        DB::table('prc_process_outbox_dedup')->whereIn('dedup_key', $createdKeys)->delete();
    }
});

test('конкурентность: DETACH CONCURRENTLY старой дневной партиции outbox не блокирует параллельные вставки в сегодняшнюю партицию', function (): void {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(6);
    $oldPartition = 'prc_process_outbox_'.$oldDay->format('Y_m_d');
    $hotId = (string) Str::uuid();
    $hotKey = 'hot-during-detach:'.$hotId;

    config(['database.connections.outbox_hot_writer' => DB::connection()->getConfig()]);
    $writer = DB::connection('outbox_hot_writer');
    $writer->statement("SET lock_timeout = '2s'");

    try {
        if (DB::scalar('SELECT to_regclass(?) IS NULL', [$oldPartition]) === true) {
            (new PartitionRepository)->createDailyPartition('prc_process_outbox', $oldDay->toDateTimeImmutable());
        }

        $insertedDuringDetach = false;
        DB::beforeExecuting(function (string $query) use (&$insertedDuringDetach, $oldPartition, $writer, $hotId, $hotKey, $today): void {
            if (! $insertedDuringDetach && str_contains($query, 'DETACH PARTITION') && str_contains($query, $oldPartition) && str_contains($query, 'CONCURRENTLY')) {
                $insertedDuringDetach = true;
                $nowIso = $today->copy()->addHours(3)->toIso8601String();
                $writer->insert(
                    'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz)',
                    [$hotKey, $nowIso],
                );
                $writer->insert(
                    "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at, created_at)
                     VALUES (?, ?, 'projection', '{}'::jsonb, 1, ?::timestamptz, ?::timestamptz)",
                    [$hotId, $hotKey, $nowIso, $nowIso],
                );
            }
        });

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and($insertedDuringDetach)->toBeTrue()
            ->and(DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$oldPartition]))->toBeFalse()
            ->and(DB::table('prc_process_outbox')->where('message_id', $hotId)->exists())->toBeTrue();
    } finally {
        DB::purge('outbox_hot_writer');
        DB::table('prc_process_outbox')->where('message_id', $hotId)->delete();
        DB::table('prc_process_outbox_dedup')->where('dedup_key', $hotKey)->delete();
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('откат down() восстанавливает unpartitioned prc_process_outbox с горячими строками и удаляет dedup/dead, а up() возвращает партиционирование', function (): void {
    $hotId = (string) Str::uuid();
    $hotKey = 'rollback-probe:'.$hotId;
    $nowIso = Carbon::now('UTC')->toIso8601String();

    /** @var object{up: callable, down: callable} $migration */
    $migration = require database_path('migrations/2026_12_21_110000_partition_prc_process_outbox.php');

    try {
        DB::insert(
            'INSERT INTO prc_process_outbox_dedup (dedup_key, created_at) VALUES (?, ?::timestamptz)',
            [$hotKey, $nowIso],
        );
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at, created_at)
             VALUES (?, ?, 'projection', '{}'::jsonb, 1, ?::timestamptz, ?::timestamptz)",
            [$hotId, $hotKey, $nowIso, $nowIso],
        );

        DB::transaction(static fn () => $migration->down());

        expect(DB::scalar("SELECT relkind::text FROM pg_class WHERE oid = 'public.prc_process_outbox'::regclass"))->toBe('r')
            ->and(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dedup') IS NOT NULL"))->toBeFalse()
            ->and(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dead') IS NOT NULL"))->toBeFalse()
            ->and(DB::table('prc_process_outbox')->where('message_id', $hotId)->exists())->toBeTrue();

        DB::transaction(static fn () => $migration->up());

        expect(DB::scalar("SELECT relkind::text FROM pg_class WHERE oid = 'public.prc_process_outbox'::regclass"))->toBe('p')
            ->and(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dedup') IS NOT NULL"))->toBeTrue()
            ->and(DB::scalar("SELECT to_regclass('public.prc_process_outbox_dead') IS NOT NULL"))->toBeTrue()
            ->and(DB::table('prc_process_outbox')->where('message_id', $hotId)->exists())->toBeTrue()
            ->and(DB::table('prc_process_outbox_dedup')->where('dedup_key', $hotKey)->exists())->toBeTrue();
    } finally {
        if (DB::scalar("SELECT relkind::text FROM pg_class WHERE oid = 'public.prc_process_outbox'::regclass") !== 'p') {
            DB::transaction(static fn () => $migration->up());
        }
        DB::table('prc_process_outbox')->where('message_id', $hotId)->delete();
        DB::table('prc_process_outbox_dedup')->where('dedup_key', $hotKey)->delete();
    }
});
