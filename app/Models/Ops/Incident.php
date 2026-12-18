<?php

declare(strict_types=1);

namespace App\Models\Ops;

use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\State;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $environment
 * @property string $scope
 * @property string $rule_id
 * @property string $fingerprint
 * @property State $state
 * @property Severity $severity
 * @property int $version
 * @property int $observations
 * @property int $breaches
 * @property int $recoveries
 * @property CarbonImmutable $first_seen
 * @property CarbonImmutable $last_seen
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $acknowledged_at
 */
#[Table(name: 'prc_ops_incidents', timestamps: false)]
final class Incident extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'state' => State::class,
            'severity' => Severity::class,
            'version' => 'integer',
            'observations' => 'integer',
            'breaches' => 'integer',
            'recoveries' => 'integer',
            'first_seen' => 'immutable_datetime',
            'last_seen' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
        ];
    }
}
