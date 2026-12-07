<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

use App\Enums\Llm\OperationPurpose;
use App\Services\Llm\Schema\CanonicalJson;

/** Integer microcurrency; rates are per million tokens, storage per token-hour. */
final readonly class PricingSnapshot
{
    public string $json;

    /** @var numeric-string */
    public string $upperBound;

    public int $schemaVersion;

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
        int $schemaVersion = 1,
        public ?int $cacheWrite30mPerMillion = null,
        public ?int $cacheWrite12hPerMillion = null,
        public ?int $longContextThresholdTokens = null,
        public ?string $longContextInputMultiplier = null,
        public ?string $longContextOutputMultiplier = null,
        public ?string $serviceTier = null,
        public ?string $tierMultiplier = null,
        public ?string $regionalMultiplier = null,
        public ?string $plannedCacheTtl = null,
    ) {
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $version === '' || $boundEvidence === ''
            || strtotime($validUntil) === false || $schemaVersion < 1) {
            throw new \InvalidArgumentException('pricing_configuration_hold');
        }
        $bounded = [$inputMaxTokens, $outputMaxTokens, $thinkingMaxTokens, $inputPerMillion, $outputPerMillion,
            $thinkingPerMillion, $fixedCharge, $cacheCreateCharge, $storageTokenHoursMax, $storagePerTokenHour];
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
        if ($longContextThresholdTokens !== null && ($longContextThresholdTokens < 1 || $longContextThresholdTokens > 1_000_000_000)) {
            throw new \InvalidArgumentException('Invalid long-context threshold.');
        }
        foreach ([$longContextInputMultiplier, $longContextOutputMultiplier, $tierMultiplier, $regionalMultiplier] as $multiplier) {
            self::normalizeMultiplier($multiplier);
        }
        if ($serviceTier !== null && ($serviceTier === '' || strlen($serviceTier) > 32)) {
            throw new \InvalidArgumentException('Invalid service tier.');
        }
        if ($plannedCacheTtl !== null && ! in_array($plannedCacheTtl, ['none', '30m', '12h'], true)) {
            throw new \InvalidArgumentException('Invalid planned cache TTL.');
        }

        $hasV2Fields = $cacheWrite30mPerMillion !== null
            || $cacheWrite12hPerMillion !== null
            || $longContextThresholdTokens !== null
            || $longContextInputMultiplier !== null
            || $longContextOutputMultiplier !== null
            || $serviceTier !== null
            || $tierMultiplier !== null
            || $regionalMultiplier !== null
            || $plannedCacheTtl !== null;
        $this->schemaVersion = $hasV2Fields ? max(2, $schemaVersion) : $schemaVersion;

        $longContextActive = $longContextThresholdTokens !== null && $inputMaxTokens > $longContextThresholdTokens;
        $inputLongMult = self::normalizeMultiplier($longContextActive ? $longContextInputMultiplier : null);
        $outputLongMult = self::normalizeMultiplier($longContextActive ? $longContextOutputMultiplier : null);
        $commonMult = bcmul(self::normalizeMultiplier($tierMultiplier), self::normalizeMultiplier($regionalMultiplier), 8);

        $effectiveInputRate = match ($plannedCacheTtl) {
            '30m' => max($inputPerMillion, $cacheWrite30mPerMillion ?? $inputPerMillion),
            '12h' => max($inputPerMillion, $cacheWrite12hPerMillion ?? $inputPerMillion),
            default => $inputPerMillion,
        };

        $inputCost = bcmul(bcmul((string) $inputMaxTokens, (string) $effectiveInputRate, 8), bcmul($inputLongMult, $commonMult, 8), 8);
        $outputCost = bcmul(bcmul((string) $outputMaxTokens, (string) $outputPerMillion, 8), bcmul($outputLongMult, $commonMult, 8), 8);
        $thinkingCost = $thinkingIncludedInOutput
            ? '0.00000000'
            : bcmul(bcmul((string) $thinkingMaxTokens, (string) $thinkingPerMillion, 8), bcmul($outputLongMult, $commonMult, 8), 8);

        $tokens = bcadd(bcadd($inputCost, $outputCost, 8), $thinkingCost, 8);
        $micros = bcadd(self::ceilMicros($tokens), bcadd((string) $fixedCharge, (string) $cacheCreateCharge, 0), 0);
        $micros = bcadd($micros, bcmul((string) $storageTokenHoursMax, (string) $storagePerTokenHour, 0), 0);
        if (bccomp($micros, '1000000000000000') > 0) {
            throw new \InvalidArgumentException('Unbounded pricing.');
        }
        $this->upperBound = bcdiv($micros, '1000000', 8);
        $encoded = ['version' => $version, 'currency' => $currency, 'purpose' => $purpose->value,
            'units' => 'microcurrency_per_million_tokens', 'input_max_tokens' => $inputMaxTokens, 'output_max_tokens' => $outputMaxTokens,
            'thinking_max_tokens' => $thinkingMaxTokens, 'thinking_included_in_output' => $thinkingIncludedInOutput,
            'input_per_million' => $inputPerMillion, 'output_per_million' => $outputPerMillion, 'thinking_per_million' => $thinkingPerMillion,
            'fixed_charge' => $fixedCharge, 'cache_create_charge' => $cacheCreateCharge, 'storage_token_hours_max' => $storageTokenHoursMax,
            'storage_per_token_hour' => $storagePerTokenHour, 'bound_evidence' => $boundEvidence, 'valid_until' => $validUntil, 'upper_bound' => $this->upperBound];
        if ($cachedInputPerMillion !== null) {
            $encoded['cached_input_per_million'] = $cachedInputPerMillion;
        }
        if ($this->schemaVersion >= 2) {
            $encoded['schema_version'] = $this->schemaVersion;
            $encoded['cache_write_30m_per_million'] = $cacheWrite30mPerMillion;
            $encoded['cache_write_12h_per_million'] = $cacheWrite12hPerMillion;
            $encoded['long_context_threshold_tokens'] = $longContextThresholdTokens;
            $encoded['long_context_input_multiplier'] = $longContextInputMultiplier;
            $encoded['long_context_output_multiplier'] = $longContextOutputMultiplier;
            $encoded['service_tier'] = $serviceTier;
            $encoded['tier_multiplier'] = $tierMultiplier;
            $encoded['regional_multiplier'] = $regionalMultiplier;
            $encoded['planned_cache_ttl'] = $plannedCacheTtl;
        }
        $this->json = CanonicalJson::encode($encoded);
    }

    public static function restore(string $json): self
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot.');
        }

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
            cachedInputPerMillion: self::nullableIntField($data, 'cached_input_per_million'),
            schemaVersion: array_key_exists('schema_version', $data) ? self::intField($data, 'schema_version') : 1,
            cacheWrite30mPerMillion: self::nullableIntField($data, 'cache_write_30m_per_million'),
            cacheWrite12hPerMillion: self::nullableIntField($data, 'cache_write_12h_per_million'),
            longContextThresholdTokens: self::nullableIntField($data, 'long_context_threshold_tokens'),
            longContextInputMultiplier: self::nullableStringField($data, 'long_context_input_multiplier'),
            longContextOutputMultiplier: self::nullableStringField($data, 'long_context_output_multiplier'),
            serviceTier: self::nullableStringField($data, 'service_tier'),
            tierMultiplier: self::nullableStringField($data, 'tier_multiplier'),
            regionalMultiplier: self::nullableStringField($data, 'regional_multiplier'),
            plannedCacheTtl: self::nullableStringField($data, 'planned_cache_ttl'),
        );
    }

    /** @return numeric-string */
    public function calculateActualCost(ProviderUsage $usage): string
    {
        $cachedRate = $this->cachedInputPerMillion ?? $this->inputPerMillion;
        $totalInput = $usage->uncachedInput + $usage->cachedInput;
        $longContextActive = $this->longContextThresholdTokens !== null && $totalInput > $this->longContextThresholdTokens;
        $inputLongMult = self::normalizeMultiplier($longContextActive ? $this->longContextInputMultiplier : null);
        $outputLongMult = self::normalizeMultiplier($longContextActive ? $this->longContextOutputMultiplier : null);
        $commonMult = bcmul(self::normalizeMultiplier($this->tierMultiplier), self::normalizeMultiplier($this->regionalMultiplier), 8);
        $inputMult = bcmul($inputLongMult, $commonMult, 8);
        $outputMult = bcmul($outputLongMult, $commonMult, 8);

        $uncachedTokens = bcmul(bcmul((string) $usage->uncachedInput, (string) $this->inputPerMillion, 8), $inputMult, 8);
        $cachedTokens = bcmul(bcmul((string) $usage->cachedInput, (string) $cachedRate, 8), $inputMult, 8);
        $output = (string) $usage->output;
        $thinking = (string) $usage->thinking;
        if ($this->thinkingIncludedInOutput) {
            $output = bcadd($output, $thinking, 0);
            $thinking = '0';
        }
        $outputCost = bcmul(bcmul($output, (string) $this->outputPerMillion, 8), $outputMult, 8);
        $thinkingCost = bcmul(bcmul($thinking, (string) $this->thinkingPerMillion, 8), $outputMult, 8);
        $tokens = bcadd(bcadd($uncachedTokens, $cachedTokens, 8), bcadd($outputCost, $thinkingCost, 8), 8);
        $micros = self::ceilMicros($tokens);
        $charges = bcadd((string) $this->fixedCharge, (string) $this->cacheCreateCharge, 0);
        $storage = bcmul((string) $usage->cacheStorageTokenHours, (string) $this->storagePerTokenHour, 0);

        return bcdiv(bcadd(bcadd($micros, $charges, 0), $storage, 0), '1000000', 8);
    }

    /** @return numeric-string */
    private static function normalizeMultiplier(?string $multiplier): string
    {
        if ($multiplier === null) {
            return '1.0';
        }

        if (preg_match('/^\d+(?:\.\d+)?$/D', $multiplier) !== 1 || ! is_numeric($multiplier)
            || bccomp($multiplier, '0', 8) <= 0 || bccomp($multiplier, '1000', 8) > 0) {
            throw new \InvalidArgumentException('Invalid pricing multiplier.');
        }

        return $multiplier;
    }

    /** @return numeric-string */
    private static function ceilMicros(string $tokenNanocents): string
    {
        $normalized = is_numeric($tokenNanocents) ? $tokenNanocents : '0';
        $quotient = bcdiv($normalized, '1000000', 0);
        $remainder = bcsub($normalized, bcmul($quotient, '1000000', 8), 8);

        return bccomp($remainder, '0', 8) > 0 ? bcadd($quotient, '1', 0) : $quotient;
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
    private static function intField(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw new \InvalidArgumentException('Invalid pricing snapshot field: '.$key);
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private static function nullableIntField(array $data, string $key): ?int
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
