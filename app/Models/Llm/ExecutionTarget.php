<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $connection_id
 * @property string $remote_account_id
 * @property string $remote_kind
 * @property string $remote_provider
 * @property string $account_label
 * @property string $model_id
 * @property string $display_name
 * @property list<string> $allowed_efforts
 * @property string|null $default_effort
 * @property array<string,mixed> $capabilities
 * @property array<string,mixed>|null $pricing
 * @property string $billing_mode
 * @property int $catalog_revision
 * @property bool $is_available_for_new_runs
 * @property bool $locally_enabled
 */
#[Table(name: 'llm_execution_targets')]
final class ExecutionTarget extends Model
{
    public const array UNAVAILABLE_FOR_NEW_RUNS = ['disabled', 'auth_expired'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'allowed_efforts' => 'array', 'capabilities' => 'array', 'pricing' => 'array',
            'cooldown_until' => 'immutable_datetime', 'synced_at' => 'immutable_datetime',
            'locally_enabled' => 'boolean', 'is_available_for_new_runs' => 'boolean',
            'catalog_revision' => 'integer',
        ];
    }

    /** @param Builder<self> $query */
    public function scopeSelectable(Builder $query): void
    {
        $query->where('is_available_for_new_runs', true)->where('locally_enabled', true)
            ->whereNotIn('availability', self::UNAVAILABLE_FOR_NEW_RUNS);
    }
}
