<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Снимок квот аккаунта LLM-провайдера по квотной группе (композитный ключ account_id + quota_group).
 *
 * @property string $account_id
 * @property string $quota_group
 * @property string $window_5h_state
 * @property float|null $window_5h_used_fraction
 * @property CarbonImmutable|null $window_5h_resets_at
 * @property string $window_7d_state
 * @property float|null $window_7d_used_fraction
 * @property CarbonImmutable|null $window_7d_resets_at
 * @property list<array<string, mixed>> $extra_windows
 * @property int|null $daily_budget_used_micros
 * @property int|null $daily_budget_limit_micros
 * @property CarbonImmutable|null $cooldown_until
 * @property CarbonImmutable|null $probed_at
 * @property CarbonImmutable $synced_at
 * @property-read LlmAccount $account
 */
#[Fillable([
    'account_id',
    'quota_group',
    'window_5h_state',
    'window_5h_used_fraction',
    'window_5h_resets_at',
    'window_7d_state',
    'window_7d_used_fraction',
    'window_7d_resets_at',
    'extra_windows',
    'daily_budget_used_micros',
    'daily_budget_limit_micros',
    'cooldown_until',
    'probed_at',
    'synced_at',
])]
#[Table(name: 'llm_account_quota_snapshots', key: 'account_id', keyType: 'string', incrementing: false, timestamps: false)]
final class LlmAccountQuotaSnapshot extends Model
{
    /** @return BelongsTo<LlmAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LlmAccount::class, 'account_id');
    }

    protected function casts(): array
    {
        return [
            'window_5h_used_fraction' => 'float',
            'window_5h_resets_at' => 'immutable_datetime',
            'window_7d_used_fraction' => 'float',
            'window_7d_resets_at' => 'immutable_datetime',
            'extra_windows' => 'array',
            'daily_budget_used_micros' => 'integer',
            'daily_budget_limit_micros' => 'integer',
            'cooldown_until' => 'immutable_datetime',
            'probed_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
        ];
    }
}
