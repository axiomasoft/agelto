<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Models\Ops\Event;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\CheckCode;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\IncidentEventType;
use App\Services\Ops\Data\Severity;
use App\Support\SecretRedactor;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OpsIncidentNotification extends Notification
{
    private const array METRICS = [
        'used_pct', 'threshold_pct', 'free_bytes', 'eligible', 'oldest_s', 'consumer',
        'ready', 'min_ready', 'raw_ready', 'output', 'daily', 'procurements',
    ];

    public readonly bool $critical;

    private readonly string $subject;

    private readonly string $body;

    public function __construct(Event $event, private readonly Channel $channel)
    {
        $snapshot = $event->snapshot;
        $observation = $snapshot['observation'] ?? null;
        if (! is_array($observation) || ! is_string($observation['check_id'] ?? null)
            || ! is_string($observation['scope'] ?? null) || ! is_string($snapshot['environment'] ?? null)) {
            throw new \InvalidArgumentException('Malformed Ops event');
        }
        $this->critical = ($snapshot['severity'] ?? null) === Severity::Critical->value;
        $rule = $observation['check_id'];
        $this->subject = SecretRedactor::text(sprintf('[%s] %s · %s · %s · #%s',
            strtoupper($event->event_type), $this->critical ? 'CRITICAL' : 'WARNING',
            $snapshot['environment'], $rule, substr($event->incident_id, 0, 8)));

        $lines = [$observation['scope'].' · '.$event->occurred_at->utc()->toIso8601String()];
        if ($event->event_type === IncidentEventType::Resolved->value && is_string($snapshot['first_seen'] ?? null)) {
            $firstSeen = strtotime($snapshot['first_seen']);
            if ($firstSeen !== false) {
                $seconds = max(0, $event->occurred_at->getTimestamp() - $firstSeen);
                $resolution = ($snapshot['source'] ?? null) === 'operator'
                    ? 'Инцидент закрыт оператором.' : 'Проверки снова в норме.';
                $lines[] = $resolution." Длительность инцидента {$seconds} с.";
            }
        }
        if (is_string($observation['window_start'] ?? null)) {
            $lines[] = 'Начало окна '.$observation['window_start'];
        }
        $metrics = $observation['metrics'] ?? [];
        if (is_array($metrics)) {
            foreach (self::METRICS as $name) {
                $value = $metrics[$name] ?? null;
                if (is_int($value) || is_float($value) || is_bool($value)) {
                    $lines[] = $name.'='.json_encode($value, JSON_THROW_ON_ERROR);
                }
            }
        }
        $lines[] = match ($rule) {
            CheckCode::T03->value => 'Проверьте свободное место на томе приложения.',
            CheckCode::T07->value => 'Проверьте очереди extraction и publication в Horizon.',
            default => 'Проверьте состояние конвейера через php artisan process:status.',
        };
        $this->body = SecretRedactor::text(implode("\n", $lines));
    }

    /** @return list<string> */
    public function via(): array
    {
        return [$this->channel === Channel::Telegram ? OpsTelegramChannel::class : 'mail'];
    }

    public function text(): string
    {
        return mb_substr($this->subject."\n".$this->body, 0, 4096);
    }

    public function toMail(): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject)->greeting($this->subject);
        foreach (explode("\n", $this->body) as $line) {
            $message->line($line);
        }

        return $message;
    }

    public function afterSending(DeliveryTarget $target, string $channel, mixed $response): void
    {
        $target->result = match (true) {
            $response instanceof DeliveryResult => $response,
            $response instanceof SentMessage => new DeliveryResult(DeliveryState::Accepted, 'mail_accepted'),
            default => new DeliveryResult(DeliveryState::Cancelled, 'transport_skipped'),
        };
    }
}
