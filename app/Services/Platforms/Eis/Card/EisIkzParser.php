<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

/**
 * Единый разбор 36-значного ИКЗ по Приказу Минфина РФ № 55н:
 * 2 (год) + 20 (код заказчика) + 4 (номер позиции ПГ) + 3 (номер закупки)
 * + 2 (класс ОКПД2) + 1 (подкласс) + 1 (группа) + 3 (КВР).
 */
final class EisIkzParser
{
    public const int IKZ_LENGTH = 36;

    /**
     * Строгий разбор 36-значной строки цифр (HTML-карточка).
     *
     * @return array{
     *     ikz: string,
     *     ikz_year: int,
     *     ikz_customer_code: string,
     *     ikz_plan_number: string,
     *     ikz_plangraph_number: string,
     *     ikz_okpd_class: string,
     *     ikz_okpd_subclass: string,
     *     ikz_okpd_group: string,
     *     ikz_kvr: string
     * }|null
     */
    public static function parseStrict(?string $raw, int $expectedLength = self::IKZ_LENGTH): ?array
    {
        if ($raw === null || strlen($raw) !== $expectedLength || $expectedLength !== self::IKZ_LENGTH || ! ctype_digit($raw)) {
            return null;
        }

        return self::slice($raw);
    }

    /**
     * Разбор ИКЗ из XML с предварительной очисткой нецифровых разделителей.
     *
     * @return array{
     *     ikz: string,
     *     ikz_year: int,
     *     ikz_customer_code: string,
     *     ikz_plan_number: string,
     *     ikz_plangraph_number: string,
     *     ikz_okpd_class: string,
     *     ikz_okpd_subclass: string,
     *     ikz_okpd_group: string,
     *     ikz_kvr: string
     * }|null
     */
    public static function parseLoose(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) !== self::IKZ_LENGTH) {
            return null;
        }

        return self::slice($digits);
    }

    /**
     * @return array{
     *     ikz: string,
     *     ikz_year: int,
     *     ikz_customer_code: string,
     *     ikz_plan_number: string,
     *     ikz_plangraph_number: string,
     *     ikz_okpd_class: string,
     *     ikz_okpd_subclass: string,
     *     ikz_okpd_group: string,
     *     ikz_kvr: string
     * }
     */
    private static function slice(string $digits): array
    {
        return [
            'ikz' => $digits,
            'ikz_year' => (int) substr($digits, 0, 2),
            'ikz_customer_code' => substr($digits, 2, 20),
            'ikz_plan_number' => substr($digits, 22, 4),
            'ikz_plangraph_number' => substr($digits, 26, 3),
            'ikz_okpd_class' => substr($digits, 29, 2),
            'ikz_okpd_subclass' => substr($digits, 31, 1),
            'ikz_okpd_group' => substr($digits, 32, 1),
            'ikz_kvr' => substr($digits, 33, 3),
        ];
    }
}
