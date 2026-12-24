<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Ops\Delivery;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Models\Ops\Recipient;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\IncidentEventType;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PlanOpsDeliveries
{
    public function plan(Event $event, Incident $incident, Policy $policy): void
    {
        $targets = Recipient::query()
            ->where('environment', $incident->environment)
            ->whereNotNull('verified_at')->whereNull('revoked_at')
            ->whereExists(static function (Builder $query) use ($incident, $event): void {
                $query->from('prc_ops_subscriptions as s')
                    ->whereColumn('s.recipient_id', 'prc_ops_recipients.id')
                    ->whereNull('s.revoked_at')
                    ->where('s.rule_id', $incident->rule_id)
                    ->where('s.severity', $incident->severity->value)
                    ->where('s.event_type', $event->event_type);
            });

        if (! $policy->telegramEnabled) {
            $targets->where('channel', '!=', Channel::Telegram->value);
        }
        if ($event->event_type === IncidentEventType::Resolved->value) {
            $previous = Delivery::query()->whereIn('event_id', Event::query()
                ->select('id')->where('incident_id', $incident->id)->whereIn('event_type', [IncidentEventType::Opened->value, IncidentEventType::Escalated->value]));
            (clone $previous)->whereIn('state', [DeliveryState::Pending->value, DeliveryState::RetryWait->value])->update([
                'state' => DeliveryState::Cancelled->value,
                'receipt' => DB::raw(<<<'SQL'
                    coalesce(receipt, '{}'::jsonb) || '{"outcome":"suppressed","reason":"already_resolved"}'::jsonb
                    SQL),
            ]);
            // An in-flight alert may still be accepted. The sender waits for it and rechecks the receipt.
            $targets->whereIn('id', $previous->select('recipient_id')->whereIn('state', [DeliveryState::Accepted->value, DeliveryState::Sending->value]));
        }

        if ($policy->mode !== Mode::Live) {
            return;
        }

        foreach ($targets->get(['id', 'channel']) as $recipient) {
            $key = [$incident->environment, $incident->id, $event->event_type, $event->incident_version,
                $recipient->channel->value, $recipient->id];

            Delivery::query()->forceCreate([
                'delivery_key' => hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)),
                'environment' => $incident->environment,
                'event_id' => $event->id,
                'channel' => $recipient->channel,
                'recipient_id' => $recipient->id,
                'next_attempt_at' => $event->occurred_at,
            ]);
        }
    }
}
