<?php

declare(strict_types=1);

namespace App\Models\Ops;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $incident_id
 * @property int $incident_version
 * @property string $event_type
 * @property CarbonImmutable $occurred_at
 * @property array<string, mixed> $snapshot
 */
#[Table(name: 'prc_ops_events', timestamps: false)]
final class Event extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'incident_version' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'snapshot' => 'array',
        ];
    }
}
