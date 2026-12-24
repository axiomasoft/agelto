<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Models\Ops\Delivery;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Models\Ops\Recipient;
use App\Models\Ops\Subscription;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryOutcomeKey;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\IncidentEventType;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\DeadManSwitch;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\OpsSupervisorSettings;
use App\Support\Time\Monotonic;
use Illuminate\Contracts\Encryption\DecryptException;
use InvalidArgumentException;

final readonly class DeliverOpsNotifications
{
    public function __construct(
        private DeliveryOutbox $outbox,
        private SendOpsNotification $notifications,
        private DeadManSwitch $heartbeat,
    ) {}

    /** @return array<string, int> */
    public function run(string $environment, int $limit): array
    {
        $counts = [DeliveryOutcomeKey::Sent->value => 0, DeliveryOutcomeKey::Failed->value => 0, DeliveryOutcomeKey::Suppressed->value => 0, DeliveryOutcomeKey::RetryWait->value => 0, DeliveryOutcomeKey::Ambiguous->value => 0];
        $started = Monotonic::seconds();
        $settings = new OpsSupervisorSettings;
        $settings->refresh();
        if ($settings->mode !== Mode::Live->value) {
            return $counts;
        }

        for ($i = 0; $i < $limit && Monotonic::seconds() - $started < 45; $i++) {
            $claim = $this->outbox->claim($environment);
            if ($claim === null) {
                break;
            }
            $result = $claim instanceof DeliveryLease
                ? $this->outbox->finish($claim, $this->send($claim, $environment))
                : $claim;
            $counts[$result->outcome()]++;
        }

        if ($counts[DeliveryOutcomeKey::Ambiguous->value] === 0 && $counts[DeliveryOutcomeKey::Failed->value] === 0
            && ! Delivery::query()->where('environment', $environment)->where('state', DeliveryState::Ambiguous->value)->exists()) {
            $this->heartbeat->sender($this->outbox->oldestCriticalSeconds($environment));
        }

        return $counts;
    }

    private function send(DeliveryLease $lease, string $environment): DeliveryResult
    {
        $event = Event::query()->findOrFail($lease->eventId);
        $snapshot = $event->snapshot;
        $rule = data_get($snapshot, 'observation.check_id');
        $severity = $snapshot['severity'] ?? null;
        if (($snapshot['environment'] ?? null) !== $environment || ! is_string($rule) || ! is_string($severity)) {
            return new DeliveryResult(DeliveryState::Failed, 'invalid_snapshot');
        }

        $recipient = Recipient::query()->whereKey($lease->recipientId)->where('environment', $environment)
            ->where('channel', $lease->channel->value)->whereNotNull('verified_at')->whereNull('revoked_at')->first();
        if ($recipient === null || ! Subscription::query()->where('recipient_id', $recipient->id)
            ->where('rule_id', $rule)->where('severity', $severity)->where('event_type', $event->event_type)
            ->whereNull('revoked_at')->exists()) {
            return new DeliveryResult(DeliveryState::Cancelled, 'route_revoked');
        }

        if ($lease->channel === Channel::Telegram && ! (new AlertingAndDiagnosticsSettings)->telegram_alerts_enabled) {
            return new DeliveryResult(DeliveryState::Cancelled, 'telegram_disabled');
        }

        if ($event->event_type === IncidentEventType::Resolved->value) {
            $accepted = Delivery::query()->where('recipient_id', $recipient->id)->where('state', DeliveryState::Accepted->value)
                ->whereIn('event_id', Event::query()->select('id')->where('incident_id', $event->incident_id)
                    ->whereIn('event_type', [IncidentEventType::Opened->value, IncidentEventType::Escalated->value]))->exists();
            if (! $accepted) {
                return new DeliveryResult(DeliveryState::Cancelled, 'no_accepted_alert');
            }
        } elseif (Incident::query()->whereKey($event->incident_id)->whereNotNull('resolved_at')->exists()) {
            return new DeliveryResult(DeliveryState::Cancelled, 'already_resolved');
        }

        try {
            return $this->notifications->send($event, $lease->channel, $recipient->address);
        } catch (DecryptException|InvalidArgumentException) {
            return new DeliveryResult(DeliveryState::Failed, 'invalid_delivery');
        }
    }
}
