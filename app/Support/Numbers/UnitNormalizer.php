<?php

declare(strict_types=1);

namespace App\Support\Numbers;

/**
 * Детерминированная нормализация сметных единиц измерения (`1 000 шт`, `100 м2`, `10 м3`, `10 т`, `0,5 т`)
 * строго в BCMath (без float). Тотальная функция: не бросает исключений на пустом или мусорном входе.
 *
 * Исправляет баг EV-1 (`"1 000 шт"` → `multiplier = '1000', unit_base = 'шт'` вместо `'1' / '000 шт'`).
 */
final readonly class UnitNormalizer
{
    private const string PATTERN = '/^(\d{1,3}(?:[\s\x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?)\s*([^\d\s.,].*)$/u';

    /**
     * @return array{unit_base: ?string, unit_multiplier: numeric-string}
     */
    public static function normalize(?string $unit): array
    {
        if ($unit === null) {
            return ['unit_base' => null, 'unit_multiplier' => '1'];
        }

        $trimmed = trim($unit);
        if ($trimmed === '') {
            return ['unit_base' => $unit, 'unit_multiplier' => '1'];
        }

        if (preg_match(self::PATTERN, $trimmed, $matches) === 1) {
            $rawMultiplier = str_replace([' ', "\u{00A0}", "\u{202F}"], '', $matches[1]);
            $rawMultiplier = str_replace(',', '.', $rawMultiplier);

            $normalizedMultiplier = self::canonicalPositiveMultiplier($rawMultiplier);
            if ($normalizedMultiplier !== null) {
                return [
                    'unit_base' => trim($matches[2]),
                    'unit_multiplier' => $normalizedMultiplier,
                ];
            }
        }

        return ['unit_base' => $unit, 'unit_multiplier' => '1'];
    }

    /**
     * Каноническое имя базовой единицы для кросс-документного сопоставления ВОР ↔ ЛСР / КС-2 ↔ ЛСР
     * (`м²` ≡ `м2`, `шт.` ≡ `шт`, `m3` ≡ `м3`).
     */
    public static function canonicalBase(?string $unitBase): string
    {
        if ($unitBase === null) {
            return '';
        }

        $clean = mb_strtolower(trim($unitBase));
        $clean = str_replace(['²', '³', ' '], ['2', '3', ''], $clean);
        $clean = rtrim($clean, '.');

        return match ($clean) {
            'm', 'п.м', 'пм', 'пог.м', 'погм' => 'м',
            'm2', 'кв.м', 'квм' => 'м2',
            'm3', 'куб.м', 'кубм' => 'м3',
            't' => 'т',
            'kg' => 'кг',
            'pcs', 'штук', 'штука' => 'шт',
            default => $clean,
        };
    }

    /**
     * Проверяет, что множитель строго положителен (`> 0`) в BCMath, и убирает лишние ведущие нули.
     *
     * @return numeric-string|null
     */
    private static function canonicalPositiveMultiplier(string $raw): ?string
    {
        $normalized = DecimalNormalizer::normalize($raw);
        if ($normalized === null) {
            return null;
        }

        if (bccomp($normalized, '0', 8) !== 1) {
            return null;
        }

        if (str_contains($normalized, '.')) {
            $parts = explode('.', $normalized, 2);
            $intPart = $parts[0];
            $fracPart = $parts[1] ?? '';
            $intClean = ltrim($intPart, '0');
            $intClean = $intClean === '' ? '0' : $intClean;
            $canonical = $intClean.'.'.$fracPart;
        } else {
            $intClean = ltrim($normalized, '0');
            $canonical = $intClean === '' ? '0' : $intClean;
        }

        return DecimalNormalizer::isWellFormedBcmath($canonical) && is_numeric($canonical) ? $canonical : null;
    }
}
