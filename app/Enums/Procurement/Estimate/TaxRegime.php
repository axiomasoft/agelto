<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Налоговый режим сметы по 425-ФЗ (2026): ставки ОСНО (22%, переходный 20%, льготный 10%) и режимы УСН / без НДС.
 */
enum TaxRegime: string
{
    case OsnoVat22 = 'osno_vat_22';
    case TransitionalVat20 = 'transitional_vat_20';
    case ReducedVat10 = 'reduced_vat_10';
    case UsnNoVatCompensation = 'usn_no_vat_compensation';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';
    case VatExemptNoCompensation = 'vat_exempt_no_compensation';

    public function label(): string
    {
        return match ($this) {
            self::OsnoVat22 => 'ОСНО, НДС 22%',
            self::TransitionalVat20 => 'ОСНО (переходный), НДС 20%',
            self::ReducedVat10 => 'Льготная ставка НДС 10%',
            self::UsnNoVatCompensation => 'УСН с компенсацией входного НДС (без выходного НДС)',
            self::UsnVat5 => 'УСН, НДС 5% (с компенсацией входного НДС)',
            self::UsnVat7 => 'УСН, НДС 7% (с компенсацией входного НДС)',
            self::VatExemptNoCompensation => 'Без НДС и без компенсации входного НДС',
        };
    }

    /** Номинальная ставка выходного НДС в процентах, либо null при освобождении от выходного НДС. */
    public function vatRate(): ?string
    {
        return match ($this) {
            self::OsnoVat22 => '22',
            self::TransitionalVat20 => '20',
            self::ReducedVat10 => '10',
            self::UsnVat5 => '5',
            self::UsnVat7 => '7',
            self::UsnNoVatCompensation, self::VatExemptNoCompensation => null,
        };
    }

    public function hasInputVatCompensation(): bool
    {
        return match ($this) {
            self::UsnNoVatCompensation, self::UsnVat5, self::UsnVat7 => true,
            default => false,
        };
    }
}
