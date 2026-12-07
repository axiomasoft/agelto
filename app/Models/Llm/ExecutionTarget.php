<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Доступная пара (account_id, model_id) для исполнения запросов с локальными и удалёнными оверрайдами.
 *
 * @property string $id
 * @property string $account_id
 * @property int $model_id
 * @property string $remote_model_id
 * @property string $quota_group
 * @property list<string> $allowed_efforts
 * @property string|null $default_effort
 * @property int|null $context_window_override
 * @property array<string, mixed> $capabilities_override
 * @property array<string, mixed>|null $pricing_override
 * @property string $availability
 * @property CarbonImmutable|null $cooldown_until
 * @property int $priority
 * @property int|null $catalog_revision
 * @property bool $is_available_remote
 * @property bool $locally_enabled
 * @property CarbonImmutable $synced_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read LlmAccount|null $account
 * @property-read LlmModel|null $model
 */
#[Fillable([
    'id',
    'account_id',
    'model_id',
    'remote_model_id',
    'quota_group',
    'allowed_efforts',
    'default_effort',
    'context_window_override',
    'capabilities_override',
    'pricing_override',
    'availability',
    'cooldown_until',
    'priority',
    'catalog_revision',
    'is_available_remote',
    'locally_enabled',
    'synced_at',
])]
#[Table(name: 'llm_execution_targets', keyType: 'string', incrementing: false)]
final class ExecutionTarget extends Model
{
    public const array UNAVAILABLE_FOR_NEW_RUNS = ['disabled', 'auth_expired', 'balance_exhausted', 'quota_exhausted'];

    protected static function booted(): void
    {
        self::creating(static function (self $target): void {
            $id = $target->getAttribute('id');
            if (! is_string($id) || $id === '') {
                $target->id = (string) Str::uuid7();
            }
        });

        self::saving(static function (self $target): void {
            $remoteModelId = $target->getAttribute('remote_model_id');
            if (is_string($remoteModelId) && $remoteModelId !== '') {
                LlmModel::assertAllowedModelKey($remoteModelId);
            }
        });
    }

    /** @return BelongsTo<LlmAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LlmAccount::class, 'account_id');
    }

    /** @return BelongsTo<LlmModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(LlmModel::class, 'model_id');
    }

    /** @param Builder<self> $query */
    public function scopeSelectable(Builder $query): void
    {
        $query->where('is_available_remote', true)
            ->where('locally_enabled', true)
            ->whereNotIn('availability', self::UNAVAILABLE_FOR_NEW_RUNS)
            ->where(static function (Builder $availabilityQuery): void {
                $availabilityQuery->where('availability', '<>', 'cooldown')
                    ->orWhere(static function (Builder $expiredCooldown): void {
                        $expiredCooldown->whereNotNull('cooldown_until')
                            ->whereRaw('cooldown_until <= clock_timestamp()');
                    });
            })
            ->where(static function (Builder $cooldownQuery): void {
                $cooldownQuery->whereNull('cooldown_until')
                    ->orWhereRaw('cooldown_until <= clock_timestamp()');
            })
            ->whereHas('model', static function (Builder $modelQuery): void {
                /** @var Builder<LlmModel> $modelQuery */
                $modelQuery->where('is_active', true);
            })
            ->whereHas('account', static function (Builder $accountQuery): void {
                /** @var Builder<LlmAccount> $accountQuery */
                $accountQuery->selectable();
            });
    }

    /** @param Builder<self> $query */
    public function scopeAgentHubSelectable(Builder $query): void
    {
        $query->selectable()
            ->whereHas('account', static function (Builder $accountQuery): void {
                /** @var Builder<LlmAccount> $accountQuery */
                $accountQuery->whereIn('execution_via', ['agenthub_cli', 'agenthub_api'])
                    ->whereRaw("remote_connection_id IS NOT NULL AND remote_connection_id <> ''")
                    ->whereRaw("remote_account_id IS NOT NULL AND remote_account_id::text <> ''");
            });
    }

    public function effectiveContextWindow(): int
    {
        return $this->context_window_override ?? $this->model->context_window_tokens ?? 0;
    }

    /** @return array<string, mixed> */
    public function effectiveCapabilities(): array
    {
        $base = $this->model->capabilities ?? [];
        $override = $this->capabilities_override ?? [];

        /** @var array<string, mixed> $merged */
        $merged = array_replace($base, $override);

        return $merged;
    }

    /** @return array<string, mixed> */
    public function effectivePricing(): array
    {
        if ($this->pricing_override !== null) {
            return $this->pricing_override;
        }

        return $this->model->pricing ?? [];
    }

    /** @return list<string> */
    public function effectiveAllowedEfforts(): array
    {
        if ($this->isAgentHubTarget()) {
            return $this->allowed_efforts ?? [];
        }

        $allowed = $this->allowed_efforts ?? [];
        if ($allowed !== []) {
            return $allowed;
        }

        return $this->model->allowed_efforts ?? [];
    }

    public function effectiveDefaultEffort(): ?string
    {
        if ($this->isAgentHubTarget()) {
            return $this->default_effort;
        }

        return $this->default_effort ?? $this->model?->default_effort;
    }

    private function isAgentHubTarget(): bool
    {
        return in_array($this->account?->execution_via, ['agenthub_cli', 'agenthub_api'], true);
    }

    protected function casts(): array
    {
        return [
            'model_id' => 'integer',
            'allowed_efforts' => 'array',
            'context_window_override' => 'integer',
            'capabilities_override' => 'array',
            'pricing_override' => 'array',
            'cooldown_until' => 'immutable_datetime',
            'priority' => 'integer',
            'catalog_revision' => 'integer',
            'is_available_remote' => 'boolean',
            'locally_enabled' => 'boolean',
            'synced_at' => 'immutable_datetime',
        ];
    }
}
