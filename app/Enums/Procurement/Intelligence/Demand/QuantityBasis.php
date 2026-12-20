<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

/**
 * Базис количества строки сметы/ресурса по S05 §1.
 */
enum QuantityBasis: string
{
    case Physical = 'physical';
    case ScaledUnit = 'scaled_unit';
    case PerWorkUnitRate = 'per_work_unit_rate';
    case Cumulative = 'cumulative';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Physical => 'Физическое количество',
            self::ScaledUnit => 'Укрупнённая единица (с множителем)',
            self::PerWorkUnitRate => 'Норма расхода на единицу работы',
            self::Cumulative => 'Накопительный итог',
            self::Unknown => 'Неизвестный базис',
        };
    }
}
