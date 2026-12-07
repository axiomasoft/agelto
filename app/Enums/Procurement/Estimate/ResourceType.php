<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Классификация ресурса позиции сметы. Синонимы перенесены в БД-словарь `estimate_resource_types`.
 */
enum ResourceType: string
{
    case Labor = 'labor';
    case Machine = 'machine';
    case Material = 'material';
    case Equipment = 'equipment';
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
