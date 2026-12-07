<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

/**
 * Exact PHP 8.6 BCMath cost engine (zero float math).
 * Actual settled costs use banker's rounding (PHP_ROUND_HALF_EVEN) to integer microUSD;
 * pre-send upperBound reserves use strict ceiling so settled_amount <= upper_bound always holds.
 */
final class CostMath
{
    private const string MICROS_PER_USD = '1000000';

    /**
     * Banker's rounding (PHP_ROUND_HALF_EVEN) of non-negative rational $numerator / $denominator to integer.
     *
     * @param  numeric-string  $numerator  non-negative decimal string
     * @param  numeric-string  $denominator  positive decimal string (e.g. '1000000')
     */
    public static function divideHalfEvenInt(string $numerator, string $denominator): int
    {
        self::assertNonNegativeDecimal($numerator, 'numerator');
        self::assertPositiveDecimal($denominator, 'denominator');

        $scale = max(self::decimalScale($numerator), self::decimalScale($denominator));
        $scaleFactor = self::tenPow($scale);

        $scaledNum = bcmul($numerator, $scaleFactor, 0);
        $scaledDen = bcmul($denominator, $scaleFactor, 0);

        $quotient = bcdiv($scaledNum, $scaledDen, 0);
        $remainder = bcmod($scaledNum, $scaledDen, 0);
        $twiceRem = bcmul($remainder, '2', 0);
        $cmp = bccomp($twiceRem, $scaledDen, 0);

        if ($cmp > 0 || ($cmp === 0 && bcmod($quotient, '2', 0) === '1')) {
            $quotient = bcadd($quotient, '1', 0);
        }

        return self::toIntChecked($quotient, 'Calculated microUSD exceeds 64-bit integer range.');
    }

    /**
     * Exact ceiling of non-negative rational $numerator / $denominator as integer string.
     *
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @return numeric-string
     */
    public static function divideCeilStr(string $numerator, string $denominator): string
    {
        self::assertNonNegativeDecimal($numerator, 'numerator');
        self::assertPositiveDecimal($denominator, 'denominator');

        $scale = max(self::decimalScale($numerator), self::decimalScale($denominator));
        $scaleFactor = self::tenPow($scale);

        $scaledNum = bcmul($numerator, $scaleFactor, 0);
        $scaledDen = bcmul($denominator, $scaleFactor, 0);

        $quotient = bcdiv($scaledNum, $scaledDen, 0);
        $remainder = bcmod($scaledNum, $scaledDen, 0);

        if (bccomp($remainder, '0', 0) > 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        return $quotient;
    }

    /**
     * Converts a non-negative USD decimal string into integer microUSD via HALF_EVEN.
     *
     * @param  numeric-string  $usdAmount
     */
    public static function usdStringToMicros(string $usdAmount): int
    {
        self::assertNonNegativeDecimal($usdAmount, 'usdAmount');

        $scaled = self::exactMul($usdAmount, self::MICROS_PER_USD);

        return self::divideHalfEvenInt($scaled, '1');
    }

    /**
     * Actual request cost in integer microUSD (USD * 1_000_000), rounded via PHP_ROUND_HALF_EVEN.
     */
    public static function actualCostMicros(PricingSnapshot $p, ProviderUsage $u): int
    {
        $totalInput = bcadd(
            bcadd((string) $u->uncachedInput, (string) $u->cachedInput, 0),
            bcadd((string) $u->cacheWrite30m, (string) $u->cacheWrite12h, 0),
            0,
        );
        $isLongContext = $p->longContextThresholdTokens !== null
            && bccomp($totalInput, (string) $p->longContextThresholdTokens, 0) > 0;

        $longInMult = $isLongContext ? $p->longContextInputMultiplier : '1.0';
        $longOutMult = $isLongContext ? $p->longContextOutputMultiplier : '1.0';
        $effectiveTier = self::exactMul($p->tierMultiplier, $p->regionalMultiplier);

        $cachedRate = $p->cachedInputPerMillion ?? $p->inputPerMillion;
        $write30mRate = $p->cacheWrite30mPerMillion ?? $p->inputPerMillion;
        $write12hRate = $p->cacheWrite12hPerMillion ?? $p->inputPerMillion;

        // Sum of (tokens * microUSD_per_1M) = picodollars (10^-12 USD)
        $inPico = bcadd(
            bcadd(
                bcmul((string) $u->uncachedInput, (string) $p->inputPerMillion, 0),
                bcmul((string) $u->cachedInput, (string) $cachedRate, 0),
                0,
            ),
            bcadd(
                bcmul((string) $u->cacheWrite30m, (string) $write30mRate, 0),
                bcmul((string) $u->cacheWrite12h, (string) $write12hRate, 0),
                0,
            ),
            0,
        );
        $inPico = self::exactMul($inPico, $longInMult);

        // ProviderUsage::$output always excludes thinking tokens.
        // If thinkingIncludedInOutput is true (OpenAI), both bill at outputPerMillion (no double-counting).
        // If false (Gemini 4), output bills at outputPerMillion and thinking bills at thinkingPerMillion.
        $outTokens = $p->thinkingIncludedInOutput
            ? bcadd((string) $u->output, (string) $u->thinking, 0)
            : (string) $u->output;
        $thTokens = $p->thinkingIncludedInOutput ? '0' : (string) $u->thinking;

        $outPico = bcadd(
            bcmul($outTokens, (string) $p->outputPerMillion, 0),
            bcmul($thTokens, (string) $p->thinkingPerMillion, 0),
            0,
        );
        $outPico = self::exactMul($outPico, $longOutMult);

        $tokensPico = self::exactMul(self::exactAdd($inPico, $outPico), $effectiveTier);
        // Preserve original v1 upward-rounding settlement semantics for restored v1 snapshots;
        // v2 snapshots (schema_version >= 2) use exact PHP_ROUND_HALF_EVEN.
        $tokenMicros = $p->schemaVersion < 2
            ? self::toIntChecked(self::divideCeilStr($tokensPico, self::MICROS_PER_USD), 'Calculated actual cost microUSD exceeds 64-bit integer range.')
            : self::divideHalfEvenInt($tokensPico, self::MICROS_PER_USD);

        // Fixed and storage charges (0 for Gemini 4 Implicit Caching; >0 for legacy Gemini explicit cache)
        $storageMicros = bcmul((string) $u->cacheStorageTokenHours, (string) $p->storagePerTokenHour, 0);
        $fixedMicros = bcadd((string) $p->fixedCharge, (string) $p->cacheCreateCharge, 0);
        $totalMicros = bcadd(bcadd((string) $tokenMicros, $fixedMicros, 0), $storageMicros, 0);

        return self::toIntChecked($totalMicros, 'Calculated actual cost microUSD exceeds 64-bit integer range.');
    }

    /**
     * Actual request cost formatted as exact USD numeric(24,8).
     *
     * @return numeric-string
     */
    public static function actualCostUsd(PricingSnapshot $p, ProviderUsage $u): string
    {
        return bcdiv((string) self::actualCostMicros($p, $u), self::MICROS_PER_USD, 8);
    }

    /**
     * Conservative pre-send reservation upper bound in integer microUSD string (strictly ceiling).
     *
     * @return numeric-string
     */
    public static function upperBoundMicros(PricingSnapshot $p, ?string $plannedCacheTtl = null): string
    {
        $ttl = $plannedCacheTtl ?? $p->plannedCacheTtl;
        $mayExceedLong = $p->longContextThresholdTokens !== null
            && $p->inputMaxTokens > $p->longContextThresholdTokens;

        $longInMult = $mayExceedLong ? $p->longContextInputMultiplier : '1.0';
        $longOutMult = $mayExceedLong ? $p->longContextOutputMultiplier : '1.0';
        $effectiveTier = self::exactMul($p->tierMultiplier, $p->regionalMultiplier);

        if ($ttl === '30m' && $p->cacheWrite30mPerMillion === null) {
            throw new \InvalidArgumentException("PricingSnapshot requires explicit cache_write_30m_per_million rate for plannedCacheTtl='30m'.");
        }
        if ($ttl === '12h' && $p->cacheWrite12hPerMillion === null) {
            throw new \InvalidArgumentException("PricingSnapshot requires explicit cache_write_12h_per_million rate for plannedCacheTtl='12h'.");
        }

        $worstInputRate = match ($ttl) {
            '12h' => max($p->inputPerMillion, $p->cacheWrite12hPerMillion ?? 0, $p->cacheWrite30mPerMillion ?? 0),
            '30m' => max($p->inputPerMillion, $p->cacheWrite30mPerMillion ?? 0),
            default => $p->inputPerMillion,
        };
        if ($p->cachedInputPerMillion !== null) {
            $worstInputRate = max($worstInputRate, $p->cachedInputPerMillion);
        }

        $inPico = self::exactMul(bcmul((string) $p->inputMaxTokens, (string) $worstInputRate, 0), $longInMult);
        $outPico = bcmul((string) $p->outputMaxTokens, (string) $p->outputPerMillion, 0);
        if (! $p->thinkingIncludedInOutput) {
            $outPico = bcadd($outPico, bcmul((string) $p->thinkingMaxTokens, (string) $p->thinkingPerMillion, 0), 0);
        }
        $outPico = self::exactMul($outPico, $longOutMult);

        $totalPico = self::exactMul(self::exactAdd($inPico, $outPico), $effectiveTier);
        $micros = self::divideCeilStr($totalPico, self::MICROS_PER_USD);
        $micros = bcadd($micros, bcadd((string) $p->fixedCharge, (string) $p->cacheCreateCharge, 0), 0);
        $micros = bcadd($micros, bcmul((string) $p->storageTokenHoursMax, (string) $p->storagePerTokenHour, 0), 0);

        return $micros;
    }

    /**
     * Conservative pre-send reservation upper bound in USD numeric(24,8) (strictly ceiling).
     *
     * @return numeric-string
     */
    public static function upperBoundUsd(PricingSnapshot $p, ?string $plannedCacheTtl = null): string
    {
        return bcdiv(self::upperBoundMicros($p, $plannedCacheTtl), self::MICROS_PER_USD, 8);
    }

    /**
     * Exact BCMath addition preserving full fractional scale without truncation.
     *
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private static function exactAdd(string $left, string $right): string
    {
        $scale = max(self::decimalScale($left), self::decimalScale($right));

        return bcadd($left, $right, $scale);
    }

    /**
     * Exact BCMath multiplication preserving full fractional scale without truncation.
     *
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private static function exactMul(string $left, string $right): string
    {
        $scale = self::decimalScale($left) + self::decimalScale($right);

        return bcmul($left, $right, $scale);
    }

    private static function decimalScale(string $value): int
    {
        $dotPos = strpos($value, '.');

        return $dotPos === false ? 0 : strlen($value) - $dotPos - 1;
    }

    /** @return numeric-string */
    private static function tenPow(int $exponent): string
    {
        return bcpow('10', (string) $exponent, 0);
    }

    private static function assertNonNegativeDecimal(string $value, string $name): void
    {
        if (preg_match('/^\d+(?:\.\d+)?$/D', $value) !== 1) {
            throw new \InvalidArgumentException("Invalid non-negative decimal for {$name}: {$value}");
        }
    }

    private static function assertPositiveDecimal(string $value, string $name): void
    {
        self::assertNonNegativeDecimal($value, $name);
        if (! is_numeric($value) || bccomp($value, '0', self::decimalScale($value)) <= 0) {
            throw new \InvalidArgumentException("Expected positive decimal for {$name}: {$value}");
        }
    }

    /** @param numeric-string $value */
    private static function toIntChecked(string $value, string $message): int
    {
        if (bccomp($value, (string) PHP_INT_MAX, 0) > 0) {
            throw new \OverflowException($message);
        }

        return (int) $value;
    }
}
