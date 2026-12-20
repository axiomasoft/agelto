<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

/**
 * Детализированная категория строки потребности по S05 (материалы, оборудование,
 * разделы работ, машино-часы, трудозатраты, демонтаж, поставка заказчика и т.д.).
 */
enum DemandSubkind: string
{
    case SupplyMaterial = 'supply_material';
    case SupplyEquipment = 'supply_equipment';
    case WorkSection = 'work_section';
    case MachineryHours = 'machinery_hours';
    case LaborHours = 'labor_hours';
    case Service = 'service';
    case Demolition = 'demolition';
    case CustomerSupplied = 'customer_supplied';
    case Overhead = 'overhead';
    case SummaryTotal = 'summary_total';
    case OfferExample = 'offer_example';

    public function label(): string
    {
        return match ($this) {
            self::SupplyMaterial => 'Поставка материалов',
            self::SupplyEquipment => 'Поставка оборудования',
            self::WorkSection => 'Раздел / позиция работ',
            self::MachineryHours => 'Машино-часы',
            self::LaborHours => 'Трудозатраты (чел.-ч)',
            self::Service => 'Услуги / прочее',
            self::Demolition => 'Демонтаж / разборка',
            self::CustomerSupplied => 'Поставка заказчика',
            self::Overhead => 'Накладные расходы',
            self::SummaryTotal => 'Сводный итог',
            self::OfferExample => 'Оферта / пример (КАЦ, КП)',
        };
    }
}
