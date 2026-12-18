<?php

declare(strict_types=1);

namespace App\Models\Ops;

use App\Services\Ops\Data\Checker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $environment
 * @property Checker $checker
 * @property CarbonImmutable $scheduled_for
 * @property CarbonImmutable $as_of
 * @property string $token
 * @property string $status
 * @property string $policy_version
 * @property bool $gap
 * @property array<string, mixed>|null $results
 * @property CarbonImmutable $lease_until
 * @property CarbonImmutable|null $finished_at
 */
#[Table(name: 'prc_ops_checks', timestamps: false)]
final class CheckSlot extends Model
{
    use HasUuids;

    // Keep the database clock precision when persisting a lease at the budget boundary.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'checker' => Checker::class,
            'scheduled_for' => 'immutable_datetime',
            'as_of' => 'immutable_datetime',
            'gap' => 'boolean',
            'results' => 'array',
            'lease_until' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
