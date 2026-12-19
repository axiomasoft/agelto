<?php

declare(strict_types=1);

use App\Filament\Pages\Ops\OpsIncidents;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Ops\CheckSlot;
use App\Models\Ops\Delivery;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Models\User;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\CheckSlots;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\OperatorAction;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\State;
use App\Services\Ops\Delivery\DeliveryOutbox;
use App\Services\Ops\Delivery\DeliveryResult;
use App\Services\Ops\Delivery\OpsIncidentNotification;
use App\Services\Ops\IncidentLifecycle;
use App\Settings\OpsSupervisorSettings;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Livewire\Livewire;

require_once __DIR__.'/Fixtures.php';

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
});

it('skips both scheduled jobs by default and enables them for shadow checks', function (): void {
    $jobs = collect(app(Schedule::class)->events())->filter(fn ($job) => str_contains((string) $job->command, 'ops:'));
    expect($jobs)->toHaveCount(2);
    foreach ($jobs as $job) {
        expect($job->filtersPass(app()))->toBeFalse();
    }

    $settings = new OpsSupervisorSettings;
    $settings->mode = 'shadow';
    $settings->save();
    foreach ($jobs as $job) {
        expect($job->filtersPass(app()))->toBeTrue();
    }
});

it('shows deliveries without addresses, signs operator acknowledgement and audits it once', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(OperatorRole::class);
    $this->actingAs($actor);
    opsRecipient(Channel::Mail);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live));
    $incident = Incident::query()->sole();

    Livewire::test(OpsIncidents::class)->assertOk()->assertCanSeeTableRecords([$incident])
        ->assertTableActionHidden('resolve', $incident)
        ->mountTableAction('history', $incident)
        ->assertMountedActionModalSee(['opened', 'mail', 'pending'])
        ->assertMountedActionModalDontSee('ops@example.test');

    Livewire::test(OpsIncidents::class)->assertOk()->callTableAction('ack', $incident, data: ['reason' => 'Принято token=secret'])
        ->assertNotified('Инцидент принят');
    $incident->refresh();
    expect($incident->state)->toBe(State::Open)->and($incident->acknowledged_at)->not->toBeNull()
        ->and($incident->version)->toBe(2)
        ->and(Event::query()->where('event_type', 'acknowledged')->sole()->snapshot)->toMatchArray([
            'actor_id' => $actor->id, 'reason' => 'Принято token=[redacted]', 'previous_state' => 'open',
        ])->and(Delivery::query()->sole()->state)->toBe(DeliveryState::Pending)
        ->and(app(IncidentLifecycle::class)->act($actor, OperatorAction::Ack, $incident->id, 2, 'Повтор'))->toBeFalse()
        ->and(Event::query()->count())->toBe(2);
});

it('rejects direct calls without grants, tampered versions and revoked access', function (): void {
    opsDiskTick(CarbonImmutable::now(), 5, new Policy(Mode::Live));
    $incident = Incident::query()->sole();
    $actor = User::factory()->create();
    $this->actingAs($actor);
    Livewire::test(OpsIncidents::class)->assertForbidden();
    $lifecycle = app(IncidentLifecycle::class);
    expect(fn () => $lifecycle->act($actor, OperatorAction::Ack, $incident->id, 1, 'Тест'))
        ->toThrow(AuthorizationException::class);

    $actor->assignRole(OperatorRole::class);
    expect(fn () => $lifecycle->act($actor, OperatorAction::Resolve, $incident->id, 1, 'Тест'))
        ->toThrow(AuthorizationException::class);
    Livewire::test(OpsIncidents::class)->assertOk()->callTableAction('ack', $incident, data: ['expected_version' => '1.fake', 'reason' => 'Тест']);
    $mounted = Livewire::test(OpsIncidents::class)->mountTableAction('ack', $incident);
    $actor->removeRole(OperatorRole::class);
    $mounted->callMountedTableAction()->assertForbidden();
    expect($incident->refresh()->version)->toBe(1)->and(Event::query()->count())->toBe(1);
});

it('resolves once and plans recovery only for accepted alerts', function (): void {
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'live';
    $settings->save();
    $actor = User::factory()->create();
    $actor->assignRole(SuperAdminRole::class);
    $this->actingAs($actor);
    opsRecipient(Channel::Mail);
    opsRecipient(Channel::Mail);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live));
    $incident = Incident::query()->sole();
    $outbox = app(DeliveryOutbox::class);
    $lease = $outbox->claim('testing');
    $outbox->finish($lease, new DeliveryResult(DeliveryState::Accepted, 'mail_accepted'));

    $lifecycle = app(IncidentLifecycle::class);
    expect($lifecycle->act($actor, OperatorAction::Resolve, $incident->id, 0, 'Устарело'))->toBeFalse()
        ->and(fn () => $lifecycle->act($actor, OperatorAction::Resolve, $incident->id, 1, '  '))->toThrow(InvalidArgumentException::class);
    Livewire::test(OpsIncidents::class)->assertOk()->callTableAction('resolve', $incident, data: ['reason' => 'Проверено вручную'])
        ->assertNotified('Инцидент закрыт');
    $incident->refresh();
    $event = Event::query()->where('event_type', 'resolved')->sole();
    expect($incident->state)->toBe(State::Resolved)->and($incident->resolved_at)->not->toBeNull()
        ->and($event->snapshot)->toMatchArray(['actor_id' => $actor->id, 'reason' => 'Проверено вручную'])
        ->and(Delivery::query()->where('state', 'cancelled')->count())->toBe(1)
        ->and(Delivery::query()->where('event_id', $event->id)->sole()->recipient_id)->toBe($lease->recipientId)
        ->and((new OpsIncidentNotification($event, Channel::Mail))->text())->toContain('закрыт оператором')
        ->not->toContain('снова в норме', 'Проверено вручную')
        ->and($lifecycle->act($actor, OperatorAction::Resolve, $incident->id, 2, 'Повтор'))->toBeFalse();

    Livewire::test(OpsIncidents::class)->filterTable('state', 'resolved')->assertCanSeeTableRecords([$incident])
        ->assertTableActionHidden('ack', $incident)->assertTableActionHidden('resolve', $incident)
        ->mountTableAction('history', $incident)->assertMountedActionModalSee(['Проверено вручную', 'cancelled', 'accepted']);
});

it('keeps live and shadow queue observations separate at the same tick', function (): void {
    $at = CarbonImmutable::now()->startOfMinute();
    $policy = new Policy(Mode::Live);
    $slots = app(CheckSlots::class);
    foreach ([$at->subMinutes(5), $at] as $time) {
        $result = (new Rules($time, $policy))->estimates(12, 12, 0, $at->subHour()->timestamp, 20, 10);
        $slots->complete(opsClaim($time, $policy, Checker::Estimates), [$result], 1);
    }
    $rules = new Rules($at, $policy);
    $slots->complete(opsClaim($at, $policy, Checker::Queues), $rules->queue('publication', 'q', 'ok', 10, true, 5), 1);
    $slots->complete(opsClaim($at, new Policy(Mode::Shadow), Checker::Queues), $rules->queue('publication', 'q', 'ok', 999, true, 5), 1);
    $incident = Incident::query()->sole();
    $queues = CheckSlot::query()->where('checker', Checker::Queues->value)->where('as_of', $at)->get();

    expect(data_get($queues->sole('environment', $incident->environment)->results, '*.metrics.eligible'))->toBe([10, 10])
        ->and(data_get($queues->sole('environment', 'shadow:'.$incident->environment)->results, '*.metrics.eligible'))->toBe([999, 999])
        ->and($incident->version)->toBe(2)->and(Event::query()->count())->toBe(2)
        ->and(Delivery::query()->count())->toBe(0);
});

it('invalidates an acknowledgement and a previously confirmed version on escalation', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(SuperAdminRole::class);
    $this->actingAs($actor);
    $at = CarbonImmutable::now()->subMinutes(3);
    $policy = new Policy(Mode::Live);
    opsDiskTick($at, 15, $policy);
    opsDiskTick($at->addMinute(), 15, $policy);
    $incident = Incident::query()->sole();
    $lifecycle = app(IncidentLifecycle::class);
    expect($lifecycle->act($actor, OperatorAction::Ack, $incident->id, $incident->version, 'Проверяю'))->toBeTrue();
    $incident->refresh();
    $confirmed = $incident->version;
    opsDiskTick($at->addMinutes(2), 5, $policy);

    expect($incident->refresh()->acknowledged_at)->toBeNull()
        ->and($incident->version)->toBe($confirmed + 1)
        ->and($lifecycle->act($actor, OperatorAction::Resolve, $incident->id, $confirmed, 'Старая версия'))->toBeFalse()
        ->and($incident->refresh()->state)->toBe(State::Open);
});
