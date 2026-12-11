<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

use ControLlm\Attributes\ExcludeFromProviderSchema;

/**
 * Тип строки концевика в `prc_estimate_totals.kind`.
 * Полный набор видов итогов 2026 (вкл. legacy compat `Total`).
 */
enum TotalKind: string
{
    case DirectCosts = 'direct_costs';
    case Labor = 'labor';
    case MachinistSalary = 'machinist_salary';
    case Materials = 'materials';
    case Machines = 'machines';
    case Equipment = 'equipment';
    case Overhead = 'overhead';
    case Profit = 'profit';
    case Limited = 'limited';
    case ContingencyReserve = 'contingency_reserve';
    case SubtotalNoVat = 'subtotal_no_vat';
    case InputVatCompensation = 'input_vat_compensation';
    case SubtotalWithCompensation = 'subtotal_with_compensation';
    case Vat = 'vat';
    case GrandTotal = 'grand_total';
    case ReturnableInformational = 'returnable_informational';
    #[ExcludeFromProviderSchema]
    case Total = 'total';
    case Additional = 'additional';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DirectCosts => 'Прямые затраты (ПЗ)',
            self::Labor => 'Оплата труда рабочих (ОТ)',
            self::MachinistSalary => 'Оплата труда машинистов (ОТм)',
            self::Materials => 'Материалы (МАТ)',
            self::Machines => 'Эксплуатация машин и механизмов (ЭМ)',
            self::Equipment => 'Оборудование',
            self::Overhead => 'Накладные расходы (НР)',
            self::Profit => 'Сметная прибыль (СП)',
            self::Limited => 'Лимитированные затраты',
            self::ContingencyReserve => 'Резерв средств на непредвиденные работы и затраты',
            self::SubtotalNoVat => 'Итого без НДС',
            self::InputVatCompensation => 'Компенсация входного НДС (УСН)',
            self::SubtotalWithCompensation => 'Итого с компенсацией НДС (до выходного НДС)',
            self::Vat => 'НДС',
            self::GrandTotal => 'Всего с НДС (итог по смете)',
            self::ReturnableInformational => 'Возвратные суммы / справочно',
            self::Total => 'Итого (устаревший)',
            self::Additional => 'Дополнительное начисление',
            self::Other => 'Прочее',
        };
    }
}
