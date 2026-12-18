<?php

declare(strict_types=1);

use App\Models\Ops\Event;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\LeaseBudget;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\Status;
use App\Services\Ops\DeadManSwitch;
use App\Services\Ops\Delivery\DeliveryResult;
use App\Services\Ops\Delivery\SendOpsNotification;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

function notificationEvent(string $severity = 'critical'): Event
{
    return (new Event)->forceFill([
        'incident_id' => 'abcd1234-0000-0000-0000-000000000001',
        'event_type' => 'opened', 'occurred_at' => now(),
        'snapshot' => [
            'severity' => $severity, 'environment' => 'testing',
            'observation' => ['check_id' => 'T03', 'scope' => 'storage token=private-value',
                'metrics' => ['used_pct' => 95, 'secret' => 'never-include']],
        ],
    ]);
}

beforeEach(function (): void {
    config(['services.telegram.bot_token' => '123:fake']);
});

it('sends critical directly when Proxyma is down and keeps Telegram payloads bounded and redacted', function (): void {
    app()->bind(TelegramOutbound::class, static fn () => throw new RuntimeException('Proxyma unavailable'));
    $options = [];
    Http::fake(function (Request $request, array $sentOptions) use (&$options) {
        $options = $sentOptions;

        return Http::response(['ok' => true]);
    });
    $send = app(SendOpsNotification::class);
    $result = $send->send(notificationEvent(), Channel::Telegram, '-4321');

    expect($result->outcome())->toBe('sent')->and($result->reason)->toBe('telegram_direct');
    Http::assertSent(function (Request $request) use ($options): bool {
        expect($request->url())->toBe('https://api.telegram.org/bot123:fake/sendMessage')
            ->and($options['proxy'])->toBe('')->and($options['allow_redirects'])->toBeFalse()
            ->and($request['chat_id'])->toBe('-4321')
            ->and($request['text'])->toContain('CRITICAL', 'T03', 'used_pct=95', '#abcd1234')
            ->not->toContain('private-value', 'never-include')
            ->and(mb_strlen($request['text']))->toBeLessThanOrEqual(4096);

        return true;
    });

    expect($send->send(notificationEvent('warning'), Channel::Telegram, '-4321')->state)->toBe(DeliveryState::Ambiguous);
    Http::assertSentCount(1);
});

it('classifies only definite Telegram rejections for retry and respects Retry-After', function (): void {
    Http::fakeSequence()->push(['ok' => false, 'parameters' => ['retry_after' => 120]], 429, ['Retry-After' => '140'])
        ->push(['ok' => false, 'error_code' => 403])->push('gateway error', 502)->push(['ok' => false], 503)
        ->push(['unexpected' => true])->pushFailedConnection();
    $send = fn () => app(SendOpsNotification::class)->send(notificationEvent(), Channel::Telegram, '42');
    $limited = $send()->forAttempt(1);
    expect($limited->state)->toBe(DeliveryState::RetryWait)->and($limited->retryAfter)->toBe(140)
        ->and($send()->outcome())->toBe('failed')
        ->and($send()->state)->toBe(DeliveryState::Ambiguous)
        ->and($send()->state)->toBe(DeliveryState::RetryWait)
        ->and($send()->state)->toBe(DeliveryState::Ambiguous)
        ->and($send()->state)->toBe(DeliveryState::Ambiguous);
});

it('bounds retries to three delayed attempts', function (): void {
    $result = new DeliveryResult(DeliveryState::RetryWait, 'smtp_temporary');
    foreach ([1 => 60, 2 => 300, 3 => 900] as $attempt => $base) {
        expect($result->forAttempt($attempt)->retryAfter)->toBeBetween($base, $base + 5);
    }
    expect($result->forAttempt(4)->state)->toBe(DeliveryState::Failed);
});

it('requires a real mail transport and an explicit sender', function (string $mailer): void {
    config(['mail.default' => $mailer, 'mail.from.address' => $mailer === 'smtp' ? 'hello@example.com' : 'ops@example.test']);
    expect(app(SendOpsNotification::class)->send(notificationEvent(), Channel::Mail, 'oncall@example.test')->reason)
        ->toBe('mail_configuration');
})->with(['log', 'array', 'failover', 'smtp']);

it('delivers email independently with a transport receipt and one recipient', function (): void {
    config(['mail.default' => 'smtp', 'mail.from.address' => 'ops@example.test']);
    $transport = new ArrayTransport;
    Mail::extend('smtp', static fn () => $transport);
    $result = app(SendOpsNotification::class)->send(notificationEvent(), Channel::Mail, 'oncall@example.test');
    expect($result->outcome())->toBe('sent');
    $message = $transport->messages()->sole()->getOriginalMessage();
    expect($message->getTo())->toHaveCount(1)->and($message->getTo()[0]->getAddress())->toBe('oncall@example.test')
        ->and($message->getSubject())->toContain('testing', 'CRITICAL', 'T03', '#abcd1234')
        ->and($message->getTextBody())->toContain('used_pct=95')->not->toContain('private-value')
        ->and($message->getHtmlBody())->toContain('used_pct=95');
});

it('keeps monitor pings optional, independent and non-fatal on failure', function (): void {
    Http::fakeSequence()->pushStatus(503)->pushFailedConnection();
    $switch = new DeadManSwitch;
    config(['ops.dead_man_url' => null, 'ops.delivery_heartbeat_url' => '']);
    $disk = new CheckResult('T03', 'storage', CarbonImmutable::now(), Status::Ok);
    $switch->supervisor(['disk' => [$disk]]);
    $switch->sender(0);
    Http::assertNothingSent();

    config(['ops.dead_man_url' => 'https://monitor.test/slot', 'ops.delivery_heartbeat_url' => 'https://monitor.test/poll']);
    $switch->supervisor([]);
    $queues = new CheckResult('T04', 'queue', $disk->asOf, Status::Breach, Severity::Critical);
    $switch->supervisor(['disk' => [$disk], 'queues' => [$queues]]);
    $switch->sender(134);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://monitor.test/slot'
        && $request->hasHeader('X-Ops-Completed', 'disk,queues'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://monitor.test/poll'
        && $request->hasHeader('X-Ops-Oldest-Critical-Seconds', '134'));
});

it('rejects missing credentials and does not send unapproved metrics or overlong Telegram messages', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $send = app(SendOpsNotification::class);
    $event = notificationEvent();
    config(['services.telegram.bot_token' => null]);
    expect($send->send($event, Channel::Telegram, '1234')->outcome())->toBe('failed');
    Http::assertNothingSent();

    config(['services.telegram.bot_token' => '123:fake']);
    $snapshot = $event->snapshot;
    $snapshot['observation']['metrics']['private_number'] = 56789;
    $event->snapshot = $snapshot;
    expect($send->send($event, Channel::Telegram, '1234')->outcome())->toBe('sent');
    $snapshot['observation']['scope'] = str_repeat('я', 5000);
    $event->snapshot = $snapshot;
    expect($send->send($event, Channel::Telegram, '1234')->outcome())->toBe('sent');
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request) => str_contains($request['text'], '56789'));
    Http::assertSent(fn (Request $request) => mb_strlen($request['text']) === 4096);
});

it('never confirms a missing or partial observation to a receiver that ignores headers', function (): void {
    config(['ops.dead_man_url' => 'https://monitor.test/slot']);
    Http::fake();
    $switch = new DeadManSwitch;
    $ok = new CheckResult('T03', 'storage', CarbonImmutable::now(), Status::Ok);
    $unknown = new CheckResult('T02', 'source', $ok->asOf, Status::Unknown, diagnostic: 'source_unavailable');
    $switch->supervisor(['disk' => []]);
    $switch->supervisor(['disk' => [$unknown]]);
    $switch->supervisor(['disk' => [$ok, $unknown]]);
    $switch->supervisor(['disk' => [$ok], 'queues' => [$unknown]]);
    Http::assertNothingSent();
});

it('includes the last statement, the longest channel, commit and skew in leases', function (): void {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.timeout' => 105]);
    expect(LeaseBudget::supervisor())->toBe(60)->and(LeaseBudget::delivery())->toBe(120);
    config(['ops.supervisor.lease_seconds' => 59, 'mail.mailers.smtp.timeout' => 106]);
    expect(fn () => LeaseBudget::supervisor())->toThrow(LogicException::class)
        ->and(fn () => LeaseBudget::delivery())->toThrow(LogicException::class);
    config(['mail.mailers.smtp.timeout' => 5, 'ops.delivery.mail_transport_seconds' => 5, 'ops.delivery.lease_seconds' => 74]);
    expect(fn () => LeaseBudget::delivery())->toThrow(LogicException::class);
});

it('withholds the sender heartbeat for an overdue critical notification', function (): void {
    config(['ops.delivery_heartbeat_url' => 'https://monitor.test/sender']);
    Http::fake();
    $switch = new DeadManSwitch;
    $switch->sender(300);
    Http::assertNothingSent();
    $switch->sender(299);
    Http::assertSentCount(1);
});
