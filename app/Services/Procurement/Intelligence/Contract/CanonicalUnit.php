<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Contract;

use InvalidArgumentException;

/**
 * Описание канонической единицы измерения ОКЕИ / SI в статическом реестре (S02, S03).
 *
 * Все преобразования выполняются строго на BCMath (без float).
 */
final readonly class CanonicalUnit
{
    /**
     * @param  numeric-string  $toSiFactor
     * @param  list<string>  $aliases
     * @param  numeric-string|null  $toSiNumerator
     * @param  numeric-string|null  $toSiDenominator
     */
    public function __construct(
        public int $unitId,
        public string $canonicalUnitCode,
        public string $name,
        public string $dimension,
        public string $baseSiUnit,
        public string $toSiFactor,
        public array $aliases,
        public ?string $toSiNumerator = null,
        public ?string $toSiDenominator = null,
    ) {
        if ($this->unitId <= 0) {
            throw new InvalidArgumentException('unitId канонической единицы должен быть положительным (0 зарезервирован для unrecognized).');
        }

        if ($this->toSiDenominator !== null && bccomp($this->toSiDenominator, '0', 12) !== 1) {
            throw new InvalidArgumentException('toSiDenominator должен быть строго положительным.');
        }
    }

    /**
     * Переводит значение из текущей канонической единицы в `baseSiUnit` строго через BCMath.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public function convertToSi(string $value, int $scale = 6): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('scale не может быть отрицательным.');
        }

        if ($this->toSiDenominator !== null) {
            $numerator = $this->toSiNumerator ?? '1';
            $workScale = max($scale + 6, 12);
            $product = bcmul($value, $numerator, $workScale);
            $raw = bcdiv($product, $this->toSiDenominator, $scale);

            return self::trimTrailingZeros($raw);
        }

        $effectiveScale = max(
            $scale,
            self::decimalPlaces($value) + self::decimalPlaces($this->toSiFactor),
        );

        return self::trimTrailingZeros(bcmul($value, $this->toSiFactor, $effectiveScale));
    }

    /**
     * Переводит значение из `baseSiUnit` в текущую каноническую единицу строго через BCMath.
     *
     * @param  numeric-string  $siValue
     * @return numeric-string
     */
    public function convertFromSi(string $siValue, int $scale = 6): string
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('scale не может быть отрицательным.');
        }

        if ($this->toSiDenominator !== null) {
            $numerator = $this->toSiNumerator ?? '1';
            $workScale = max($scale + 6, 12);
            $product = bcmul($siValue, $this->toSiDenominator, $workScale);
            $raw = bcdiv($product, $numerator, $scale);

            return self::trimTrailingZeros($raw);
        }

        return self::trimTrailingZeros(bcdiv($siValue, $this->toSiFactor, $scale));
    }

    public function isCompatibleWith(self $other): bool
    {
        return $this->dimension === $other->dimension
            && $this->baseSiUnit === $other->baseSiUnit;
    }

    /**
     * @return numeric-string
     */
    public static function trimTrailingZeros(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim($value, '0');
            $value = rtrim($value, '.');
        }

        if ($value === '' || $value === '-0' || $value === '+0') {
            return '0';
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Ожидалась корректная decimal-строка BCMath, получено: {$value}.");
        }

        return $value;
    }

    private static function decimalPlaces(string $numeric): int
    {
        $dotPos = strpos($numeric, '.');

        return $dotPos === false ? 0 : strlen($numeric) - $dotPos - 1;
    }
}
