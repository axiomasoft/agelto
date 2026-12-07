<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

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

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        return $this->applyCompositeKey($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        return $this->applyCompositeKey($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    private function applyCompositeKey(Builder $query): Builder
    {
        $accountId = $this->original['account_id'] ?? $this->getAttribute('account_id');
        $quotaGroup = $this->original['quota_group'] ?? $this->getAttribute('quota_group');

        if (! is_string($accountId) || $accountId === '' || ! is_string($quotaGroup) || $quotaGroup === '') {
            throw new InvalidArgumentException('Composite primary key (account_id, quota_group) is required for LlmAccountQuotaSnapshot.');
        }

        return $query
            ->where('account_id', '=', $accountId)
            ->where('quota_group', '=', $quotaGroup);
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
