<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Core;

use App\Support\Numbers\UnitNormalizer as SharedUnitNormalizer;

/**
 * Детерминированная нормализация `unit`: единица измерения контракта LLM остаётся ЦИТАТОЙ документа (SR-15 донора, вне контракта
 * не запрашивается у модели); база и множитель — производные, считает бэкенд. Тотальная функция:
 * смета может нести что угодно, исключений не бросает ни на пустом, ни на неразбираемом входе.
 */
final class UnitNormalizer
{
    /**
     * `1 000 шт` → `['unit_base' => 'шт', 'unit_multiplier' => '1000']`;
     * `100 м2` → `['unit_base' => 'м2', 'unit_multiplier' => '100']`; множителя нет
     * (`м3`) или разобрать не удалось (пустая строка, `<= 0`, мусор) — `unit_base = $unit`,
     * `unit_multiplier = '1'`.
     *
     * @return array{unit_base: ?string, unit_multiplier: numeric-string}
     */
    public static function normalize(?string $unit): array
    {
        return SharedUnitNormalizer::normalize($unit);
    }
}
