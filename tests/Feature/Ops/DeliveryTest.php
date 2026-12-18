<?php

declare(strict_types=1);

use App\Models\Ops\Delivery;
use App\Models\Ops\Subscription;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Delivery\DeliveryLease;
use App\Services\Ops\Delivery\DeliveryOutbox;
use App\Services\Ops\Delivery\DeliveryResult;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Settings\OpsSupervisorSettings;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/Fixtures.php';

beforeEach(function (): void {
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'live';
    $settings->save();
    config(['services.telegram.bot_token' => '123:test', 'ops.delivery_heartbeat_url' => null]);
});

function runOpsDelivery(): array
{
    expect(Artisan::call('ops:deliver --json'))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('delivers critical to both independent channels once despite Proxyma failure', function (bool $ok): void {
    app()->bind(TelegramOutbound::class, static fn () => throw new RuntimeException('Proxyma down'));
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => $ok], $ok ? 200 : 403)]);
    $transport = new ArrayTransport;
    config(['mail.default' => 'smtp', 'mail.from.address' => 'ops@example.test']);
    Mail::extend('smtp', static fn () => $transport);
    opsRecipient(Channel::Mail);
    opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live, telegramEnabled: true));

    expect(runOpsDelivery())->toMatchArray(['sent' => $ok ? 2 : 1, 'failed' => $ok ? 0 : 1])
        ->and(runOpsDelivery()['sent'])->toBe(0)
        ->and(Delivery::query()->where('channel', 'mail')->sole()->receipt['outcome'])->toBe('sent')
        ->and(Delivery::query()->where('attempts', 1)->count())->toBe(2)
        ->and($transport->messages())->toHaveCount(1);
    Http::assertSentCount(1);
})->with([true, false]);

it('persists backoff, observes the due time and keeps a safe attempt history', function (): void {
    Http::fakeSequence()->push(['ok' => false, 'parameters' => ['retry_after' => 180]], 429)
        ->push(['ok' => true, 'result' => ['text' => 'never-store']]);
    opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live, telegramEnabled: true));
    expect(runOpsDelivery()['retry_wait'])->toBe(1);
    $delivery = Delivery::query()->sole();
    expect($delivery->next_attempt_at->greaterThan(now()->addMinutes(2)))->toBeTrue()
        ->and(runOpsDelivery()['sent'])->toBe(0);
    Http::assertSentCount(1);

    $delivery->next_attempt_at = CarbonImmutable::now()->subMinute();
    $delivery->saveOrFail();
    expect(runOpsDelivery()['sent'])->toBe(1)
        ->and($delivery->refresh()->state)->toBe(DeliveryState::Accepted)
        ->and(array_column($delivery->receipt['history'], 'outcome'))->toBe(['retry_wait', 'sent'])
        ->and(json_encode($delivery->receipt))->not->toContain('never-store', '123:test');
    Http::assertSentCount(2);
});

it('cancels a revoked subscription before sending and preserves pending deliveries while off', function (): void {
    Http::fake();
    $recipient = opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live, telegramEnabled: true));
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'off';
    $settings->save();
    runOpsDelivery();
    expect(Delivery::query()->sole()->state)->toBe(DeliveryState::Pending);
    $settings->mode = 'live';
    $settings->save();
    Subscription::query()->where('recipient_id', $recipient->id)->update(['revoked_at' => now()]);
    expect(runOpsDelivery()['suppressed'])->toBe(1)
        ->and(Delivery::query()->sole()->state)->toBe(DeliveryState::Cancelled);
    Http::assertNothingSent();
});

it('fences expired sends without replaying an uncertain effect', function (): void {
    Http::fake();
    opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live, telegramEnabled: true));
    $outbox = app(DeliveryOutbox::class);
    $lease = $outbox->claim('testing');
    expect($lease)->toBeInstanceOf(DeliveryLease::class)->and($outbox->claim('testing'))->toBeNull();
    Delivery::query()->whereKey($lease->id)->update(['lease_until' => now()->subMinute()]);
    expect(runOpsDelivery()['ambiguous'])->toBe(1)
        ->and($outbox->finish($lease, new DeliveryResult(DeliveryState::Accepted, 'late'))->reason)->toBe('lease_lost')
        ->and(Delivery::query()->sole()->state)->toBe(DeliveryState::Ambiguous)
        ->and(runOpsDelivery()['ambiguous'])->toBe(0);
    Http::assertNothingSent();
});

it('waits for the opening receipt before sending recovery', function (DeliveryState $outcome): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    opsRecipient(Channel::Telegram);
    $at = CarbonImmutable::now()->subMinutes(4);
    $policy = new Policy(Mode::Live, telegramEnabled: true);
    opsDiskTick($at, 5, $policy);
    $outbox = app(DeliveryOutbox::class);
    $opening = $outbox->claim('testing');
    opsDiskTick($at->addMinute(), 30, $policy);
    opsDiskTick($at->addMinutes(2), 30, $policy);
    expect(Delivery::query()->count())->toBe(2)->and($outbox->claim('testing'))->toBeNull();
    $outbox->finish($opening, new DeliveryResult($outcome, 'test'));
    $accepted = $outcome === DeliveryState::Accepted;
    expect(runOpsDelivery()[$accepted ? 'sent' : 'suppressed'])->toBe(1);
    Http::assertSentCount($accepted ? 1 : 0);
})->with([DeliveryState::Accepted, DeliveryState::Ambiguous]);

it('reports successful empty sender polls separately', function (): void {
    config(['ops.delivery_heartbeat_url' => 'https://monitor.test/sender']);
    Http::fake(['monitor.test/*' => Http::response()]);
    expect(runOpsDelivery()['sent'])->toBe(0);
    Http::assertSentCount(1);
});

it('isolates environments and sends Telegram even when email is misconfigured', function (): void {
    config(['mail.default' => 'log']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    opsRecipient(Channel::Mail);
    opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now()->subMinute(), 5, new Policy(Mode::Live, telegramEnabled: true));
    expect(app(DeliveryOutbox::class)->claim('staging'))->toBeNull();
    expect(Artisan::call('ops:deliver --limit=1'))->toBe(0)
        ->and(Delivery::query()->where('state', 'pending')->count())->toBe(1);

    runOpsDelivery();
    expect(Delivery::query()->where('channel', 'telegram')->sole()->state)->toBe(DeliveryState::Accepted)
        ->and(Delivery::query()->where('channel', 'mail')->sole()->state)->toBe(DeliveryState::Failed);
    Http::assertSentCount(1);
});

it('does not confirm delivery in shadow or after an ambiguous send', function (): void {
    config(['ops.delivery_heartbeat_url' => 'https://monitor.test/sender']);
    Http::fake(['api.telegram.org/*' => Http::response('timeout', 502), 'monitor.test/*' => Http::response()]);
    $settings = new OpsSupervisorSettings;
    $settings->mode = 'shadow';
    $settings->save();
    runOpsDelivery();
    Http::assertNothingSent();
    $settings->mode = 'live';
    $settings->save();
    opsRecipient(Channel::Telegram);
    opsDiskTick(CarbonImmutable::now(), 5, new Policy(Mode::Live, telegramEnabled: true));
    expect(runOpsDelivery()['ambiguous'])->toBe(1)->and(runOpsDelivery()['sent'])->toBe(0);
    Http::assertSentCount(1);
});
