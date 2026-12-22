<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Authority\DaemonHeartbeatRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Daemons\DaemonLoop;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Daemons\ProjectorDaemon;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryCategory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

pest()->group('delivery-and-daemon-lifecycle');

test('проектор откладывает сбойное событие с растущей задержкой, обрабатывает соседа и на пятой попытке помещает событие в карантин', function (): void {
    $daemon = app(ProjectorDaemon::class);
    ['work' => $work] = ProjectionFixtures::workInRun();
    $daemon->tick();
    $broken = ProjectionFixtures::transition(work: $work, new: 'running', previous: 'admitted');
    $healthy = ProjectionFixtures::transition(work: $work, new: 'succeeded', previous: 'running');
    $message = DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$broken->value);
    DB::beforeExecuting(static function (string $query, array $bindings) use ($broken): void {
        if (str_starts_with($query, 'SELECT entity_kind FROM prc_process_transitions') && $bindings === [$broken->value]) {
            throw new RuntimeException('fixture projection failure');
        }
    });

    foreach ([1, 2, 4, 8] as $index => $delay) {
        $message->update(['available_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
        $before = DB::scalar('SELECT clock_timestamp()');
        $tick = $daemon->tick();
        $row = (clone $message)->sole();
        expect($tick->processed)->toBe($index === 0 ? 1 : 0)
            ->and($tick->errorCode)->toBeNull()
            ->and($row->attempts)->toBe($index + 1)
            ->and($row->last_error_code)->toBe('projection_apply_failed')
            ->and([$row->published_at, $row->claim_token, $row->claim_until])->toBe([null, null, null])
            ->and((clone $message)->whereRaw('available_at BETWEEN ?::timestamptz + make_interval(secs => ?) AND clock_timestamp() + make_interval(secs => ?)', [$before, $delay, $delay])->exists())->toBeTrue();
    }

    $message->update(['available_at' => DB::raw('clock_timestamp()')]);
    expect($daemon->tick()->errorCode)->toBe('outbox_quarantined');
    $row = (clone $message)->sole();
    expect($row->attempts)->toBe(5)
        ->and($row->apply_failures)->toBe(5)
        ->and($row->last_error_code)->toBe('quarantined_projection_apply_failed')
        ->and([$row->published_at, $row->claim_token, $row->claim_until])->toBe([null, null, null])
        ->and((clone $message)->whereRaw('available_at > clock_timestamp()')->exists())->toBeTrue()
        ->and(DB::table('prc_process_projection_receipts')->where('event_id', $healthy->value)->exists())->toBeTrue()
        ->and(DB::table('prc_process_incidents')->where('scope_key', 'outbox:projection')->where('evidence->event_id', $broken->value)->count())->toBe(1);
});

test('временный сбой БД прерывает тик проектора и освобождает всю оставшуюся пачку', function (): void {
    $outbox = app(OutboxRepository::class);
    $broken = LedgerFixtures::uuid();
    $first = LedgerFixtures::uuid();
    $second = LedgerFixtures::uuid();
    $outbox->enqueueProjection(messageId: $first, eventId: $broken);
    $outbox->enqueueProjection(messageId: $second, eventId: LedgerFixtures::uuid());
    $message = DB::table('prc_process_outbox')->where('message_id', $first->value);
    $message->update(['attempts' => 4, 'available_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
    $available = $message->value('available_at');
    $failure = new PDOException('fixture DB outage');
    $failure->errorInfo = ['08006'];
    DB::beforeExecuting(static function (string $query, array $bindings) use ($broken, $failure): void {
        if (str_starts_with($query, 'SELECT entity_kind FROM prc_process_transitions') && $bindings === [$broken->value]) {
            throw $failure;
        }
    });

    expect(fn () => app(ProjectorDaemon::class)->tick())->toThrow(PDOException::class, 'fixture DB outage');

    $batch = DB::table('prc_process_outbox')->whereIn('message_id', [$first->value, $second->value]);
    expect($message->value('attempts'))->toBe(5)
        ->and($message->value('apply_failures'))->toBe(0)
        ->and($message->value('available_at'))->toBe($available)
        ->and($batch->whereNull('published_at')->whereNull('claim_token')->whereNull('claim_until')->where('last_error_code', 'projection_apply_failed')->count())->toBe(2)
        ->and($outbox->quarantinedCount(OutboxKind::Projection))->toBe(0);
});

test('во время долгого тика сверки heartbeat обновляется между категориями и соблюдает интервал', function (): void {
    $policy = app(DaemonPolicy::class);
    $heartbeats = app(DaemonHeartbeatRepository::class);
    $instance = LedgerFixtures::uuid();
    $clock = new class implements ProcessClock
    {
        private int $now = 0;

        public function dbNow(): DbInstant
        {
            return new DbInstant(new DateTimeImmutable('2026-10-26T00:00:00Z'));
        }

        public function monotonicNs(): int
        {
            return $this->now;
        }

        public function sleep(Duration $duration): void
        {
            $this->now += $duration->nanos();
        }
    };
    $daemon = new ReconcileDaemon($policy);
    $updates = 0;
    $observed = [];
    DB::listen(static function (QueryExecuted $query) use (&$updates): void {
        if (str_starts_with($query->sql, 'UPDATE prc_process_daemon_heartbeats SET last_tick_at')) {
            $updates++;
        }
    });
    $slow = static function () use ($clock, $policy, $instance, $heartbeats, &$updates, &$observed): void {
        DB::table('prc_process_daemon_heartbeats')->where('instance_id', $instance->value)->update([
            'last_tick_at' => DB::raw("clock_timestamp() - interval '1 hour'"),
        ]);
        $clock->sleep(Duration::seconds($policy->liveSeconds + 1));
        $observed[] = [$heartbeats->health(DaemonKind::Reconcile, $policy->liveSeconds), $updates];
    };
    $inspect = static function () use ($heartbeats, $policy, &$updates, &$observed): void {
        $observed[] = [$heartbeats->health(DaemonKind::Reconcile, $policy->liveSeconds), $updates];
    };
    foreach (['slow' => $slow, 'inspect' => $inspect, 'inspect_again' => $inspect] as $name => $category) {
        $daemon->register(new class($name, $category) implements ReconcileCategory
        {
            public function __construct(private readonly string $name, private readonly Closure $category) {}

            public function name(): string
            {
                return $this->name;
            }

            public function reconcile(?Closure $heartbeat = null): int
            {
                ($this->category)();

                return 1;
            }
        });
    }

    $loop = new DaemonLoop(clock: $clock, heartbeats: $heartbeats, policy: $policy, memoryUsage: static fn (): int => 0);
    expect($loop->run(daemon: $daemon, instance: $instance, shouldStop: static function () use (&$observed): bool {
        return count($observed) >= 3;
    }))->toBe(DaemonLoop::STOP_SIGNAL)
        ->and($observed)->toBe([[DaemonHealth::Down, 0], [DaemonHealth::Healthy, 1], [DaemonHealth::Healthy, 1]])
        ->and($updates)->toBe(1);
});

test('при сбое producer и одной lane feeder одним обновлением подтверждает wakes здоровой lane', function (): void {
    ExecutionFixtures::authority([StageCode::Listing, StageCode::Prepare]);
    $work = ExecutionFixtures::listingWork();
    $outbox = app(OutboxRepository::class);
    $parent = LedgerFixtures::uuid();
    $child = LedgerFixtures::uuid();
    $failed = LedgerFixtures::uuid();
    $outbox->enqueueFeederWake(messageId: $failed, laneKey: 'prepare');
    $outbox->enqueueFeederWake(messageId: $parent, laneKey: 'acquisition');
    $outbox->enqueueFeederWake(messageId: $child, laneKey: 'acquisition.listing');
    $daemon = app(FeederDaemon::class);
    $daemon->registerProducer(new class implements ReconcileCategory
    {
        public function name(): string
        {
            return 'fixture_failed_producer';
        }

        public function reconcile(?Closure $heartbeat = null): int
        {
            throw new RuntimeException('fixture producer failure');
        }
    });
    DB::beforeExecuting(static function (string $query, array $bindings): void {
        if (str_contains($query, 'FROM prc_process_lanes l WHERE') && in_array('prepare', $bindings, true)) {
            throw new RuntimeException('fixture lane failure');
        }
    });
    $publishUpdates = [];
    DB::listen(static function (QueryExecuted $query) use (&$publishUpdates): void {
        if (str_starts_with($query->sql, 'UPDATE prc_process_outbox SET published_at')) {
            $publishUpdates[] = $query->sql;
        }
    });

    expect(fn () => $daemon->tick())->toThrow(RuntimeException::class, 'fixture producer failure');

    $waiting = DB::table('prc_process_outbox')->where('message_id', $failed->value)->sole();
    expect(ExecutionFixtures::work($work)->state)->toBe('admitted')
        ->and(DB::table('prc_process_outbox')->whereIn('message_id', [$parent->value, $child->value])->whereNotNull('published_at')->whereNull('claim_token')->whereNull('last_error_code')->count())->toBe(2)
        ->and([$waiting->published_at, $waiting->claim_token, $waiting->claim_until, $waiting->last_error_code])->toBe([null, null, null, 'feed_tick_failed'])
        ->and($publishUpdates)->toHaveCount(1)
        ->and(substr_count($publishUpdates[0], 'created_at = ?::timestamptz AND message_id = ? AND kind = ? AND claim_token = ?'))->toBe(2);
});

test('массовое освобождение выполняет один запрос и сохраняет чужой захват и опубликованную запись', function (): void {
    $outbox = app(OutboxRepository::class);
    $feeder = LedgerFixtures::uuid();
    $projection = LedgerFixtures::uuid();
    $stale = LedgerFixtures::uuid();
    $published = LedgerFixtures::uuid();
    $outbox->enqueueFeederWake(messageId: $feeder, laneKey: 'acquisition');
    foreach ([$projection, $stale, $published] as $message) {
        $outbox->enqueueProjection(messageId: $message, eventId: LedgerFixtures::uuid());
    }
    $claims = [
        ...$outbox->claim(kind: OutboxKind::FeederWake, token: LedgerFixtures::uuid(), limit: 10, claimSeconds: 30),
        ...$outbox->claim(kind: OutboxKind::Projection, token: LedgerFixtures::uuid(), limit: 10, claimSeconds: 30),
    ];
    foreach ($claims as $claim) {
        if ($claim->messageId->value === $published->value) {
            expect($outbox->markPublished($claim))->toBeTrue();
        }
    }
    $owner = LedgerFixtures::uuid();
    DB::table('prc_process_outbox')->where('message_id', $stale->value)->update(['claim_token' => $owner->value]);
    $releaseUpdates = [];
    DB::listen(static function (QueryExecuted $query) use (&$releaseUpdates): void {
        if (str_starts_with($query->sql, 'UPDATE prc_process_outbox SET claim_token')) {
            $releaseUpdates[] = $query->sql;
        }
    });

    $outbox->releaseClaims(messages: [], errorCode: 'fixture_release');
    $outbox->releaseClaims(messages: $claims, errorCode: 'fixture_release');

    $rows = DB::table('prc_process_outbox')->whereIn('message_id', [$feeder->value, $projection->value, $stale->value, $published->value])->get()->keyBy('message_id');
    foreach ([$feeder, $projection] as $id) {
        $row = $rows[$id->value];
        expect([$row->claim_token, $row->claim_until, $row->last_error_code])->toBe([null, null, 'fixture_release']);
    }
    expect($rows[$stale->value]->claim_token)->toBe($owner->value)
        ->and($rows[$stale->value]->last_error_code)->toBeNull()
        ->and($rows[$published->value]->published_at)->not->toBeNull()
        ->and($rows[$published->value]->last_error_code)->toBeNull()
        ->and($releaseUpdates)->toHaveCount(1)
        ->and(substr_count($releaseUpdates[0], 'created_at = ?::timestamptz AND message_id = ? AND kind = ? AND claim_token = ?'))->toBe(count($claims));
});

test('четыре отсрочки проекции не расходуют бюджет ошибок и старый токен не может записать ошибку', function (): void {
    ['work' => $work] = ProjectionFixtures::workInRun();
    $daemon = app(ProjectorDaemon::class);
    $daemon->tick();
    $event = ProjectionFixtures::transition($work, 'running', null, 'admitted');
    $outbox = app(OutboxRepository::class);
    $query = DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$event->value);
    for ($i = 0; $i < 4; $i++) {
        $claim = $outbox->claim(OutboxKind::Projection, LedgerFixtures::uuid(), 1, 30)[0];
        expect($outbox->defer($claim, 'projection_maintenance', 1))->toBeTrue();
        $query->update(['available_at' => DB::raw('clock_timestamp()')]);
    }
    expect($outbox->recordProjectionFailure($claim))->toBeNull()
        ->and($query->value('apply_failures'))->toBe(0);
    $fail = true;
    DB::beforeExecuting(static function (string $query, array $bindings) use (&$fail, $event): void {
        if ($fail && str_starts_with($query, 'SELECT entity_kind FROM prc_process_transitions') && $bindings === [$event->value]) {
            $fail = false;

            throw new RuntimeException('fixture application failure');
        }
    });
    expect($daemon->tick()->errorCode)->toBeNull();
    $row = (clone $query)->sole();
    expect([$row->attempts, $row->apply_failures, $row->last_error_code])->toBe([5, 1, 'projection_apply_failed']);
    $query->update(['available_at' => DB::raw('clock_timestamp()')]);
    expect($daemon->tick()->processed)->toBe(1)
        ->and($query->value('published_at'))->not->toBeNull()
        ->and($outbox->quarantinedCount(OutboxKind::Projection))->toBe(0);
});

test('после отката локального конфликта следующие категории выполняются на каждом тике, потеря соединения прерывает тик', function (): void {
    $daemon = new ReconcileDaemon(app(DaemonPolicy::class));
    $failure = new PDOException('fixture contention');
    $failure->errorInfo = ['55P03'];
    $daemon->register(new RecoveryCategory('contended', static function () use ($failure): int {
        return DB::transaction(static fn (): int => throw $failure);
    }));
    $daemon->register(new RecoveryCategory('later', static fn (): int => 3));

    foreach ([1, 2] as $pass) {
        $tick = $daemon->tick();
        expect([$tick->processed, $tick->errorCode])->toBe([3, 'reconcile_category_failed']);
    }

    $failure->errorInfo = ['08006'];
    expect(fn () => $daemon->tick())->toThrow(PDOException::class, 'fixture contention');
});

test('проектор при остановке освобождает хвост без потери карантина и подтверждённого события', function (): void {
    $outbox = app(OutboxRepository::class);
    $first = LedgerFixtures::uuid();
    $pending = LedgerFixtures::uuid();
    $outbox->enqueueProjection($first, LedgerFixtures::uuid());
    $outbox->enqueueProjection($pending, LedgerFixtures::uuid());
    $firstRow = DB::table('prc_process_outbox')->where('message_id', $first->value);
    $firstRow->update(['available_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
    $pendingRow = DB::table('prc_process_outbox')->where('message_id', $pending->value);
    $pendingRow->update(['last_error_code' => 'quarantined_projection_payload_invalid']);
    $heartbeat = static function (bool $interruptible = false) use ($firstRow): void {
        if ($interruptible && $firstRow->value('published_at') !== null) {
            throw new DaemonStopRequested(DaemonLoop::STOP_SIGNAL);
        }
    };
    $projector = app(ProjectorDaemon::class);

    expect(fn () => $projector->tick($heartbeat))->toThrow(DaemonStopRequested::class);
    $row = (clone $pendingRow)->sole();
    expect([$row->published_at, $row->claim_token, $row->claim_until, $row->last_error_code])->toBe([null, null, null, 'quarantined_projection_payload_invalid'])
        ->and($outbox->quarantinedCount(OutboxKind::Projection))->toBe(1)
        ->and($projector->tick()->processed)->toBe(1)
        ->and($outbox->quarantinedCount(OutboxKind::Projection))->toBe(0);
});

test('остановка между двумя ошибками feeder сохраняет первый карантин и освобождает остальные сообщения', function (): void {
    ExecutionFixtures::authority([StageCode::Listing]);
    $outbox = app(OutboxRepository::class);
    $outbox->enqueueFeederWake(LedgerFixtures::uuid(), 'absent.first');
    $outbox->enqueueFeederWake(LedgerFixtures::uuid(), 'absent.second');
    $heartbeat = static function (bool $interruptible = false) use ($outbox): void {
        if ($interruptible && $outbox->hasQuarantined(OutboxKind::FeederWake)) {
            throw new DaemonStopRequested(DaemonLoop::STOP_SIGNAL);
        }
    };
    $daemon = app(FeederDaemon::class);

    expect(fn () => $daemon->tick($heartbeat))->toThrow(DaemonStopRequested::class)
        ->and($outbox->quarantinedCount(OutboxKind::FeederWake))->toBe(1)
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->where('last_error_code', 'feed_stopped')
            ->whereNull('claim_token')->whereNull('published_at')->count())->toBe(1)
        ->and($daemon->tick()->errorCode)->toBe('outbox_quarantined')
        ->and($outbox->quarantinedCount(OutboxKind::FeederWake))->toBe(2);
});

test('отсрочка на время пересчёта сохраняет карантин до повторного применения проекции', function (): void {
    ['work' => $work] = ProjectionFixtures::workInRun();
    $projector = app(ProjectorDaemon::class);
    $projector->tick();
    $event = ProjectionFixtures::transition($work, 'running', null, 'admitted');
    $message = DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$event->value);
    $message->update(['last_error_code' => 'quarantined_projection_catalog_mismatch']);
    $state = DB::table('prc_process_projection_states')->where('projector_key', 'work_transitions');
    $state->update(['mode' => 'maintenance', 'maintenance_token' => LedgerFixtures::uuid()->value, 'maintenance_started_at' => DB::raw('clock_timestamp()')]);

    expect($projector->tick()->errorCode)->toBe('outbox_quarantined')
        ->and((clone $message)->value('last_error_code'))->toBe('quarantined_projection_catalog_mismatch');
    $state->update(['mode' => 'active', 'maintenance_token' => null, 'maintenance_started_at' => null]);
    $message->update(['available_at' => DB::raw('clock_timestamp()')]);
    expect($projector->tick()->errorCode)->toBeNull();
    $published = $message->sole();
    expect($published->published_at)->not->toBeNull()
        ->and($published->last_error_code)->toBeNull();
});

test('сверка проверяет сигнал остановки между категориями', function (): void {
    $daemon = new ReconcileDaemon(app(DaemonPolicy::class));
    $first = Mockery::mock(ReconcileCategory::class);
    $first->shouldReceive('name')->andReturn('first');
    $first->shouldReceive('reconcile')->once()->andReturn(1);
    $next = Mockery::mock(ReconcileCategory::class);
    $next->shouldReceive('name')->andReturn('next');
    $next->shouldNotReceive('reconcile');
    $daemon->register($first);
    $daemon->register($next);
    $polls = 0;
    $heartbeat = static function (bool $interruptible = false) use (&$polls): void {
        if ($interruptible && ++$polls === 2) {
            throw new DaemonStopRequested(DaemonLoop::STOP_SIGNAL);
        }
    };

    expect(fn () => $daemon->tick($heartbeat))->toThrow(DaemonStopRequested::class);
});
