<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Tax;

use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Support\Numbers\EstimateBcMath;

final readonly class UsnCalculator
{
    /**
     * База компенсации входного НДС при УСН (`04 §5.3`, ФОТ строго ИСКЛЮЧЁН!):
     * - БИМ: `МАТ + (ЭМ - ЗПМ) + ОБ + НР * k_НР + СП * k_СП`
     * - РИМ/РМ: `МАТ + ЭМ_без_ЗПМ + ОБ + НР * k_НР + СП * k_СП`
     *
     * @param  numeric-string  $materials
     * @param  numeric-string  $machines
     * @param  numeric-string  $machinistSalary
     * @param  numeric-string  $equipment
     * @param  numeric-string  $overhead
     * @param  numeric-string  $profit
     * @return numeric-string
     */
    public static function computeUsnCompensationBase(
        string $materials,
        string $machines,
        string $machinistSalary,
        string $equipment,
        string $overhead,
        string $profit,
        CalcMethod $calcMethod,
        string $nrShareOverride,
        string $spShareOverride,
    ): string {
        $kNr = EstimateBcMath::requireNumeric($nrShareOverride);
        $kSp = EstimateBcMath::requireNumeric($spShareOverride);

        $emComponent = $calcMethod === CalcMethod::BaseIndex
            ? EstimateBcMath::max('0', EstimateBcMath::sub($machines, $machinistSalary, EstimateBcMath::INTERMEDIATE_SCALE))
            : EstimateBcMath::requireNumeric($machines);

        $nrPart = EstimateBcMath::mul($overhead, $kNr, EstimateBcMath::INTERMEDIATE_SCALE);
        $spPart = EstimateBcMath::mul($profit, $kSp, EstimateBcMath::INTERMEDIATE_SCALE);

        $sum = EstimateBcMath::add($materials, $emComponent, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $equipment, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $nrPart, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $spPart, EstimateBcMath::INTERMEDIATE_SCALE);

        return EstimateBcMath::roundMoney($sum);
    }

    /**
     * Каскадный расчёт УСН 5% / 7% (425-ФЗ 2026, `04 §5.3`):
     * `B = S + K_НДС`, `V_УСН = bcround(B * r, 2)`, `T = B + V_УСН`.
     *
     * @param  numeric-string  $subtotalNoVat
     * @param  numeric-string  $compensationAmount
     * @return array{base_with_compensation: numeric-string, output_vat: numeric-string, grand_total: numeric-string}
     */
    public static function computeUsnTaxCascade(string $subtotalNoVat, string $compensationAmount, TaxRegime $regime): array
    {
        $rate = match ($regime) {
            TaxRegime::UsnVat5 => '0.05',
            TaxRegime::UsnVat7 => '0.07',
            default => '0.00',
        };

        $baseWithComp = EstimateBcMath::roundMoney(
            EstimateBcMath::add($subtotalNoVat, $compensationAmount, EstimateBcMath::INTERMEDIATE_SCALE),
        );
        $outputVat = EstimateBcMath::roundMoney(
            EstimateBcMath::mul($baseWithComp, $rate, EstimateBcMath::INTERMEDIATE_SCALE),
        );
        $grandTotal = EstimateBcMath::roundMoney(
            EstimateBcMath::add($baseWithComp, $outputVat, EstimateBcMath::INTERMEDIATE_SCALE),
        );

        return [
            'base_with_compensation' => $baseWithComp,
            'output_vat' => $outputVat,
            'grand_total' => $grandTotal,
        ];
    }
}
