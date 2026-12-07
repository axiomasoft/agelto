<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Каноническая модель единого LLM-каталога (тарифы в целых microUSD за 1M токенов).
 *
 * @property int $id
 * @property string $model_key
 * @property string $vendor
 * @property string $display_name
 * @property string $complexity_tier
 * @property int $context_window_tokens
 * @property int|null $long_context_threshold_tokens
 * @property int $max_output_tokens
 * @property list<string> $allowed_efforts
 * @property string|null $default_effort
 * @property array<string, mixed> $capabilities
 * @property array<string, mixed> $pricing
 * @property CarbonImmutable|null $knowledge_cutoff_date
 * @property CarbonImmutable|null $eol_date
 * @property string|null $successor_model_key
 * @property bool $is_active
 * @property int $sort_order
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, ExecutionTarget> $executionTargets
 * @property-read Collection<int, LlmRoutingPolicy> $routingPolicies
 */
#[Fillable([
    'model_key',
    'vendor',
    'display_name',
    'complexity_tier',
    'context_window_tokens',
    'long_context_threshold_tokens',
    'max_output_tokens',
    'allowed_efforts',
    'default_effort',
    'capabilities',
    'pricing',
    'knowledge_cutoff_date',
    'eol_date',
    'successor_model_key',
    'is_active',
    'sort_order',
])]
#[Table(name: 'llm_models')]
final class LlmModel extends Model
{
    public const array BANNED_MODEL_KEYS = [
        'gemini-4-argon',
        'gpt-6.1-tera',
    ];

    public const array BANNED_SUFFIXES = [
        '-latest',
        '-healthcare',
        '-cyber',
    ];

    public static function isBannedModelKey(string $modelKey): bool
    {
        if (in_array($modelKey, self::BANNED_MODEL_KEYS, true)) {
            return true;
        }

        foreach (self::BANNED_SUFFIXES as $suffix) {
            if (str_ends_with($modelKey, $suffix)) {
                return true;
            }
        }

        return false;
    }

    public static function assertAllowedModelKey(string $modelKey): void
    {
        if ($modelKey === 'gpt-6.1-tera') {
            throw new InvalidArgumentException("Invalid model_key 'gpt-6.1-tera': expected canonical 'gpt-6.1-terra'.");
        }

        if (self::isBannedModelKey($modelKey)) {
            throw new InvalidArgumentException("Model '{$modelKey}' is banned from the LLM catalog.");
        }
    }

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            self::assertAllowedModelKey($model->model_key);

            $capabilities = $model->capabilities ?? [];
            if (($capabilities['allows_free_tier_commercial'] ?? false) === true) {
                throw new InvalidArgumentException('Commercial Free Tier usage is prohibited.');
            }
        });
    }

    /** @return HasMany<ExecutionTarget, $this> */
    public function executionTargets(): HasMany
    {
        return $this->hasMany(ExecutionTarget::class, 'model_id');
    }

    /** @return HasMany<LlmRoutingPolicy, $this> */
    public function routingPolicies(): HasMany
    {
        return $this->hasMany(LlmRoutingPolicy::class, 'model_id');
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function capability(string $key, mixed $default = null): mixed
    {
        return $this->capabilities[$key] ?? $default;
    }

    public function supportsCapability(string $key): bool
    {
        return ($this->capabilities[$key] ?? false) === true;
    }

    public function pricingSchemaVersion(): int
    {
        return $this->pricingInt('schema_version', 1);
    }

    public function inputPer1mMicros(): int
    {
        return $this->pricingInt('input_per_1m');
    }

    public function cachedInputPer1mMicros(): int
    {
        return $this->pricingInt('cached_input_per_1m', $this->inputPer1mMicros());
    }

    public function cacheWrite30mPer1mMicros(): ?int
    {
        return $this->nullablePricingInt(
            'cache_write_30m_per_1m',
            'cache_write_30m_per_1m_usd',
        );
    }

    public function cacheWrite12hPer1mMicros(): ?int
    {
        return $this->nullablePricingInt(
            'cache_write_12h_per_1m',
            'cache_write_12h_per_1m_usd',
        );
    }

    public function outputPer1mMicros(): int
    {
        return $this->pricingInt('output_per_1m');
    }

    public function thinkingPer1mMicros(): int
    {
        return $this->pricingInt('thinking_per_1m', $this->outputPer1mMicros());
    }

    public function thinkingIncludedInOutput(): bool
    {
        return (bool) ($this->pricing['thinking_included_in_output'] ?? true);
    }

    public function longContextInputMultiplier(): string
    {
        return $this->pricingString('long_context_input_multiplier', '1.0');
    }

    public function longContextOutputMultiplier(): string
    {
        return $this->pricingString('long_context_output_multiplier', '1.0');
    }

    private function nullablePricingInt(string $key, ?string $fallbackKey = null): ?int
    {
        foreach ([$key, $fallbackKey] as $candidate) {
            if ($candidate === null) {
                continue;
            }
            $value = $this->pricing[$candidate] ?? null;
            if (is_int($value)) {
                return $value;
            }
            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    private function pricingInt(string $key, int $default = 0): int
    {
        $value = $this->pricing[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    private function pricingString(string $key, string $default): string
    {
        $value = $this->pricing[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    protected function casts(): array
    {
        return [
            'context_window_tokens' => 'integer',
            'long_context_threshold_tokens' => 'integer',
            'max_output_tokens' => 'integer',
            'allowed_efforts' => 'array',
            'capabilities' => 'array',
            'pricing' => 'array',
            'knowledge_cutoff_date' => 'immutable_date',
            'eol_date' => 'immutable_date',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
