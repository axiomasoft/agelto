<?php

declare(strict_types=1);

namespace App\Models\Ops;

use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $event_id
 * @property string $recipient_id
 * @property DeliveryState $state
 * @property Channel $channel
 * @property CarbonImmutable $next_attempt_at
 * @property CarbonImmutable|null $lease_until
 * @property array<string, mixed>|null $receipt
 */
#[Table(name: 'prc_ops_deliveries', timestamps: false)]
final class Delivery extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'state' => DeliveryState::class,
            'channel' => Channel::class,
            'next_attempt_at' => 'immutable_datetime',
            'lease_until' => 'immutable_datetime',
            'receipt' => 'array',
        ];
    }
}
