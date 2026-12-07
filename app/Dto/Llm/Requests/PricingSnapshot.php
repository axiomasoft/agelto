<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

use App\Enums\Llm\OperationPurpose;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Schema\CanonicalJson;

/**
 * Immutable pricing snapshot (Schema v2 with v1 backwards compatibility).
 * Rates are integer microcurrency per 1,000,000 tokens; storage is per token-hour.
 */
final readonly class PricingSnapshot
{
    public string $json;

    /** @var numeric-string */
    public string $upperBound;

    /** @var numeric-string */
    public string $longContextInputMultiplier;

    /** @var numeric-string */
    public string $longContextOutputMultiplier;

    /** @var numeric-string */
    public string $tierMultiplier;

    /** @var numeric-string */
    public string $regionalMultiplier;

    public string $plannedCacheTtl;

    public function __construct(
        public string $currency,
        public string $version,
        public OperationPurpose $purpose,
        public int $inputMaxTokens,
        public int $outputMaxTokens,
        public int $thinkingMaxTokens,
        public bool $thinkingIncludedInOutput,
        public int $inputPerMillion,
        public int $outputPerMillion,
        public int $thinkingPerMillion,
        public int $fixedCharge,
        public int $cacheCreateCharge,
        public int $storageTokenHoursMax,
        public int $storagePerTokenHour,
        public string $boundEvidence,
        public string $validUntil,
        public ?int $cachedInputPerMillion = null,
        public int $schemaVersion = 1,
        public ?int $cacheWrite30mPerMillion = null,
        public ?int $cacheWrite12hPerMillion = null,
        public ?int $longContextThresholdTokens = null,
        ?string $longContextInputMultiplier = null,
        ?string $longContextOutputMultiplier = null,
        public ?string $serviceTier = null,
        ?string $tierMultiplier = null,
        ?string $regionalMultiplier = null,
        ?string $plannedCacheTtl = null,
    ) {
        $resolvedPlannedTtl = $plannedCacheTtl ?? 'none';
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $version === '' || $boundEvidence === ''
            || strtotime($validUntil) === false || ! in_array($schemaVersion, [1, 2], true)
            || ! in_array($resolvedPlannedTtl, ['none', '30m', '12h'], true)) {
            throw new \InvalidArgumentException('pricing_configuration_hold');
        }
        $this->plannedCacheTtl = $resolvedPlannedTtl;

        $bounded = [
            $inputMaxTokens,
            $outputMaxTokens,
            $thinkingMaxTokens,
            $inputPerMillion,
            $outputPerMillion,
            $thinkingPerMillion,
            $fixedCharge,
            $cacheCreateCharge,
            $storageTokenHoursMax,
            $storagePerTokenHour,
        ];
        foreach ([$cachedInputPerMillion, $cacheWrite30mPerMillion, $cacheWrite12hPerMillion] as $optionalRate) {
            if ($optionalRate !== null) {
                $bounded[] = $optionalRate;
            }
        }
        foreach ($bounded as $value) {
            if ($value < 0 || $value > 1_000_000_000_000) {
                throw new \InvalidArgumentException('Unbounded pricing.');
            }
        }
        if ($longContextThresholdTokens !== null && ($longContextThresholdTokens < 1 || $longContextThresholdTokens > 1_000_000_000_000)) {
            throw new \InvalidArgumentException('Unbounded pricing.');
        }
        if ($serviceTier !== null && ($serviceTier === '' || strlen($serviceTier) > 32)) {
            throw new \InvalidArgumentException('Invalid service tier.');
        }

        $this->longContextInputMultiplier = self::validatedMultiplier($longContextInputMultiplier ?? '1.0', 'long_context_input_multiplier');
        $this->longContextOutputMultiplier = self::validatedMultiplier($longContextOutputMultiplier ?? '1.0', 'long_context_output_multiplier');
        $this->tierMultiplier = self::validatedMultiplier($tierMultiplier ?? '1.0', 'tier_multiplier');
        $this->regionalMultiplier = self::validatedMultiplier($regionalMultiplier ?? '1.0', 'regional_multiplier');

        if ($schemaVersion === 1 && ($cacheWrite30mPerMillion !== null
            || $cacheWrite12hPerMillion !== null
            || $longContextThresholdTokens !== null
            || bccomp($this->longContextInputMultiplier, '1.0', 6) !== 0
            || bccomp($this->longContextOutputMultiplier, '1.0', 6) !== 0
            || bccomp($this->tierMultiplier, '1.0', 6) !== 0
            || bccomp($this->regionalMultiplier, '1.0', 6) !== 0
            || $this->plannedCacheTtl !== 'none')) {
            throw new \InvalidArgumentException('v2 pricing fields are not permitted when schema_version === 1.');
        }

        $micros = CostMath::upperBoundMicros($this, $this->plannedCacheTtl);
        if (bccomp($micros, '1000000000000000', 0) > 0) {
            throw new \InvalidArgumentException('Unbounded pricing.');
        }
        $this->upperBound = bcdiv($micros, '1000000', 8);

        $encoded = [
            'version' => $version,
            'currency' => $currency,
            'purpose' => $purpose->value,
            'units' => 'microcurrency_per_million_tokens',
            'input_max_tokens' => $inputMaxTokens,
            'output_max_tokens' => $outputMaxTokens,
            'thinking_max_tokens' => $thinkingMaxTokens,
            'thinking_included_in_output' => $thinkingIncludedInOutput,
            'input_per_million' => $inputPerMillion,
            'output_per_million' => $outputPerMillion,
            'thinking_per_million' => $thinkingPerMillion,
            'fixed_charge' => $fixedCharge,
            'cache_create_charge' => $cacheCreateCharge,
            'storage_token_hours_max' => $storageTokenHoursMax,
            'storage_per_token_hour' => $storagePerTokenHour,
            'bound_evidence' => $boundEvidence,
            'valid_until' => $validUntil,
            'upper_bound' => $this->upperBound,
        ];
        if ($cachedInputPerMillion !== null) {
            $encoded['cached_input_per_million'] = $cachedInputPerMillion;
        }
        if ($schemaVersion >= 2) {
            $encoded['schema_version'] = $schemaVersion;
            $encoded['long_context_input_multiplier'] = $this->longContextInputMultiplier;
            $encoded['long_context_output_multiplier'] = $this->longContextOutputMultiplier;
            $encoded['tier_multiplier'] = $this->tierMultiplier;
            $encoded['regional_multiplier'] = $this->regionalMultiplier;
            $encoded['planned_cache_ttl'] = $this->plannedCacheTtl;
            if ($cacheWrite30mPerMillion !== null) {
                $encoded['cache_write_30m_per_million'] = $cacheWrite30mPerMillion;
            }
            if ($cacheWrite12hPerMillion !== null) {
                $encoded['cache_write_12h_per_million'] = $cacheWrite12hPerMillion;
            }
            if ($longContextThresholdTokens !== null) {
                $encoded['long_context_threshold_tokens'] = $longContextThresholdTokens;
            }
            if ($serviceTier !== null) {
                $encoded['service_tier'] = $serviceTier;
            }
        }
        $this->json = CanonicalJson::encode($encoded);
    }

    public static function fromModel(
        LlmModel $model,
        OperationPurpose $purpose,
        int $inputMaxTokens,
        int $outputMaxTokens,
        int $thinkingMaxTokens,
        string $boundEvidence,
        string $validUntil,
        string $tierMultiplier = '1.0',
        string $regionalMultiplier = '1.0',
        string $plannedCacheTtl = 'none',
        string $version = 'catalog/2',
        ?string $serviceTier = null,
    ): self {
        $currency = is_string($model->pricing['currency'] ?? null) ? $model->pricing['currency'] : 'USD';

        return new self(
            currency: $currency,
            version: $version,
            purpose: $purpose,
            inputMaxTokens: $inputMaxTokens,
            outputMaxTokens: $outputMaxTokens,
            thinkingMaxTokens: $thinkingMaxTokens,
            thinkingIncludedInOutput: $model->thinkingIncludedInOutput(),
            inputPerMillion: $model->inputPer1mMicros(),
            outputPerMillion: $model->outputPer1mMicros(),
            thinkingPerMillion: $model->thinkingPer1mMicros(),
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: $boundEvidence,
            validUntil: $validUntil,
            cachedInputPerMillion: $model->cachedInputPer1mMicros(),
            schemaVersion: 2,
            cacheWrite30mPerMillion: $model->cacheWrite30mPer1mMicros(),
            cacheWrite12hPerMillion: $model->cacheWrite12hPer1mMicros(),
            longContextThresholdTokens: $model->long_context_threshold_tokens,
            longContextInputMultiplier: $model->longContextInputMultiplier(),
            longContextOutputMultiplier: $model->longContextOutputMultiplier(),
            serviceTier: $serviceTier,
            tierMultiplier: $tierMultiplier,
            regionalMultiplier: $regionalMultiplier,
            plannedCacheTtl: $plannedCacheTtl,
        );
    }

    public static function restore(string $json): self
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot.');
        }

        $schemaVersion = array_key_exists('schema_version', $data)
            ? self::intField($data, 'schema_version')
            : 1;

        return new self(
            currency: self::stringField($data, 'currency'),
            version: self::stringField($data, 'version'),
            purpose: OperationPurpose::from(self::stringField($data, 'purpose')),
            inputMaxTokens: self::intField($data, 'input_max_tokens'),
            outputMaxTokens: self::intField($data, 'output_max_tokens'),
            thinkingMaxTokens: self::intField($data, 'thinking_max_tokens'),
            thinkingIncludedInOutput: self::boolField($data, 'thinking_included_in_output'),
            inputPerMillion: self::intField($data, 'input_per_million'),
            outputPerMillion: self::intField($data, 'output_per_million'),
            thinkingPerMillion: self::intField($data, 'thinking_per_million'),
            fixedCharge: self::intField($data, 'fixed_charge'),
            cacheCreateCharge: self::intField($data, 'cache_create_charge'),
            storageTokenHoursMax: self::intField($data, 'storage_token_hours_max'),
            storagePerTokenHour: self::intField($data, 'storage_per_token_hour'),
            boundEvidence: self::stringField($data, 'bound_evidence'),
            validUntil: self::stringField($data, 'valid_until'),
            cachedInputPerMillion: self::optionalIntField($data, 'cached_input_per_million'),
            schemaVersion: $schemaVersion,
            cacheWrite30mPerMillion: self::optionalIntField($data, 'cache_write_30m_per_million'),
            cacheWrite12hPerMillion: self::optionalIntField($data, 'cache_write_12h_per_million'),
            longContextThresholdTokens: self::optionalIntField($data, 'long_context_threshold_tokens'),
            longContextInputMultiplier: self::optionalStringField($data, 'long_context_input_multiplier', '1.0'),
            longContextOutputMultiplier: self::optionalStringField($data, 'long_context_output_multiplier', '1.0'),
            serviceTier: self::nullableStringField($data, 'service_tier'),
            tierMultiplier: self::optionalStringField($data, 'tier_multiplier', '1.0'),
            regionalMultiplier: self::optionalStringField($data, 'regional_multiplier', '1.0'),
            plannedCacheTtl: self::optionalStringField($data, 'planned_cache_ttl', 'none'),
        );
    }

    /** @return numeric-string */
    public function calculateActualCost(ProviderUsage $usage): string
    {
        return CostMath::actualCostUsd($this, $usage);
    }

    public function calculateActualCostMicros(ProviderUsage $usage): int
    {
        return CostMath::actualCostMicros($this, $usage);
    }

    /** @return numeric-string */
    private static function validatedMultiplier(string $value, string $field): string
    {
        if (! is_numeric($value)
            || preg_match('/^(?:0|[1-9]\d{0,5})(?:\.\d{1,6})?$/D', $value) !== 1
            || bccomp($value, '0', 6) <= 0
            || bccomp($value, '100', 6) > 0) {
            throw new \InvalidArgumentException('Invalid pricing multiplier field: '.$field);
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot field: '.$key);
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private static function nullableStringField(array $data, string $key): ?string
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        return self::stringField($data, $key);
    }

    /** @param array<mixed> $data */
    private static function optionalStringField(array $data, string $key, string $default): string
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return $default;
        }

        return self::stringField($data, $key);
    }

    /** @param array<mixed> $data */
    private static function intField(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot field: '.$key);
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private static function optionalIntField(array $data, string $key): ?int
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        return self::intField($data, $key);
    }

    /** @param array<mixed> $data */
    private static function boolField(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (! is_bool($value)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot field: '.$key);
        }

        return $value;
    }
}
