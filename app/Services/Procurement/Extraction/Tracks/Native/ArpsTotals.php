<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 */
final readonly class ArpsTotals
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<array-key, mixed>  $passport
     * @param  numeric-string  $sumCurr
     * @return array{list<AttachedTotal>, ?string, bool, ?string, ?string}
     */
    public function map(array $payload, array $passport, string $sumCurr): array
    {
        $totals = [];
        $nodeSeq = 0;
        $vatRate = null;
        $hasUsnSignal = false;
        $compensationAmount = null;
        $limitedCosts = is_array($payload['limited_costs'] ?? null) ? $payload['limited_costs'] : [];

        foreach ($limitedCosts as $limIdx => $lim) {
            if (! is_array($lim)) {
                continue;
            }
            $label = is_string($lim['name'] ?? null) ? trim($lim['name']) : '';
            if ($label === '') {
                continue;
            }
            $fields = is_array($lim['fields'] ?? null) ? $lim['fields'] : [];
            $val = NativeDecimal::firstNonNull([
                NativeDecimal::normalizeScale(is_scalar($fields[3] ?? null) ? (string) $fields[3] : null, NativeDecimal::MONEY_SCALE),
                NativeDecimal::normalizeScale(is_scalar($fields[2] ?? null) ? (string) $fields[2] : null, NativeDecimal::MONEY_SCALE),
            ]);
            $kind = NativeTax::classifyTotalKind($label);
            if ($kind === TotalKind::InputVatCompensation) {
                $hasUsnSignal = true;
                $compensationAmount ??= $val;
            }
            if ($kind === TotalKind::Vat) {
                $detected = NativeTax::extractPercentFromText($label);
                if ($detected !== null) {
                    $vatRate = NativeDecimal::normalizeScale($detected, NativeDecimal::MONEY_SCALE);
                }
            }
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'arps-lim-'.$nodeSeq,
                'parent_id' => null,
                'label' => $label,
                'kind' => $kind->value,
                'rate' => $kind === TotalKind::Vat ? $vatRate : null,
                'value' => $val,
                'chapter_number' => null,
                'source_location' => "arps:limited:{$limIdx}",
            ];
        }

        $passportTotal = NativeDecimal::normalizeScale(is_scalar($passport['total_cost'] ?? null) ? (string) $passport['total_cost'] : null, NativeDecimal::MONEY_SCALE);
        $grandTotal = $passportTotal ?? (bccomp($sumCurr, '0', NativeDecimal::MONEY_SCALE) !== 0 ? $sumCurr : null);

        if ($grandTotal !== null) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'arps-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по смете',
                'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                'rate' => null,
                'value' => $grandTotal,
                'chapter_number' => null,
                'source_location' => 'arps:passport:total_cost',
            ];
        }

        return [$totals, $vatRate, $hasUsnSignal, $compensationAmount, $grandTotal];
    }
}
