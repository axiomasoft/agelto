<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

use App\Attributes\Ai\Alias;

/**
 * Классификация ресурса позиции сметы. Синонимы перенесены в БД-словарь `estimate_resource_types` (#[Alias] сохраняются до P4.2).
 */
enum ResourceType: string
{
    #[Alias(aliases: ['ЗП', 'ОТ', 'ЗПМ', 'Трудозатраты', 'чел.час', 'ОТ(ЗТ)', 'ОТм(ЗТм)'])]
    case Labor = 'labor';

    #[Alias(aliases: ['ЭМ', 'маш.час', 'Машины и механизмы', 'ФСЭМ'])]
    case Machine = 'machine';

    #[Alias(aliases: ['МАТ', 'мат.ресурс', 'ФССЦ', 'прайс-листы', 'М'])]
    case Material = 'material';

    case Equipment = 'equipment';

    #[Alias(aliases: ['НР', 'СП', 'Накладные расходы', 'Прибыль'])]
    case Overhead = 'overhead';

    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Labor => 'Трудозатраты',
            self::Machine => 'Машины и механизмы',
            self::Material => 'Материалы',
            self::Equipment => 'Оборудование',
            self::Overhead => 'Накладные расходы',
            self::Other => 'Прочее',
        };
    }
}
