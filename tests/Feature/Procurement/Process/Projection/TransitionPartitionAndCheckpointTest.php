<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Projection\ProjectionApplyStatus;
use App\Enums\Procurement\Process\Projection\RebuildStatus;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRetentionRepository;
use App\Repositories\Storage\PartitionRepository;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Process\Projection\MetricProjector;
use App\Services\Procurement\Process\Projection\ProjectionCheckpointer;
use App\Services\Procurement\Process\Projection\ProjectionRebuilder;
use App\Services\Procurement\Process\Projection\ProjectionRegistry;
use App\Services\Storage\ProjectionReceiptsPreDropHook;
use App\Services\Storage\TransitionsPartitionPreDropHook;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures as Fixture;

pest()->group('platform-metrics-projection', 'projection-retention', 'partitioning');

trait UnwrappedTransitionPartitionDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(UnwrappedTransitionPartitionDatabase::class);

function resetTransitionPartitionTables(): void
{
    DB::statement('TRUNCATE TABLE prc_process_projection_checkpoints, prc_process_metric_totals, prc_process_projection_receipts, prc_process_projection_states, prc_process_run_work, prc_process_transitions, prc_process_outbox, prc_process_outbox_dedup, prc_process_outbox_dead, prc_process_work, prc_crawl_blocks, prc_crawl_runs, prc_process_runs, prc_control_scopes RESTART IDENTITY CASCADE');
}

beforeEach(function (): void {
    resetTransitionPartitionTables();
});

afterEach(function (): void {
    resetTransitionPartitionTables();
    // Гарантируем восстановление стартовых партиций после DETACH/DROP-тестов.
    $monthStart = Carbon::now('UTC')->startOfMonth();
    app(PartitionCoverage::class)->ensure(
        'prc_process_transitions',
        $monthStart->copy()->subMonthsNoOverflow(3),
        $monthStart->copy()->addMonthsNoOverflow(4),
        PartitionCoverage::INTERVAL_MONTHLY,
    );
    $dayStart = Carbon::now('UTC')->startOfDay();
    app(PartitionCoverage::class)->ensure(
        'prc_process_projection_receipts',
        $dayStart->copy()->subDays(7),
        $dayStart->copy()->addDays(5),
        PartitionCoverage::INTERVAL_DAILY,
    );
});

function tpSeedEventAt(
    WorkId $work,
    string $newState,
    Carbon $occurredAt,
    ?string $previousState = null,
    bool $apply = true,
    bool $publishOutbox = true,
    ?int $seq = null,
    ?string $reasonCode = null,
): ProcessUuid {
    $utc = $occurredAt->copy()->utc();
    $coverage = app(PartitionCoverage::class);
    $coverage->ensureMonths('prc_process_transitions', [$utc]);
    $coverage->ensureDays('prc_process_projection_receipts', [$utc]);
    $coverage->ensureDays('prc_process_outbox', [$utc]);

    $eventId = LedgerFixtures::uuid();
    DB::transaction(static function () use ($work, $eventId, $newState, $previousState, $seq, $reasonCode): void {
        $nextSeq = $seq ?? ((int) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->max('entity_seq') + 1);

        app(TransitionRepository::class)->recordWork(new TransitionData(
            eventId: $eventId,
            projectionMessageId: LedgerFixtures::uuid(),
            entityId: $work->value,
            entitySeq: $nextSeq,
            previousState: $previousState,
            newState: $newState,
            reasonCode: $reasonCode,
            actor: ActorKind::System,
            generation: 1,
        ));
    });

    DB::table('prc_process_transitions')
        ->where('event_id', $eventId->value)
        ->update(['occurred_at' => $utc->toIso8601String()]);

    DB::table('prc_process_outbox')
        ->where('dedup_key', 'project:'.$eventId->value)
        ->update([
            'created_at' => $utc->toIso8601String(),
            'available_at' => $utc->toIso8601String(),
        ]);

    if ($apply) {
        app(MetricProjector::class)->apply($eventId);
    }

    if ($publishOutbox) {
        DB::table('prc_process_outbox')
            ->where('dedup_key', 'project:'.$eventId->value)
            ->update(['published_at' => $utc->copy()->addSecond()->toIso8601String()]);
    }

    return $eventId;
}

function tpCheckpointAllAt(Carbon $coveredUntil): void
{
    $coveredUntilIso = $coveredUntil->copy()->utc()->toIso8601String();
    $checkpointer = app(ProjectionCheckpointer::class);
    foreach (array_keys(app(ProjectionRegistry::class)->all()) as $projectorKey) {
        $result = $checkpointer->takeCheckpoint($projectorKey, safetyMargin: 60, coveredUntil: $coveredUntilIso);
        expect($result['status'])->toBeIn(['created', 'noop'], $projectorKey.': '.($result['reason'] ?? 'ok'));
    }
}

test('схема: prc_process_transitions и prc_process_projection_receipts партиционированы, occurred_idx удалён, ON DELETE RESTRICT снят', function (): void {
    $transitionsRel = DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_transitions'::regclass");
    $receiptsRel = DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_projection_receipts'::regclass");

    expect($transitionsRel?->relkind)->toBe('p')
        ->and($receiptsRel?->relkind)->toBe('p');

    $transitionsPk = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = 'public.prc_process_transitions'::regclass AND contype = 'p'");
    $receiptsPk = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = 'public.prc_process_projection_receipts'::regclass AND contype = 'p'");

    expect($transitionsPk?->def)->toBe('PRIMARY KEY (occurred_at, event_id)')
        ->and($receiptsPk?->def)->toBe('PRIMARY KEY (projector_key, event_occurred_at, event_id)');

    $fkToTransitions = DB::selectOne(
        "SELECT conname FROM pg_constraint WHERE conrelid = 'public.prc_process_projection_receipts'::regclass AND confrelid = 'public.prc_process_transitions'::regclass AND contype = 'f'",
    );
    expect($fkToTransitions)->toBeNull();

    $indexes = collect(DB::select(
        "SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'prc_process_transitions'",
    ))->mapWithKeys(static fn (object $row): array => [$row->indexname => $row->indexdef]);

    expect($indexes->has('prc_process_transitions_occurred_idx'))->toBeFalse()
        ->and($indexes['prc_process_transitions_work_seq_unique'])->toContain('(work_id, entity_seq, occurred_at)')
        ->and($indexes['prc_process_transitions_run_seq_unique'])->toContain('(run_id, entity_seq, occurred_at)')
        ->and($indexes['prc_process_transitions_control_seq_unique'])->toContain('(control_id, entity_seq, occurred_at)')
        ->and($indexes['prc_process_transitions_incident_seq_unique'])->toContain('(incident_id, entity_seq, occurred_at)');
});

test('негатив: pre-DROP hooks блокируют DROP партиций transitions и receipts при checkpoint.covered_until < partition.upper_bound и моложе TTL', function (): void {
    Storage::fake('transitions_archive_test');
    Config::set('partitioning.cold_archive.transitions.disk', 'transitions_archive_test');

    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun());
    $oldMonth = Carbon::now('UTC')->startOfMonth()->subMonthsNoOverflow(5);
    $oldEnd = $oldMonth->copy()->addMonthNoOverflow();

    $oldEvent = tpSeedEventAt($work, 'running', $oldMonth->copy()->addDays(2), 'admitted');
    app(MetricProjector::class)->apply($oldEvent);

    $transitionsHook = app(TransitionsPartitionPreDropHook::class);
    $receiptsHook = app(ProjectionReceiptsPreDropHook::class);
    $partitionName = 'public.prc_process_transitions_'.$oldMonth->format('Y_m');

    // 1. Нет checkpoint вообще -> оба хука блокируют DROP.
    $vTrans = $transitionsHook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable());
    expect($vTrans->isBlocked())->toBeTrue()
        ->and($vTrans->reason)->toBe('checkpoint_not_covered');

    $rcptDay = $oldMonth->copy()->addDays(2);
    $rcptPartition = 'public.prc_process_projection_receipts_'.$rcptDay->format('Y_m_d');
    $vRcpt = $receiptsHook->verifyAndPrepareBeforeDetach('prc_process_projection_receipts', $rcptPartition, $rcptDay->toDateTimeImmutable(), $rcptDay->copy()->addDay()->toDateTimeImmutable());
    expect($vRcpt->isBlocked())->toBeTrue()
        ->and($vRcpt->reason)->toBe('checkpoint_not_covered');

    // 2. Checkpoint покрывает только середину месяца (< upper_bound) -> всё ещё отказ!
    tpCheckpointAllAt($oldMonth->copy()->addDays(10));
    expect($transitionsHook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable())->reason)
        ->toBe('checkpoint_not_covered');

    // 3. Свежая партиция моложе TTL -> отказ partition_younger_than_ttl.
    $recentMonth = Carbon::now('UTC')->startOfMonth();
    expect($transitionsHook->verifyAndPrepareBeforeDetach('prc_process_transitions', 'public.prc_process_transitions_'.$recentMonth->format('Y_m'), $recentMonth->toDateTimeImmutable(), $recentMonth->copy()->addMonthNoOverflow()->toDateTimeImmutable())->reason)
        ->toBe('partition_younger_than_ttl');

    $recentDay = Carbon::now('UTC')->startOfDay()->subDays(2);
    expect($receiptsHook->verifyAndPrepareBeforeDetach('prc_process_projection_receipts', 'public.prc_process_projection_receipts_'.$recentDay->format('Y_m_d'), $recentDay->toDateTimeImmutable(), $recentDay->copy()->addDay()->toDateTimeImmutable())->reason)
        ->toBe('partition_younger_than_ttl');
});

test('негатив: ошибка cold archive export (S3 error и несовпадение sha256) блокирует DROP партиции transitions; повтор идемпотентен', function (): void {
    Storage::fake('transitions_archive_test');
    Config::set('partitioning.cold_archive.transitions.disk', 'transitions_archive_test');
    Config::set('partitioning.cold_archive.transitions.prefix', 'archive/test-transitions');

    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun());
    $oldMonth = Carbon::now('UTC')->startOfMonth()->subMonthsNoOverflow(5);
    $oldEnd = $oldMonth->copy()->addMonthNoOverflow();
    tpSeedEventAt($work, 'running', $oldMonth->copy()->addDay(), 'admitted');
    tpCheckpointAllAt($oldEnd);

    $partitionName = 'public.prc_process_transitions_'.$oldMonth->format('Y_m');
    $hook = app(TransitionsPartitionPreDropHook::class);

    // 1. S3 недоступен -> отказ cold_archive_upload_failed.
    Config::set('partitioning.cold_archive.transitions.disk', 'missing_s3_disk_xyz');
    $verdictFail = $hook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable());
    expect($verdictFail->isBlocked())->toBeTrue()
        ->and($verdictFail->reason)->toBe('cold_archive_upload_failed');

    // 2. Повреждение SHA-256 при readback -> отказ cold_archive_sha256_mismatch.
    $realDisk = Storage::fake('transitions_archive_corrupt');
    $corruptDisk = Mockery::mock(FilesystemAdapter::class);
    $corruptDisk->shouldReceive('exists')->andReturn(false);
    $corruptDisk->shouldReceive('put')->andReturnUsing(static fn (string $path, mixed $contents): bool => $realDisk->put($path, $contents));
    $corruptDisk->shouldReceive('get')->andReturnUsing(static function (string $path) use ($realDisk): ?string {
        $content = $realDisk->get($path);
        if (is_string($content) && str_ends_with($path, '.csv.zst')) {
            return $content.'corrupted';
        }

        return $content;
    });
    Storage::set('transitions_archive_corrupt', $corruptDisk);
    Config::set('partitioning.cold_archive.transitions.disk', 'transitions_archive_corrupt');
    $verdictCorrupt = $hook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable());
    expect($verdictCorrupt->isBlocked())->toBeTrue()
        ->and($verdictCorrupt->reason)->toBe('cold_archive_sha256_mismatch');

    // 3. Валидный экспорт проходит, создаёт .csv.zst + .manifest.json и идемпотентен при повторе.
    Config::set('partitioning.cold_archive.transitions.disk', 'transitions_archive_test');
    $verdictOk = $hook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable());
    expect($verdictOk->isAllowed())->toBeTrue()
        ->and($verdictOk->reason)->toBe('cold_archive_verified');

    $safeKey = 'archive/test-transitions/public_prc_process_transitions_'.$oldMonth->format('Y_m');
    $disk = Storage::disk('transitions_archive_test');
    expect($disk->exists($safeKey.'.csv.zst'))->toBeTrue()
        ->and($disk->exists($safeKey.'.manifest.json'))->toBeTrue();

    $manifest = json_decode((string) $disk->get($safeKey.'.manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['row_count'])->toBe(1)
        ->and($manifest['compression'])->toBe('zstd')
        ->and($manifest['min_audit_retention_days'])->toBe(365);

    $verdictRepeat = $hook->verifyAndPrepareBeforeDetach('prc_process_transitions', $partitionName, $oldMonth->toDateTimeImmutable(), $oldEnd->toDateTimeImmutable());
    expect($verdictRepeat->isAllowed())->toBeTrue()
        ->and($verdictRepeat->reason)->toBe('cold_archive_already_verified');
});

test('негатив: повторная доставка события старше checkpoint.covered_until после дропа партиции receipts идемпотентно игнорируется', function (): void {
    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun('platform:eis'));
    $oldDay = Carbon::now('UTC')->startOfDay()->subDays(12);
    $event = tpSeedEventAt($work, 'succeeded', $oldDay->copy()->addHours(2), 'running');
    $coveredUntil = $oldDay->copy()->addDay();
    tpCheckpointAllAt($coveredUntil);

    expect(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'succeeded', 'eis')))->toBe(1);

    // Реально отцепляем и удаляем дневную партицию receipts через pre-DROP hook + DETACH CONCURRENTLY + DROP.
    $rcptPartition = 'public.prc_process_projection_receipts_'.$oldDay->format('Y_m_d');
    $verdict = app(ProjectionReceiptsPreDropHook::class)->verifyAndPrepareBeforeDetach(
        'prc_process_projection_receipts',
        $rcptPartition,
        $oldDay->toDateTimeImmutable(),
        $coveredUntil->toDateTimeImmutable(),
    );
    expect($verdict->isAllowed())->toBeTrue();

    $repo = new PartitionRepository;
    $repo->detachPartitionConcurrently('public.prc_process_projection_receipts', $rcptPartition);
    $repo->dropDetachedPartition($rcptPartition);
    expect(DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$rcptPartition]))->toBeFalse();

    // Повторная доставка того же события НЕ удваивает счётчик и НЕ падает из-за отсутствующей партиции receipts.
    $replay = app(MetricProjector::class)->apply($event);
    expect($replay)->toBe(['work_transitions' => ProjectionApplyStatus::Duplicate])
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'succeeded', 'eis')))->toBe(1);
});

test('негатив: out-of-order доставка (seq4 -> seq3 -> seq2) через границу партиции даёт exact-once без дублей', function (): void {
    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun('platform:eis'));
    $month1 = Carbon::now('UTC')->startOfMonth()->subMonthsNoOverflow(1);
    $month2 = Carbon::now('UTC')->startOfMonth();

    $seq2 = tpSeedEventAt($work, 'running', $month1->copy()->endOfMonth()->subHours(2), 'admitted', apply: false, seq: 2);
    $seq3 = tpSeedEventAt($work, 'deferred', $month1->copy()->endOfMonth()->subMinutes(5), 'running', apply: false, seq: 3, reasonCode: 'rate_limit');
    $seq4 = tpSeedEventAt($work, 'succeeded', $month2->copy()->addMinutes(5), 'running', apply: false, seq: 4);

    $projector = app(MetricProjector::class);
    foreach ([$seq4, $seq3, $seq2] as $event) {
        expect($projector->apply($event))->toBe(['work_transitions' => ProjectionApplyStatus::Applied]);
        expect($projector->apply($event))->toBe(['work_transitions' => ProjectionApplyStatus::Duplicate]);
    }

    expect(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'running', 'eis')))->toBe(1)
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'deferred', 'eis')))->toBe(1)
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'succeeded', 'eis')))->toBe(1)
        ->and(Fixture::receipts('work_transitions'))->toBe(3);
});

test('конкурентный apply 2 проекторов + DETACH CONCURRENTLY старой партиции receipts не блокирует горячие вставки', function (): void {
    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun('platform:eis'));
    $oldDay = Carbon::now('UTC')->startOfDay()->subDays(12);
    $oldEnd = $oldDay->copy()->addDay();
    tpSeedEventAt($work, 'running', $oldDay->copy()->addHour(), 'admitted');
    tpCheckpointAllAt($oldEnd);

    // Горячие события для двух разных проекторов (work и run).
    $hotWorkEvent = tpSeedEventAt($work, 'succeeded', Carbon::now('UTC')->subSeconds(10), 'running', apply: false);
    $hotRunEventId = LedgerFixtures::uuid();
    $runId = new ProcessUuid((string) DB::table('prc_process_runs')->value('id'));
    $runSeq = (int) DB::table('prc_process_transitions')->where('run_id', $runId->value)->max('entity_seq') + 1;
    DB::transaction(static function () use ($hotRunEventId, $runId, $runSeq): void {
        app(TransitionRepository::class)->recordRun(new TransitionData(
            eventId: $hotRunEventId,
            projectionMessageId: LedgerFixtures::uuid(),
            entityId: $runId,
            entitySeq: $runSeq,
            previousState: 'collecting',
            newState: 'complete',
            reasonCode: null,
            actor: ActorKind::System,
        ));
    });

    $rcptPartition = 'public.prc_process_projection_receipts_'.$oldDay->format('Y_m_d');
    $repo = new PartitionRepository;
    $repo->detachPartitionConcurrently('public.prc_process_projection_receipts', $rcptPartition);

    // Горячие вставки в оба проектора сразу после DETACH CONCURRENTLY проходят без блокировок.
    $projector = app(MetricProjector::class);
    expect($projector->apply($hotWorkEvent))->toBe(['work_transitions' => ProjectionApplyStatus::Applied])
        ->and($projector->apply($hotRunEventId))->toBe(['run_transitions' => ProjectionApplyStatus::Applied]);

    $repo->dropDetachedPartition($rcptPartition);
    expect(DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$rcptPartition]))->toBeFalse();
});

test('после архивации и реального DROP партиции transitions ProjectionRebuilder остаётся доступным от checkpoint и воспроизводит точные totals', function (): void {
    Storage::fake('transitions_archive_test');
    Config::set('partitioning.cold_archive.transitions.disk', 'transitions_archive_test');
    Config::set('partitioning.cold_archive.transitions.prefix', 'archive/rebuild-test');

    ['work' => $work] = DB::transaction(static fn (): array => Fixture::workInRun('platform:eis'));
    $oldMonth = Carbon::now('UTC')->startOfMonth()->subMonthsNoOverflow(5);
    $oldEnd = $oldMonth->copy()->addMonthNoOverflow();

    tpSeedEventAt($work, 'running', $oldMonth->copy()->addDays(3), 'admitted');
    tpCheckpointAllAt($oldEnd);

    $hotEvent = tpSeedEventAt($work, 'succeeded', Carbon::now('UTC')->subMinutes(2), 'running', apply: false, publishOutbox: false);

    $partitionName = 'public.prc_process_transitions_'.$oldMonth->format('Y_m');
    $verdict = app(TransitionsPartitionPreDropHook::class)->verifyAndPrepareBeforeDetach(
        'prc_process_transitions',
        $partitionName,
        $oldMonth->toDateTimeImmutable(),
        $oldEnd->toDateTimeImmutable(),
    );
    expect($verdict->isAllowed())->toBeTrue();

    // Реальный DETACH CONCURRENTLY + DROP старой партиции transitions вне транзакции.
    $repo = new PartitionRepository;
    $repo->detachPartitionConcurrently('public.prc_process_transitions', $partitionName);
    $repo->dropDetachedPartition($partitionName);
    expect(DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$partitionName]))->toBeFalse();

    // Полный rebuild без checkpoint отказывает, т.к. история с нуля архивирована.
    expect(app(ProjectionRebuilder::class)->rebuild('work_transitions', useCheckpoint: false)->status)
        ->toBe(RebuildStatus::HistoryUnavailable);

    // Rebuild ОТ checkpoint доступен и воспроизводит точные totals (архивный running + горячие ready из Fixture::workInRun и succeeded).
    $rebuilt = app(ProjectionRebuilder::class)->rebuild('work_transitions', useCheckpoint: true);
    expect($rebuilt->status)->toBe(RebuildStatus::Rebuilt)
        ->and($rebuilt->previouslyUnapplied)->toBe(2)
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'running', 'eis')))->toBe(1)
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'succeeded', 'eis')))->toBe(1)
        ->and((int) DB::table('prc_process_projection_receipts')->where('event_id', $hotEvent->value)->value('applied_generation'))->toBe($rebuilt->newGeneration);
});

test('откат: down() возвращает unpartitioned схему с FK ON DELETE RESTRICT и occurred_idx, up() восстанавливает партиции', function (): void {
    $migration = require base_path('database/migrations/2026_12_21_150000_partition_transitions_and_receipts.php');
    $migration->down();

    try {
        expect(DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_transitions'::regclass")?->relkind)->toBe('r')
            ->and(DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_projection_receipts'::regclass")?->relkind)->toBe('r')
            ->and(DB::selectOne("SELECT confdeltype FROM pg_constraint WHERE conrelid = 'public.prc_process_projection_receipts'::regclass AND confrelid = 'public.prc_process_transitions'::regclass AND contype = 'f'")?->confdeltype)->toBe('r')
            ->and(DB::selectOne("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_occurred_idx'"))->not->toBeNull();
    } finally {
        $migration->up();
    }

    expect(DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_transitions'::regclass")?->relkind)->toBe('p')
        ->and(DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'public.prc_process_projection_receipts'::regclass")?->relkind)->toBe('p')
        ->and(DB::selectOne("SELECT confdeltype FROM pg_constraint WHERE conrelid = 'public.prc_process_projection_receipts'::regclass AND confrelid = 'public.prc_process_transitions'::regclass AND contype = 'f'"))->toBeNull()
        ->and(DB::selectOne("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_occurred_idx'"))->toBeNull();
});

test('архив принимает имя со схемой и без неё, отклоняет неполные и составные имена', function (): void {
    $repository = app(TransitionRetentionRepository::class);
    expect($repository->partitionRowCount('public.prc_process_transitions'))
        ->toBe($repository->partitionRowCount('prc_process_transitions'));
    foreach (['', '.part', 'public.', 'a.b.c', 'public."part"', "part\n"] as $invalid) {
        expect(fn () => $repository->partitionRowCount($invalid))->toThrow(RuntimeException::class, 'Invalid partition identifier');
    }
});
