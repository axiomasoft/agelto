<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Ops\CheckSlot;
use App\Models\Ops\Delivery;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Models\Ops\Subscription;
use App\Services\Ops\Checks\Measurements;
use App\Services\Ops\Checks\MeasurementSource;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\CheckSlots;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\State;
use App\Services\Ops\Data\Status;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Settings\OpsSupervisorSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

require_once __DIR__.'/Fixtures.php';

beforeEach(function (): void {
    foreach ([MasterSupervisorRepository::class, SupervisorRepository::class] as $contract) {
        app()->bind($contract, static fn () => throw new RuntimeException('Horizon unavailable'));
    }
});

it('records transitions, deduplicates deliveries, and opens a new episode after recovery', function (): void {
    $policy = new Policy(Mode::Live, telegramEnabled: true);
    $at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    $mail = opsRecipient(Channel::Mail);
    opsRecipient(Channel::Telegram);
    opsRecipient(Channel::Mail, 'staging');
    opsRecipient(Channel::Mail)->forceFill(['revoked_at' => now()])->saveOrFail();
    opsRecipient(Channel::Mail)->forceFill(['verified_at' => null])->saveOrFail();

    opsDiskTick($at, 15, $policy);
    $incident = Incident::query()->sole();
    expect($incident->state)->toBe(State::Pending)
        ->and(app(CheckSlots::class)->claim('testing', Checker::Disk, $at, $policy))->toBeNull();

    opsDiskTick($at->addMinute(), 14, $policy);
    expect($incident->refresh()->state)->toBe(State::Open)->and(Delivery::query()->count())->toBe(0);
    opsDiskTick($at->addMinutes(2), 10, $policy);
    opsDiskTick($at->addMinutes(3), 9, $policy);
    expect($incident->refresh()->severity)->toBe(Severity::Critical)
        ->and(Delivery::query()->count())->toBe(2)
        ->and(DB::table('prc_ops_recipients')->where('id', $mail->id)->value('address'))->not->toBe($mail->address);

    Delivery::query()->where('recipient_id', $mail->id)->update(['state' => 'accepted']);
    opsDiskTick($at->addMinutes(4), 20, $policy);
    expect($incident->refresh()->state)->toBe(State::Recovering);
    opsDiskTick($at->addMinutes(5), false, $policy);
    expect($incident->refresh()->state)->toBe(State::Open);
    opsDiskTick($at->addMinutes(6), 20, $policy);
    opsDiskTick($at->addMinutes(7), 20, $policy);
    expect($incident->refresh()->state)->toBe(State::Resolved)
        ->and(Delivery::query()->where('state', 'pending')->sole()->recipient_id)->toBe($mail->id)
        ->and(Delivery::query()->where('state', 'cancelled')->count())->toBe(1)
        ->and(Event::query()->orderBy('incident_version')->pluck('event_type')->all())
        ->toBe(['pending', 'opened', 'escalated', 'recovering', 'interrupted', 'recovering', 'resolved']);

    opsDiskTick($at->addMinutes(8), 0, $policy);
    expect(Incident::query()->count())->toBe(2)->and(Delivery::query()->count())->toBe(5);
});

it('rolls back the transition, audit and outbox when a delivery fails', function (): void {
    opsRecipient(Channel::Mail);
    $policy = new Policy(Mode::Live);
    $at = CarbonImmutable::now();
    $slot = opsClaim($at, $policy);
    $result = (new Rules($at, $policy))->disk(100, 5);
    Delivery::created(static function (): never {
        throw new RuntimeException('delivery failed');
    });

    try {
        expect(fn () => app(CheckSlots::class)->complete($slot, [$result], 0))->toThrow(RuntimeException::class, 'delivery failed');
    } finally {
        Delivery::flushEventListeners();
    }
    expect(Incident::query()->count())->toBe(0)->and(Delivery::query()->count())->toBe(0)
        ->and(Event::query()->count())->toBe(0)->and(CheckSlot::query()->sole()->status)->toBe('running');
});

it('fences expired owners and replays and isolates shadow decisions', function (): void {
    $at = CarbonImmutable::now();
    $policy = new Policy(Mode::Shadow);
    $slots = app(CheckSlots::class);
    $expired = opsClaim($at, $policy);
    $results = [(new Rules($at, $policy))->disk(100, 9)];
    CheckSlot::query()->where('token', $expired->token)->update(['lease_until' => now()->subMinute()]);
    expect($slots->complete($expired, $results, 1))->toBeFalse();
    $next = opsClaim($at, $policy);
    opsRecipient(Channel::Mail, 'shadow:testing');
    expect($slots->complete($expired, $results, 1))->toBeFalse()
        ->and($slots->complete($next, $results, 1))->toBeTrue()
        ->and($slots->complete($next, $results, 1))->toBeFalse()
        ->and(Delivery::query()->count())->toBe(0);

    opsRecipient(Channel::Mail);
    opsDiskTick($at, 9, new Policy(Mode::Live));
    expect(Incident::query()->count())->toBe(2)->and(Delivery::query()->count())->toBe(1);
});

it('restarts T07 confirmation after a gap or pause', function (): void {
    $policy = new Policy(Mode::Live);
    $at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    foreach ([0, 10, 15, 20, 25] as $minutes) {
        $time = $at->addMinutes($minutes);
        $slot = opsClaim($time, $policy, Checker::Estimates);
        $result = $minutes === 15
            ? new CheckResult('T07', 'estimates', $time, Status::Suppressed, stage: 'extraction')
            : (new Rules($time, $policy))->estimates(10, 10, 0, $at->subHour()->getTimestamp(), 0, 0);
        app(CheckSlots::class)->complete($slot, [$result], 1);
        expect(Incident::query()->where('state', 'open')->count())->toBe($minutes === 25 ? 1 : 0);
    }
});

it('defaults to off and supports a read-only JSON dry run', function (): void {
    expect(Artisan::call('ops:supervise --due --json'))->toBe(0)
        ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['mode' => 'off', 'checks' => []]);
    expect(Artisan::call('ops:supervise --dry-run --json'))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'checks.disk.0.check_id'))->toBe('T03')
        ->and(CheckSlot::query()->count())->toBe(0)->and(Event::query()->count())->toBe(0);
});

it('completes shadow slots independently when a source fails', function (): void {
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'shadow';
    $settings->save();
    expect(Artisan::call('ops:supervise --due --json'))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($report, 'checks.horizon.0.status'))->toBe('unknown')
        ->and(data_get($report, 'checks.disk.0.check_id'))->toBe('T03')
        ->and(CheckSlot::query()->where('environment', 'shadow:testing')->where('status', 'completed')->count())
        ->toBe(count(Checker::cases()))
        ->and(Delivery::query()->count())->toBe(0);
});

it('validates correlated thresholds before saving', function (): void {
    $settings = new OpsSupervisorSettings;
    $settings->disk_warn_pct = 82;
    expect(fn () => $settings->save())->toThrow(ValidationException::class);
});

it('counts only eligible ready work and current handler versions', function (): void {
    // All process fixtures are session-local and disappear with the test transaction.
    DB::unprepared(<<<'SQL'
        CREATE TEMP TABLE prc_control_scopes AS
            SELECT 'documents:platform:eis' AS scope_key, 'paused' AS desired_mode;
        CREATE TEMP TABLE prc_operation_intents AS SELECT 1 AS id, 'pending' AS state;
        CREATE TEMP TABLE prc_process_handler_holds AS
            SELECT 'extraction' AS stage, 'old' AS handler_version, 'held' AS state
            UNION ALL SELECT 'prepare', 'current', 'held';
        CREATE TEMP TABLE prc_process_work AS
            SELECT 'extraction' AS stage, 'manual' AS cohort_key, 'ready' AS state, n AS intent_id
            FROM generate_series(1,11) AS n
            UNION ALL SELECT 'extraction', 'platform:eis', 'ready', null
            UNION ALL SELECT 'extraction', 'manual', 'admitted', null;
        CREATE TEMP TABLE prc_estimates AS
            SELECT 1 AS procurement_id, '2026-12-18T12:00:00Z'::timestamptz AS created_at
            UNION ALL SELECT 1, '2026-12-18T11:29:59Z'::timestamptz;
        SQL);
    $registry = app(StageRegistry::class);
    $registry->register(StageCode::Extraction, 'current');
    $registry->register(StageCode::Prepare, 'current');
    $at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    $measurements = app(Measurements::class);
    $output = $measurements->collect(Checker::Estimates, $at, new Policy, $at->subHour()->getTimestamp())[0];
    $holds = $measurements->collect(Checker::Holds, $at, new Policy, null);
    expect($output->status)->toBe(Status::Breach)
        ->and($output->metrics)->toMatchArray(['raw_ready' => 12, 'ready' => 10, 'output' => 0, 'daily' => 1])
        ->and(collect($holds)->where('status', Status::Breach)->sole()->scope)->toBe('handler:prepare:current');
});

it('carries forward expected work only across consecutive slots of one policy', function (): void {
    $policy = new Policy(Mode::Shadow);
    $at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    $slot = opsClaim($at, $policy, Checker::Estimates);
    $result = (new Rules($at, $policy))->estimates(10, 10, 0, null, 0, 0);
    $slots = app(CheckSlots::class);
    $slots->complete($slot, [$result], 1);
    expect(opsClaim($at->addMinutes(5), $policy, Checker::Estimates)->expectedSince())->toBe($at->getTimestamp())
        ->and(opsClaim($at->addMinutes(15), $policy, Checker::Estimates)->expectedSince())->toBeNull();
});

it('does not deliver on a disabled channel or revoked subscription', function (): void {
    opsRecipient(Channel::Telegram);
    $recipient = opsRecipient(Channel::Mail);
    Subscription::query()->where('recipient_id', $recipient->id)->update(['revoked_at' => now()]);
    opsDiskTick(CarbonImmutable::now(), 1, new Policy(Mode::Live));
    expect(Incident::query()->sole()->state)->toBe(State::Open)
        ->and(Delivery::query()->count())->toBe(0);
});

it('pings only after commit of completed slots, excluding dry runs and duplicate ticks', function (): void {
    config(['ops.dead_man_url' => 'https://monitor.test/complete']);
    Http::fake(['monitor.test/*' => Http::response()]);
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'shadow';
    $settings->save();
    $at = CheckSlots::now()->startOfMinute();
    $clock = Mockery::mock(ProcessClock::class);
    $clock->shouldReceive('dbNow')->andReturn(new DbInstant($at));
    app()->instance(ProcessClock::class, $clock);
    app()->instance(MeasurementSource::class, new class implements MeasurementSource
    {
        public function collect(Checker $checker, CarbonImmutable $at, Policy $policy, ?int $expectedSince): array
        {
            return [new CheckResult('T02', $checker->value, $at, Status::Ok)];
        }
    });
    Artisan::call('ops:supervise --dry-run');
    Http::assertNothingSent();

    DB::beginTransaction();
    try {
        Artisan::call('ops:supervise --due');
        Http::assertNothingSent();
    } finally {
        DB::rollBack();
    }
    Http::assertNothingSent();

    Artisan::call('ops:supervise --due');
    Http::assertSentCount(1);
    expect(CheckSlot::query()->where('status', 'completed')->count())->toBe(count(Checker::cases()));
    Artisan::call('ops:supervise --due');
    Http::assertSentCount(1);
    expect(CheckSlot::query()->count())->toBe(count(Checker::cases()));
});

it('withholds the heartbeat when Horizon is unavailable', function (): void {
    config(['ops.dead_man_url' => 'https://monitor.test/complete']);
    Http::fake(['monitor.test/*' => Http::response()]);
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'shadow';
    $settings->save();

    Artisan::call('ops:supervise --due');
    $slot = CheckSlot::query()->where('checker', Checker::Horizon->value)->sole();
    expect($slot->status)->toBe('completed')
        ->and(array_column($slot->results, 'status'))->toBe([Status::Unknown->value]);
    Http::assertNothingSent();
});

it('keeps pending and open incidents through unknown until two consecutive valid recoveries', function (int $free): void {
    $policy = new Policy(Mode::Live, recover: 1);
    $at = CarbonImmutable::now()->startOfMinute();
    opsDiskTick($at, $free, $policy);
    $incident = Incident::query()->sole();
    $state = $incident->state;
    foreach ([false, 20, false, 20] as $i => $value) {
        opsDiskTick($at->addMinutes($i + 1), $value, $policy);
        expect($incident->refresh()->resolved_at)->toBeNull()
            ->and($incident->recoveries)->toBe($value === false ? 0 : 1);
        if ($value === false) {
            $snapshot = CheckSlot::query()->latest('scheduled_for')->firstOrFail()->results;
            expect($incident->state)->toBe($state)
                ->and(array_values($snapshot)[0]['last_valid_at'])->toBe($at->addMinutes($i)->toISOString());
        }
    }
    opsDiskTick($at->addMinutes(5), 20, $policy);
    expect($incident->refresh()->state)->toBe(State::Resolved);
})->with([15, 5]);
