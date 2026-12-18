<?php

declare(strict_types=1);

namespace App\Support\Numbers;

use InvalidArgumentException;
use RoundingMode;

/**
 * Единая финансовая и сметная арифметика РФ 2026 строго в PHP 8.6 BCMath.
 *
 * - Промежуточные вычисления ведутся с точностью `INTERMEDIATE_SCALE = 16`.
 * - Округление — строго арифметическое от нуля (`RoundingMode::HalfAwayFromZero`) по
 *   Методике № 421/пр (пп. 42, 56) и российскому сметному ПО (НЕ Banker's HalfEven).
 * - Любые преобразования во float в расчётах запрещены.
 */
final readonly class EstimateBcMath
{
    public const int INTERMEDIATE_SCALE = 16;

    public const int QUANTITY_PRECISION = 7;

    public const int MONEY_PRECISION = 2;

    public const int HAUL_DISTANCE_PRECISION = 0;

    /**
     * Нормализует входную строку в валидную numeric-string для bcmath.
     *
     * @return numeric-string|null
     */
    public static function parse(?string $value): ?string
    {
        return DecimalNormalizer::normalize($value);
    }

    /**
     * Преобразует числовое значение (в т.ч. float из настроек) в точную bcmath-строку без float-арифметики.
     *
     * @return numeric-string|null
     */
    public static function fromScalar(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            return self::parse(self::floatText($value));
        }

        return self::parse($value);
    }

    /**
     * Десятичная запись двоичного числа ячейки без «шума» float.
     *
     * Фиксированный `%.10F` печатал двоичный хвост у крупных сумм
     * (12345678901.23 → «12345678901.2299995422»). Excel хранит 15 значащих
     * цифр, поэтому печатаем ровно их, но не больше 10 знаков после запятой:
     * остаток формулы вроде `=A1-B1` (1.42e-14) по-прежнему даёт «0».
     * Правило совпадает с `format_php_float` в tools/estimates-kit.
     */
    public static function floatText(float $value): string
    {
        if (! is_finite($value)) {
            return '';
        }
        if ($value == 0.0) {
            return '0';
        }

        if (abs($value) >= 1e15) {
            // В целой части больше 15 цифр. Младшие разряды тоже округляем.
            $parts = explode('E', sprintf('%.14E', $value));
            $mantissa = $parts[0];
            $exponent = $parts[1] ?? throw new \LogicException('Missing scientific exponent.');

            return str_replace(['.', ','], '', $mantissa).str_repeat('0', (int) $exponent - 14);
        }

        $magnitude = (int) floor(log10(abs($value)));
        $decimals = max(0, min(10, 14 - $magnitude));
        $text = sprintf('%.'.$decimals.'F', $value);
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '-0' ? '0' : $text;
    }

    /**
     * Округление по Методике № 421/пр — строго PHP 8.6 `bcround(..., HalfAwayFromZero)`.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function round(string $value, int $precision): string
    {
        if ($precision < 0) {
            throw new InvalidArgumentException('Rounding precision must be non-negative.');
        }

        $normalized = self::requireNumeric($value);

        return bcround($normalized, $precision, RoundingMode::HalfAwayFromZero);
    }

    /**
     * Округление денежных сумм до копеек (2 знака, п. 42 421/пр).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundMoney(string $value): string
    {
        return self::round($value, self::MONEY_PRECISION);
    }

    /**
     * Однократное округление числа до заданного количества значащих цифр (по умолчанию 7, пп. 42, 56 421/пр),
     * включая отрицательный масштаб для больших целых (`12345678` -> `12345680`).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundSignificant(string $value, int $significantDigits = self::QUANTITY_PRECISION): string
    {
        if ($significantDigits < 1) {
            throw new InvalidArgumentException('Significant digits count must be at least 1.');
        }

        $normalized = self::requireNumeric($value);
        $scale = self::significantScale($normalized, $significantDigits);
        if ($scale === null) {
            return '0';
        }

        $rounded = bcround($normalized, $scale, RoundingMode::HalfAwayFromZero);
        $afterScale = self::significantScale($rounded, $significantDigits);
        if ($afterScale !== null && $afterScale < $scale) {
            return bcround($rounded, $afterScale, RoundingMode::HalfAwayFromZero);
        }

        return $rounded;
    }

    /** @param numeric-string $normalized */
    private static function significantScale(string $normalized, int $significantDigits): ?int
    {
        $abs = str_starts_with($normalized, '-') ? substr($normalized, 1) : $normalized;
        $parts = str_contains($abs, '.') ? explode('.', $abs, 2) : [$abs, ''];
        $intPart = $parts[0];
        $fracPart = $parts[1] ?? '';
        $intClean = ltrim($intPart, '0');

        if ($intClean !== '') {
            return $significantDigits - strlen($intClean);
        }

        $fracClean = ltrim($fracPart, '0');
        if ($fracClean === '') {
            return null;
        }

        $leadingZeros = strlen($fracPart) - strlen($fracClean);

        return $leadingZeros + $significantDigits;
    }

    /**
     * Однократное округление количеств и расхода ресурсов до 7 значащих цифр (п. 42 Методики № 421/пр).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundQuantity(string $value): string
    {
        return self::roundSignificant($value, self::QUANTITY_PRECISION);
    }

    /**
     * Однократное округление коэффициентов до 7 значащих цифр (п. 56 Методики № 421/пр).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundCoefficient(string $value): string
    {
        return self::roundSignificant($value, self::QUANTITY_PRECISION);
    }

    /**
     * Округление доп. расстояния перевозки грузов сверх 30 км до целых километров (0 знаков).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundHaulDistance(string $value): string
    {
        return self::round($value, self::HAUL_DISTANCE_PRECISION);
    }

    /**
     * Результирующий коэффициент по п. 56 Методики № 421/пр: однократное округление произведения до 7 знаков.
     *
     * @param  list<numeric-string>  $factors
     * @return numeric-string
     */
    public static function multiplyCoefficients(array $factors): string
    {
        if ($factors === []) {
            return self::roundCoefficient('1');
        }

        $product = '1';

        foreach ($factors as $factor) {
            $product = bcmul($product, self::requireNumeric($factor), self::INTERMEDIATE_SCALE);
        }

        return self::roundCoefficient($product);
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function add(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        return bcadd(self::requireNumeric($left), self::requireNumeric($right), $scale);
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function sub(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        return bcsub(self::requireNumeric($left), self::requireNumeric($right), $scale);
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function mul(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        return bcmul(self::requireNumeric($left), self::requireNumeric($right), $scale);
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function div(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        $divisor = self::requireNumeric($right);
        $zeroCheckScale = max($scale, self::INTERMEDIATE_SCALE, self::fractionLength($divisor));

        if (bccomp($divisor, '0', $zeroCheckScale) === 0) {
            throw new InvalidArgumentException('Division by zero in EstimateBcMath.');
        }

        return bcdiv(self::requireNumeric($left), $divisor, $scale);
    }

    /**
     * @param  numeric-string  $value
     */
    private static function fractionLength(string $value): int
    {
        $dot = strpos($value, '.');

        return $dot === false ? 0 : strlen($value) - $dot - 1;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function abs(string $value, int $scale = self::INTERMEDIATE_SCALE): string
    {
        $normalized = self::requireNumeric($value);

        return bccomp($normalized, '0', $scale) < 0
            ? bcmul($normalized, '-1', $scale)
            : bcadd($normalized, '0', $scale);
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function max(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        $a = self::requireNumeric($left);
        $b = self::requireNumeric($right);

        return bccomp($a, $b, $scale) >= 0 ? $a : $b;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function min(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        $a = self::requireNumeric($left);
        $b = self::requireNumeric($right);

        return bccomp($a, $b, $scale) <= 0 ? $a : $b;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function diffAbs(string $left, string $right, int $scale = self::INTERMEDIATE_SCALE): string
    {
        return self::abs(self::sub($left, $right, $scale), $scale);
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     * @param  numeric-string  $tolerance
     */
    public static function withinTolerance(
        string $expected,
        string $actual,
        string $tolerance,
        int $scale = self::INTERMEDIATE_SCALE,
    ): bool {
        $tol = self::requireNumeric($tolerance);

        return bccomp(self::diffAbs($expected, $actual, $scale), $tol, $scale) <= 0;
    }

    /**
     * @param  numeric-string  $value
     */
    public static function isWholeNumber(string $value, int $scale = self::MONEY_PRECISION): bool
    {
        $normalized = self::requireNumeric($value);

        return bccomp($normalized, self::round($normalized, 0), $scale) === 0;
    }

    /**
     * @return numeric-string
     */
    public static function requireNumeric(string $value): string
    {
        $normalized = DecimalNormalizer::normalize($value);

        if ($normalized === null) {
            throw new InvalidArgumentException("Invalid numeric string for BCMath: {$value}");
        }

        return $normalized;
    }
}
