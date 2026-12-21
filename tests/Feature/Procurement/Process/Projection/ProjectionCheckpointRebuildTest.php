<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Projection\RebuildStatus;
use App\Repositories\Procurement\Process\Projection\ProjectionCheckpointRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Services\Procurement\Process\Projection\MetricProjector;
use App\Services\Procurement\Process\Projection\ProjectionCheckpointer;
use App\Services\Procurement\Process\Projection\ProjectionRebuilder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures as Fixture;

pest()->group('platform-metrics-projection', 'projection-checkpoint');

function shiftTransitionAndOutbox(ProcessUuid $eventId, string $interval): void
{
    DB::update(
        "UPDATE prc_process_transitions SET occurred_at = clock_timestamp() - interval '{$interval}' WHERE event_id = ?",
        [$eventId->value],
    );
    DB::update(
        "UPDATE prc_process_outbox SET created_at = clock_timestamp() - interval '{$interval}', available_at = clock_timestamp() - interval '{$interval}' WHERE dedup_key = ?",
        ['project:'.$eventId->value],
    );
}

function markProjectionOutboxPublished(ProcessUuid $eventId): void
{
    DB::update(
        'UPDATE prc_process_outbox SET published_at = clock_timestamp() WHERE dedup_key = ?',
        ['project:'.$eventId->value],
    );
}

function dbTimestampAgo(int $seconds): string
{
    return (string) DB::selectOne(
        "SELECT (date_trunc('second', clock_timestamp()) - make_interval(secs => ?))::text AS ts",
        [$seconds],
    )->ts;
}

test('AC-1: ADR 0012 присутствует и привязан к docs/dev/_index.md, индексы transitions частичные, down() обратимо откатывает DDL', function (): void {
    $adrPath = base_path('docs/dev/adr/0012-process-transitions-partitioning-and-checkpoints.md');
    $indexPath = base_path('docs/dev/_index.md');

    expect(is_file($adrPath))->toBeTrue()
        ->and(file_get_contents($adrPath))->toContain('ADR 0012')
        ->and(file_get_contents($adrPath))->toContain('prc_process_projection_checkpoints')
        ->and(file_get_contents($indexPath))->toContain('adr/0012-process-transitions-partitioning-and-checkpoints.md');

    $runIdx = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_run_time_idx'");
    $workIdx = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_work_time_idx'");
    expect($runIdx?->indexdef)->toContain('WHERE (run_id IS NOT NULL)')
        ->and($workIdx?->indexdef)->toContain('WHERE (work_id IS NOT NULL)');

    $fk = DB::selectOne(<<<'SQL'
        SELECT conname, confrelid::regclass::text AS ref_table
        FROM pg_constraint
        WHERE conrelid = 'prc_process_projection_checkpoints'::regclass AND contype = 'f'
        SQL);
    expect($fk?->ref_table)->toBe('prc_process_projection_states');

    // Проверяем чистый rollback down() и повторный up() внутри транзакции теста.
    $migration = require base_path('database/migrations/2026_12_21_130000_create_projection_checkpoints_and_tune_transition_indexes.php');
    $migration->down();

    $tableAfterDown = DB::selectOne("SELECT to_regclass('public.prc_process_projection_checkpoints') AS tbl");
    $runIdxAfterDown = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_run_time_idx'");
    $workIdxAfterDown = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_work_time_idx'");
    expect($tableAfterDown?->tbl)->toBeNull()
        ->and($runIdxAfterDown?->indexdef)->not->toContain('WHERE')
        ->and($workIdxAfterDown?->indexdef)->not->toContain('WHERE');

    $migration->up();

    $tableAfterUp = DB::selectOne("SELECT to_regclass('public.prc_process_projection_checkpoints') AS tbl");
    $runIdxAfterUp = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_run_time_idx'");
    $workIdxAfterUp = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'prc_process_transitions_work_time_idx'");
    expect($tableAfterUp?->tbl)->toBe('prc_process_projection_checkpoints')
        ->and($runIdxAfterUp?->indexdef)->toContain('WHERE (run_id IS NOT NULL)')
        ->and($workIdxAfterUp?->indexdef)->toContain('WHERE (work_id IS NOT NULL)');
});

test('AC-2 (негатив): отказ при pending projection outbox, неприменённом transition и нарушении safety_margin', function (): void {
    ['work' => $work] = Fixture::workInRun();
    $createdEvent = new ProcessUuid((string) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->where('entity_seq', 1)->value('event_id'));
    $running = Fixture::transition($work, 'running', null, 'admitted');
    shiftTransitionAndOutbox($createdEvent, '20 minutes');
    shiftTransitionAndOutbox($running, '20 minutes');

    $coveredUntil = dbTimestampAgo(600);
    $checkpointer = app(ProjectionCheckpointer::class);

    // 1. Нарушение safety_margin: covered_until свежее чем now() - 300s.
    $tooFresh = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: dbTimestampAgo(60));
    expect($tooFresh['status'])->toBe('refused')
        ->and($tooFresh['reason'])->toBe('safety_margin_not_met')
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(0);

    // 2. Невалидный safety_margin (<= 0).
    $invalidMargin = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 0, coveredUntil: $coveredUntil);
    expect($invalidMargin['status'])->toBe('refused')
        ->and($invalidMargin['reason'])->toBe('invalid_safety_margin')
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(0);

    // 3. Pending projection outbox в окне (даже когда receipts ещё нет или уже есть).
    app(MetricProjector::class)->apply($createdEvent);
    app(MetricProjector::class)->apply($running);
    $pendingOutbox = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil);
    expect($pendingOutbox['status'])->toBe('refused')
        ->and($pendingOutbox['reason'])->toBe('pending_outbox')
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(0);

    // 4. Outbox подтверждён, но один transition в окне неприменён (нет receipt).
    markProjectionOutboxPublished($createdEvent);
    markProjectionOutboxPublished($running);
    DB::table('prc_process_projection_receipts')
        ->where('projector_key', 'work_transitions')
        ->where('event_id', $running->value)
        ->delete();

    $unapplied = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil);
    expect($unapplied['status'])->toBe('refused')
        ->and($unapplied['reason'])->toBe('unapplied_transitions')
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(0);

    // 5. После применения всех событий и закрытия outbox окно фиксируется детерминированно.
    app(MetricProjector::class)->apply($running);
    $created = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil);
    expect($created['status'])->toBe('created')
        ->and($created['checkpoint'])->not->toBeNull()
        ->and($created['checkpoint']['checkpoint_generation'])->toBe(1)
        ->and($created['checkpoint']['event_count'])->toBe(2)
        ->and($created['checkpoint']['digest'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(1);

    // 6. Повторный вызов на том же covered_until идемпотентен и не создаёт дубликат.
    $repeat = $checkpointer->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil);
    expect($repeat['status'])->toBe('noop')
        ->and($repeat['reason'])->toBe('already_covered')
        ->and($repeat['checkpoint']['checkpoint_generation'])->toBe(1)
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(1);
});

test('AC-3: rebuild от checkpoint даёт побитово идентичный digest, totals и event count относительно полного rebuild и пропускает закрытый префикс', function (): void {
    ['work' => $work] = Fixture::workInRun('platform:eis');
    $createdEvent = new ProcessUuid((string) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->where('entity_seq', 1)->value('event_id'));
    $running = Fixture::transition($work, 'running', null, 'admitted');
    $deferred = Fixture::transition($work, 'deferred', 'rate_limit', 'running');

    // capacity_wait не создаёт outbox и receipt — не должен блокировать закрытие окна.
    $capacityWait = LedgerFixtures::uuid();
    $nextSeq = (int) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->max('entity_seq') + 1;
    app(TransitionRepository::class)->recordWork(new TransitionData(
        eventId: $capacityWait,
        projectionMessageId: LedgerFixtures::uuid(),
        entityId: $work->value,
        entitySeq: $nextSeq,
        previousState: 'admitted',
        newState: 'admitted',
        reasonCode: 'capacity_wait',
        actor: ActorKind::System,
        generation: 1,
    ), enqueueProjection: false);

    // Старое закрытое окно: 30 минут назад.
    foreach ([$createdEvent, $running, $deferred, $capacityWait] as $oldEvent) {
        shiftTransitionAndOutbox($oldEvent, '30 minutes');
    }
    foreach ([$createdEvent, $running, $deferred] as $oldEvent) {
        app(MetricProjector::class)->apply($oldEvent);
        markProjectionOutboxPublished($oldEvent);
    }

    $coveredUntil1 = dbTimestampAgo(1200);
    $cp1 = app(ProjectionCheckpointer::class)->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil1);
    expect($cp1['status'])->toBe('created')
        ->and($cp1['checkpoint']['checkpoint_generation'])->toBe(1)
        ->and($cp1['checkpoint']['event_count'])->toBe(4);

    // Второе закрытое окно (инкрементальный checkpoint generation 2): 15 минут назад.
    $secondDeferred = Fixture::transition($work, 'deferred', 'item_retry', 'running');
    shiftTransitionAndOutbox($secondDeferred, '15 minutes');
    app(MetricProjector::class)->apply($secondDeferred);
    markProjectionOutboxPublished($secondDeferred);

    $coveredUntil2 = dbTimestampAgo(600);
    $cp2 = app(ProjectionCheckpointer::class)->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil2);
    expect($cp2['status'])->toBe('created')
        ->and($cp2['checkpoint']['checkpoint_generation'])->toBe(2)
        ->and($cp2['checkpoint']['event_count'])->toBe(5);

    // Хвост событий после covered_until2 (одно применено live, второе ещё не применено).
    $tailApplied = Fixture::transition($work, 'running', null, 'deferred');
    $tailUnapplied = Fixture::transition($work, 'succeeded', null, 'running');
    shiftTransitionAndOutbox($tailApplied, '2 minutes');
    shiftTransitionAndOutbox($tailUnapplied, '1 minute');
    app(MetricProjector::class)->apply($tailApplied);

    // rebuild_max_events = 3: всего 7 событий (> 3), но хвост = 2 (<= 3) — checkpoint-rebuild проходит!
    config()->set('process.projection.rebuild_max_events', 3);
    config()->set('process.projection.rebuild_page', 2);
    $rebuilder = app(ProjectionRebuilder::class);
    $fromCheckpoint = $rebuilder->rebuild('work_transitions', useCheckpoint: true);

    expect($fromCheckpoint->status)->toBe(RebuildStatus::Rebuilt)
        ->and($fromCheckpoint->processedEvents)->toBe(7)
        ->and($fromCheckpoint->previouslyUnapplied)->toBe(1)
        ->and(Fixture::generation('work_transitions'))->toBe(2);

    // Полный rebuild с нуля при достаточном лимите обязан дать побитово идентичный digest и totals.
    config()->set('process.projection.rebuild_max_events', 100);
    $full = app(ProjectionRebuilder::class)->rebuild('work_transitions', useCheckpoint: false);

    expect($full->status)->toBe(RebuildStatus::Rebuilt)
        ->and($full->digest)->toBe($fromCheckpoint->digest)
        ->and($full->newTotals)->toEqual($fromCheckpoint->newTotals)
        ->and($full->processedEvents)->toBe($fromCheckpoint->processedEvents);
});

test('конкурентность: producer внутри safety_margin, коммитящий позже, не попадает в закрытый checkpoint и подхватывается при rebuild', function (): void {
    ['work' => $work] = Fixture::workInRun('platform:eis');
    $createdEvent = new ProcessUuid((string) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->where('entity_seq', 1)->value('event_id'));
    $oldRunning = Fixture::transition($work, 'running', null, 'admitted');
    foreach ([$createdEvent, $oldRunning] as $event) {
        shiftTransitionAndOutbox($event, '20 minutes');
        app(MetricProjector::class)->apply($event);
        markProjectionOutboxPublished($event);
    }

    // Граница checkpoint строго соблюдает safety_margin=300s (10 минут назад).
    $coveredUntil = dbTimestampAgo(600);
    $cp = app(ProjectionCheckpointer::class)->takeCheckpoint('work_transitions', safetyMargin: 300, coveredUntil: $coveredUntil);
    expect($cp['status'])->toBe('created')
        ->and($cp['checkpoint']['event_count'])->toBe(2);

    // Конкурентный producer выделил событие после covered_until (внутри safety_margin) и закоммитил позже.
    $lateCommitted = Fixture::transition($work, 'succeeded', null, 'running');
    shiftTransitionAndOutbox($lateCommitted, '1 minute');

    // Проверяем: в checkpoint этого события нет, но rebuild от checkpoint его подхватывает
    // и даёт побитово идентичный результат относительно полного rebuild.
    $latest = app(ProjectionCheckpointRepository::class)->latestCheckpoint('work_transitions');
    expect($latest)->not->toBeNull()
        ->and($latest['event_count'])->toBe(2);

    $fromCheckpoint = app(ProjectionRebuilder::class)->rebuild('work_transitions', useCheckpoint: true);
    $full = app(ProjectionRebuilder::class)->rebuild('work_transitions', useCheckpoint: false);

    expect($fromCheckpoint->status)->toBe(RebuildStatus::Rebuilt)
        ->and($fromCheckpoint->processedEvents)->toBe(3)
        ->and($fromCheckpoint->previouslyUnapplied)->toBe(1)
        ->and($fromCheckpoint->digest)->toBe($full->digest)
        ->and($fromCheckpoint->newTotals)->toEqual($full->newTotals)
        ->and(Fixture::total('work_transitions', 'work_transition_total', Fixture::workDimension('listing', 'succeeded', 'eis')))->toBe(1);
});

test('CLI process:projection-checkpoint, process:metrics-rebuild --full и расписание в routes/console.php', function (): void {
    ['work' => $work] = Fixture::workInRun();
    $createdEvent = new ProcessUuid((string) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->where('entity_seq', 1)->value('event_id'));
    $runEvent = new ProcessUuid((string) DB::table('prc_process_transitions')->where('entity_kind', 'run')->value('event_id'));
    foreach ([$createdEvent, $runEvent] as $event) {
        shiftTransitionAndOutbox($event, '20 minutes');
        app(MetricProjector::class)->apply($event);
        markProjectionOutboxPublished($event);
    }

    $coveredUntil = dbTimestampAgo(600);

    // Невалидные аргументы -> INVALID (2).
    $this->artisan('process:projection-checkpoint', ['projector' => 'unknown'])->assertExitCode(2);
    $this->artisan('process:projection-checkpoint', ['--safety-margin' => '0'])->assertExitCode(2);
    $this->artisan('process:projection-checkpoint', ['--covered-until' => 'not-a-date'])->assertExitCode(2);

    // Нарушение safety_margin -> FAILURE (1).
    $this->artisan('process:projection-checkpoint', [
        'projector' => 'work_transitions',
        '--safety-margin' => '300',
        '--covered-until' => dbTimestampAgo(30),
    ])->assertExitCode(1);

    // Успешное снятие checkpoint для всех зарегистрированных проекторов + идемпотентный повтор.
    $this->artisan('process:projection-checkpoint', [
        '--safety-margin' => '300',
        '--covered-until' => $coveredUntil,
    ])->expectsOutputToContain('Checkpoint work_transitions: generation 1')->assertExitCode(0);

    $this->artisan('process:projection-checkpoint', [
        '--safety-margin' => '300',
        '--covered-until' => $coveredUntil,
    ])->expectsOutputToContain('повтор пропущен')->assertExitCode(0);

    expect(DB::table('prc_process_projection_checkpoints')->where('projector_key', 'work_transitions')->count())->toBe(1)
        ->and(DB::table('prc_process_projection_checkpoints')->count())->toBe(3);

    // process:metrics-rebuild с checkpoint и с --full.
    $this->artisan('process:metrics-rebuild', ['projector' => 'work_transitions'])->assertExitCode(0);
    $this->artisan('process:metrics-rebuild', ['projector' => 'work_transitions', '--full' => true])->assertExitCode(0);

    // Регистрация в расписании routes/console.php.
    $events = collect(app(Schedule::class)->events());
    expect($events->contains(static fn ($event): bool => str_contains((string) ($event->command ?? ''), 'process:projection-checkpoint')))->toBeTrue();
});
