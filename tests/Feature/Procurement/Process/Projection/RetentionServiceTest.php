<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Projection\ProjectionRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Projection\TransitionStorage;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\Handlers\Transitions;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Projection\MetricProjector;
use App\Services\Procurement\Process\Projection\RetentionPolicy;
use App\Services\Procurement\Process\Projection\RetentionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures as Fixture;

pest()->group('projection-retention');

// RetentionService выбирает кандидатов prune; удаление остаётся за ProjectionRetention (receipts+fanout).

function ageEvent(ProcessUuid $event, int $days): void
{
    $target = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-{$days} days");
    $carbonTarget = Carbon::instance($target);
    $coverage = app(PartitionCoverage::class);
    $coverage->ensureMonths('prc_process_transitions', [$carbonTarget]);
    $coverage->ensureDays('prc_process_projection_receipts', [$carbonTarget]);
    DB::transaction(static function () use ($event, $days): void {
        $oldOccurredAt = DB::table('prc_process_transitions')->where('event_id', $event->value)->value('occurred_at');
        $newOccurredAt = DB::selectOne(
            "UPDATE prc_process_transitions SET occurred_at = clock_timestamp() - interval '{$days} days' WHERE event_id = ? RETURNING occurred_at::text AS ts",
            [$event->value],
        )?->ts;
        if ($oldOccurredAt !== null && $newOccurredAt !== null) {
            DB::update(
                'UPDATE prc_process_projection_receipts SET event_occurred_at = ?::timestamptz WHERE event_occurred_at = ?::timestamptz AND event_id = ?',
                [$newOccurredAt, $oldOccurredAt, $event->value],
            );
        }
    });
}

function terminate(WorkId $work): void
{
    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'state' => 'cancelled', 'reason_code' => 'cancelled', 'owner_token' => null, 'lease_until' => null,
        'dispatch_claim_until' => null, 'due_at' => null, 'provider_recovery_due_at' => null, 'checkpoint' => null, 'checkpoint_schema_version' => null,
    ]);
}

function cancelledWork(): WorkId
{
    ['work' => $work] = Fixture::workInRun();
    terminate($work);

    return $work;
}

/** @return list<string> */
function candidateIds(): array
{
    return array_map(static fn (ProcessUuid $id): string => $id->value, app(RetentionService::class)->candidates(new DateTimeImmutable));
}

test('retention: старое transition терминальной work (включая последний tombstone по ADR 0012) — кандидат; свежее и нетерминальной work — нет', function (): void {
    $terminal = cancelledWork();
    $old = Fixture::transition($terminal, 'ready');
    $last = Fixture::transition($terminal, 'cancelled', 'cancelled', 'ready');
    $fresh = Fixture::transition($terminal, 'cancelled', 'cancelled', 'ready');
    ageEvent($old, 120);
    ageEvent($last, 120);
    ageEvent($fresh, 10);

    ['work' => $live] = Fixture::workInRun();
    $liveOld = Fixture::transition($live, 'ready');
    Fixture::transition($live, 'admitted', null, 'ready');
    ageEvent($liveOld, 120);

    // Отказ от tombstone >90д (ADR 0012): все события терминальной work старше 90д — кандидаты; свежее и live work — нет.
    expect(candidateIds())->toEqualCanonicalizing([$old->value, $last->value]);

    // Единственное старое событие терминальной work тоже является кандидатом (состояние хранится в prc_process_work).
    ageEvent($fresh, 120);
    expect(candidateIds())->toEqualCanonicalizing([$old->value, $last->value, $fresh->value]);
});

test('retention: operator audit внутри повышенного audit_days сохраняется, старше audit_days — кандидат вместе с tombstone', function (): void {
    config()->set('process.retention', ['transition_days' => 90, 'audit_days' => 365]);
    $work = cancelledWork();
    $system = Fixture::transition($work, 'ready');
    $operator = LedgerFixtures::uuid();
    app(TransitionRepository::class)->recordWork(new TransitionData(
        eventId: $operator,
        projectionMessageId: LedgerFixtures::uuid(),
        entityId: $work->value,
        entitySeq: (int) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->max('entity_seq') + 1,
        previousState: 'ready',
        newState: 'ready',
        reasonCode: 'manual',
        actor: ActorKind::Operator,
        generation: 1,
        actorId: 9,
    ));
    $tail = Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    ageEvent($system, 120);
    ageEvent($operator, 120);
    ageEvent($tail, 120);
    app()->forgetInstance(RetentionPolicy::class);
    app()->forgetInstance(RetentionService::class);

    // Operator audit моложе 365 дней сохраняется; system-события старше 90 дней (включая tail) — кандидаты.
    expect(candidateIds())->toEqualCanonicalizing([$system->value, $tail->value]);

    ageEvent($operator, 400);
    expect(candidateIds())->toEqualCanonicalizing([$system->value, $operator->value, $tail->value]);
});

test('retention: нерешённый incident хранит историю, resolved — отдаёт все события старше TTL (без tombstone)', function (): void {
    $incident = LedgerFixtures::uuid();
    $events = [LedgerFixtures::uuid(), LedgerFixtures::uuid()];
    app(ProcessTransaction::class)->run(function () use ($incident, $events): void {
        app(IncidentRepository::class)->open(LedgerFixtures::hash('retention'), 'acquisition', 'operator_test', ['k' => 1], $incident, $events[0], LedgerFixtures::uuid());
        app(TransitionRepository::class)->recordIncident(new TransitionData(
            eventId: $events[1],
            projectionMessageId: LedgerFixtures::uuid(),
            entityId: $incident,
            entitySeq: 2,
            previousState: 'open',
            newState: 'acknowledged',
            reasonCode: 'manual_acknowledge',
            actor: ActorKind::System,
        ));
    });
    foreach ($events as $event) {
        ageEvent($event, 120);
    }
    expect(candidateIds())->toBe([]);

    DB::update("UPDATE prc_process_incidents SET state = 'resolved', resolved_at = clock_timestamp() WHERE id = ?", [$incident->value]);
    expect(candidateIds())->toEqualCanonicalizing([$events[0]->value, $events[1]->value]);
});

test('retention: prune удаляет только подтверждённые projections; повтор идемпотентен; policy отвергает срок меньше 90 дней', function (): void {
    $work = cancelledWork();
    $old = Fixture::transition($work, 'ready');
    Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    app(MetricProjector::class)->ensureStates();
    $service = app(RetentionService::class);
    ageEvent($old, 120);

    // Receipt отсутствует: кандидат выбран, но ProjectionRetention его не удаляет.
    $first = $service->prune(new DateTimeImmutable);
    expect([$first->pruned, $first->ineligible])->toBe([0, 1])
        ->and(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeTrue();

    $eventRow = DB::table('prc_process_transitions')->where('event_id', $old->value)->value('occurred_at');
    app(PartitionCoverage::class)->ensureDays('prc_process_projection_receipts', [Carbon::parse((string) $eventRow, 'UTC')]);
    app(MetricProjector::class)->apply($old);
    DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$old->value)->update(['published_at' => DB::raw('clock_timestamp()')]);
    $second = $service->prune(new DateTimeImmutable);
    expect($second->pruned)->toBe(1)
        ->and(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeFalse()
        ->and($service->prune(new DateTimeImmutable)->pruned)->toBe(0);

    foreach ([['transition_days' => 89, 'audit_days' => 90], ['transition_days' => 90, 'audit_days' => 30], ['transition_days' => 90]] as $bad) {
        config()->set('process.retention', $bad);
        expect(fn () => new RetentionPolicy(config()))->toThrow(InvalidArgumentException::class);
    }
    config()->set('process.retention', ['transition_days' => 90, 'audit_days' => 90]);
    expect((new RetentionPolicy(config()))->transitionDays)->toBe(90);
});

function setEventTime(ProcessUuid $event, string $utc): void
{
    app(PartitionCoverage::class)->ensureMonths('prc_process_transitions', [Carbon::parse($utc, 'UTC')]);
    DB::table('prc_process_transitions')->where('event_id', $event->value)->update(['occurred_at' => $utc.'+00']);
}

/** @return list<string> */
function candidateIdsAt(DateTimeImmutable $now): array
{
    return array_map(static fn (ProcessUuid $id): string => $id->value, app(RetentionService::class)->candidates($now));
}

test('month boundary: срок — ровно 90 суток; граница строгая, високосный год и конец месяца не сдвигают её', function (): void {
    $work = cancelledWork();
    $before = Fixture::transition($work, 'ready');
    $atCutoff = Fixture::transition($work, 'ready');
    $fresh = Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    setEventTime($fresh, '2029-01-01 00:00:00');

    // Не високосный интервал: 2027-03-01 − 90 суток = 2026-12-01.
    setEventTime($before, '2026-11-30 23:59:59');
    setEventTime($atCutoff, '2026-12-01 00:00:00');
    expect(candidateIdsAt(new DateTimeImmutable('2027-03-01 00:00:00', new DateTimeZone('UTC'))))
        ->toContain($before->value)->not->toContain($atCutoff->value);

    // Через 29 февраля 2028: 2028-03-01 − 90 суток = 2027-12-02.
    setEventTime($before, '2027-12-01 23:59:59');
    setEventTime($atCutoff, '2027-12-02 00:00:00');
    expect(candidateIdsAt(new DateTimeImmutable('2028-03-01 00:00:00', new DateTimeZone('UTC'))))
        ->toContain($before->value)->not->toContain($atCutoff->value);

    // Конец месяца и граница года: 2027-12-31 − 90 суток = 2027-10-02.
    setEventTime($before, '2027-10-01 23:59:59');
    setEventTime($atCutoff, '2027-10-02 00:00:00');
    expect(candidateIdsAt(new DateTimeImmutable('2027-12-31 00:00:00', new DateTimeZone('UTC'))))
        ->toContain($before->value)->not->toContain($atCutoff->value);
});

test('month boundary: тот же момент в другой зоне, в том числе с DST, даёт тот же cutoff', function (): void {
    $work = cancelledWork();
    $old = Fixture::transition($work, 'ready');
    $fresh = Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    setEventTime($fresh, '2029-01-01 00:00:00');
    // now = 2027-03-14 06:30 UTC — ровно 90 суток назад: 2026-12-14 06:30 UTC.
    $instant = '2027-03-14 06:30:00';
    setEventTime($old, '2026-12-14 06:29:59');

    foreach (['UTC', 'Europe/Moscow', 'America/New_York', 'Pacific/Auckland'] as $zone) {
        $now = (new DateTimeImmutable($instant, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone));
        expect(candidateIdsAt($now))->toBe([$old->value], $zone);
    }

    setEventTime($old, '2026-12-14 06:30:00');
    foreach (['UTC', 'America/New_York', 'Pacific/Auckland'] as $zone) {
        $now = (new DateTimeImmutable($instant, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone));
        expect(candidateIdsAt($now))->toBe([], $zone);
    }
});

test('process:prune-history: --dry-run ничего не удаляет; реальный запуск удаляет только подтверждённое и сообщает полноту истории', function (): void {
    // Сохраняем контракт CLI для прежней непартиционированной схемы.
    $this->mock(TransitionStorage::class)->shouldReceive('allowsLegacyPrune')->andReturnTrue();
    $work = cancelledWork();
    $old = Fixture::transition($work, 'ready');
    Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    app(MetricProjector::class)->ensureStates();
    app(MetricProjector::class)->apply($old);
    ageEvent($old, 120);
    DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$old->value)->update(['published_at' => DB::raw('clock_timestamp()')]);

    $this->artisan('process:prune-history', ['--dry-run' => true])
        ->expectsOutputToContain('Кандидатов в этом batch: 1.')
        ->expectsOutputToContain('История всех projectors полна')
        ->assertSuccessful();
    expect(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeTrue();

    // Архив не лжёт о полноте: после prune команда явно говорит, что rebuild больше недоступен.
    $this->artisan('process:prune-history')
        ->expectsOutputToContain('Удалено 1, оставлено до подтверждения projections 0.')
        ->expectsOutputToContain('История неполна, rebuild недоступен (history_unavailable): work_transitions')
        ->assertSuccessful();
    expect(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeFalse();

    $this->artisan('process:prune-history')->expectsOutputToContain('Удалено 0, оставлено до подтверждения projections 0.')->assertSuccessful();
});

function nextRunEvent(ProcessUuid $run, ActorKind $actor = ActorKind::System): ProcessUuid
{
    $seq = (int) DB::table('prc_process_transitions')->where('run_id', $run->value)->max('entity_seq') + 1;
    $event = LedgerFixtures::uuid();
    app(TransitionRepository::class)->recordRun(new TransitionData(
        eventId: $event,
        projectionMessageId: LedgerFixtures::uuid(),
        entityId: $run,
        entitySeq: $seq,
        previousState: 'collecting',
        newState: 'collecting',
        reasonCode: null,
        actor: $actor,
    ));

    return $event;
}

/**
 * Кандидаты, пересечённые с заданными событиями: прочие сущности фикстур (хвосты work) не мешают проверке.
 *
 * @param  list<ProcessUuid>  $events
 * @return list<string>
 */
function candidatesAmong(array $events): array
{
    $wanted = array_map(static fn (ProcessUuid $event): string => $event->value, $events);

    return array_values(array_intersect(candidateIds(), $wanted));
}

test('retention: события run — кандидаты после закрытия discovery и терминального required work (включая tail по ADR 0012); observes не мешает', function (): void {
    ['run' => $run, 'work' => $required] = Fixture::workInRun();
    ['work' => $observed] = Fixture::workInRun();
    $links = app(WorkStoreRepository::class);
    $links->linkRun($run, $required, RunWorkRelation::Created, AccountingRole::Required);
    $links->linkRun($run, $observed, RunWorkRelation::Observes, AccountingRole::Observes);

    $first = new ProcessUuid((string) DB::table('prc_process_transitions')->where('run_id', $run->value)->where('entity_seq', 1)->value('event_id'));
    $second = nextRunEvent($run);
    $tail = nextRunEvent($run);
    foreach ([$first, $second, $tail] as $event) {
        ageEvent($event, 120);
    }
    $allRunEvents = [$first->value, $second->value, $tail->value];

    // discovery ещё собирает work: события run нужны и при нетерминальной required work, и когда она уже терминальна.
    expect(candidatesAmong([$first, $second, $tail]))->toBe([]);
    terminate($required);
    expect(candidatesAmong([$first, $second, $tail]))->toBe([]);

    // discovery закрыт; позднее добавленная нетерминальная required work блокирует
    // (observes-work тоже нетерминальна и не учитывается).
    DB::update("UPDATE prc_process_runs SET discovery_outcome = 'complete', discovery_closed_at = clock_timestamp() WHERE id = ?", [$run->value]);
    ['work' => $late] = Fixture::workInRun();
    $links->linkRun($run, $late, RunWorkRelation::Discovered, AccountingRole::Required);
    expect(candidatesAmong([$first, $second, $tail]))->toBe([]);

    terminate($late);
    expect(candidatesAmong([$first, $second, $tail]))->toEqualCanonicalizing($allRunEvents)
        ->and(DB::table('prc_process_work')->where('id', $observed->value->value)->value('state'))->toBe('ready');

    // incomplete — тоже закрытый discovery; после tombstone waiver все старые события доступны.
    DB::update("UPDATE prc_process_runs SET discovery_outcome = 'incomplete', discovery_reason_code = 'budget' WHERE id = ?", [$run->value]);
    expect(candidatesAmong([$first, $second, $tail]))->toEqualCanonicalizing($allRunEvents);

    // Свежее событие run не кандидат даже при закрытом discovery и терминальной work.
    ageEvent($second, 10);
    expect(candidatesAmong([$first, $second, $tail]))->toEqualCanonicalizing([$first->value, $tail->value]);
});

test('retention: события control старше TTL (включая tail и единственное событие) — кандидаты по ADR 0012', function (): void {
    $scope = LedgerFixtures::uuid();
    $single = LedgerFixtures::uuid();
    $root = LedgerFixtures::uuid();
    DB::table('prc_control_scopes')->insert(['id' => $root->value, 'scope_kind' => 'system', 'scope_key' => 'retention-root']);
    foreach ([$scope->value => 'retention-scope-a', $single->value => 'retention-scope-b'] as $id => $key) {
        DB::table('prc_control_scopes')->insert(['id' => $id, 'scope_kind' => 'acquisition', 'scope_key' => $key, 'parent_id' => $root->value]);
    }
    $record = static function (ProcessUuid $control, int $version, ActorKind $actor): ProcessUuid {
        $event = LedgerFixtures::uuid();
        app(TransitionRepository::class)->recordControl(new TransitionData(
            eventId: $event,
            projectionMessageId: LedgerFixtures::uuid(),
            entityId: $control,
            entitySeq: $version,
            previousState: 'enabled',
            newState: 'paused',
            reasonCode: 'manual_paused',
            actor: $actor,
            actorId: $actor === ActorKind::Operator ? 7 : null,
        ));
        ageEvent($event, 120);

        return $event;
    };
    $first = $record($scope, 1, ActorKind::System);
    $second = $record($scope, 2, ActorKind::Operator);
    $tail = $record($scope, 3, ActorKind::System);
    $only = $record($single, 1, ActorKind::System);

    // По ADR 0012 (общий TTL 90д + tombstone waiver) все 4 события — кандидаты.
    expect(candidatesAmong([$first, $second, $tail, $only]))->toEqualCanonicalizing([$first->value, $second->value, $tail->value, $only->value]);

    // Свежая версия не становится кандидатом.
    $next = $record($single, 2, ActorKind::System);
    ageEvent($next, 10);
    expect(candidatesAmong([$only, $next]))->toBe([$only->value]);
});

/** Старое non-last confirmed событие терминальной work: единственный кандидат, projections подтверждены. */
function confirmedPrunableEvent(ActorKind $actor = ActorKind::System, array $details = []): array
{
    $work = cancelledWork();
    $old = LedgerFixtures::uuid();
    $seq = (int) DB::table('prc_process_transitions')->where('work_id', $work->value->value)->max('entity_seq') + 1;
    app(TransitionRepository::class)->recordWork(new TransitionData(
        eventId: $old,
        projectionMessageId: LedgerFixtures::uuid(),
        entityId: $work->value,
        entitySeq: $seq,
        previousState: 'ready',
        newState: 'ready',
        reasonCode: 'manual',
        actor: $actor,
        generation: 1,
        actorId: $actor === ActorKind::Operator ? 9 : null,
        details: $details,
    ));
    Fixture::transition($work, 'cancelled', 'cancelled', 'ready');
    app(MetricProjector::class)->ensureStates();
    app(MetricProjector::class)->apply($old);
    ageEvent($old, 120);
    DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$old->value)->update(['published_at' => DB::raw('clock_timestamp()')]);

    return [$work, $old];
}

test('process:prune-history: maintenance rebuild откладывает batch — ничего не удалено, полнота истории не тронута; после снятия gate удаляет', function (): void {
    // Сохраняем контракт CLI для прежней непартиционированной схемы.
    $this->mock(TransitionStorage::class)->shouldReceive('allowsLegacyPrune')->andReturnTrue();
    [, $old] = confirmedPrunableEvent();
    $token = LedgerFixtures::uuid();
    $projections = app(ProjectionRepository::class);
    expect($projections->enterMaintenance('work_transitions', $token))->toBeTrue();

    $this->artisan('process:prune-history')
        ->expectsOutputToContain('Rebuild в maintenance: batch отложен, ничего не удалено.')
        ->expectsOutputToContain('История всех projectors полна: rebuild доступен.')
        ->doesntExpectOutputToContain('Удалено')
        ->assertSuccessful();
    expect(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeTrue()
        ->and($projections->state('work_transitions')?->historyComplete)->toBeTrue();

    expect($projections->releaseMaintenance('work_transitions', $token))->toBeTrue();
    $this->artisan('process:prune-history')
        ->expectsOutputToContain('Удалено 1, оставлено до подтверждения projections 0.')
        ->assertSuccessful();
    expect(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeFalse();
});

test('process:prune-history: stdout не содержит event/work id, reason и details operator-аудита ни в dry-run, ни после удаления', function (): void {
    // Сохраняем контракт CLI для прежней непартиционированной схемы.
    $this->mock(TransitionStorage::class)->shouldReceive('allowsLegacyPrune')->andReturnTrue();
    $reason = 'sensitive-operator-reason-'.bin2hex(random_bytes(4));
    $command = LedgerFixtures::uuid();
    [$work, $old] = confirmedPrunableEvent(ActorKind::Operator, ['reason' => $reason, 'command_id' => $command->value]);
    expect(DB::table('prc_process_transitions')->where('event_id', $old->value)->value('details'))->toContain($reason);

    $forbidden = [$old->value, $work->value->value, $command->value, $reason, 'sensitive', 'details', 'reason'];
    $assertRedacted = static function (string $output) use ($forbidden): void {
        foreach ($forbidden as $needle) {
            expect($output)->not->toContain($needle);
        }
    };

    expect(Artisan::call('process:prune-history', ['--dry-run' => true]))->toBe(0);
    $dryRun = Artisan::output();
    expect($dryRun)->toContain('Кандидатов в этом batch: 1.');
    $assertRedacted($dryRun);

    expect(Artisan::call('process:prune-history'))->toBe(0);
    $pruned = Artisan::output();
    expect($pruned)->toContain('Удалено 1,')
        ->and(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeFalse();
    $assertRedacted($pruned);
});

test('партиционированные переходы не удаляются до холодного архива ни командой, ни cleanup', function (): void {
    [, $old] = confirmedPrunableEvent();
    expect(app(TransitionStorage::class)->allowsLegacyPrune())->toBeFalse();
    $this->artisan('process:prune-history')->expectsOutputToContain('partitions:maintain')->assertFailed();
    $result = app(Transitions::class)->run(
        new CleanupContext(new DateTimeImmutable, 2160, 100, false),
    );
    expect($result->reason)->toBe('partition_archive_required')
        ->and($result->deleted)->toBe(0)
        ->and(DB::table('prc_process_transitions')->where('event_id', $old->value)->exists())->toBeTrue()
        ->and(app(ProjectionRepository::class)->state('work_transitions')?->historyComplete)->toBeTrue();
});
