<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 */
final readonly class GgeTotals
{
    /**
     * @param  array<array-key, mixed>  $rawSections
     * @return list<AttachedTotal>
     */
    public function sections(array $rawSections, string $family): array
    {
        $totals = [];
        $nodeSeq = 0;
        // Map section_price blocks from parsed sections first
        foreach ($rawSections as $secIdx => $sec) {
            if (! is_array($sec) || ! is_array($sec['section_price'] ?? null)) {
                continue;
            }
            $secLabel = trim(TrackMetadata::scalarString($sec['name'] ?? ($sec['num'] ?? null), 'Раздел '.($secIdx + 1)));
            foreach ($sec['section_price'] as $priceKey => $priceVal) {
                $norm = NativeDecimal::normalizeScale(is_scalar($priceVal) ? (string) $priceVal : null, NativeDecimal::MONEY_SCALE);
                if ($norm === null) {
                    continue;
                }
                $kind = $this->mapGgeSectionPriceKind((string) $priceKey, $family);
                $secNumStr = TrackMetadata::scalarString($sec['num'] ?? null);
                $nodeSeq++;
                $totals[] = [
                    'node_id' => 'gge-sec-'.$secIdx.'-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => "{$secLabel}: ".(string) $priceKey,
                    'kind' => $kind->value,
                    'rate' => null,
                    'value' => $norm,
                    'chapter_number' => $secNumStr !== '' && ctype_digit($secNumStr) ? (int) $secNumStr : null,
                    'source_location' => "gge:section:{$secIdx}:{$priceKey}",
                ];
            }
        }

        return $totals;
    }

    /**
     * @param  list<AttachedTotal>  $totals
     * @param  array<array-key, mixed>  $rawItems
     * @param  numeric-string  $sumOverhead
     * @param  numeric-string  $sumProfit
     * @return array{list<AttachedTotal>, ?TaxRegime, ?string, ?string}
     */
    public function finish(
        array $totals,
        array $rawItems,
        string $family,
        ?string $reconciledCurr,
        ?string $explicitSummaryTotal,
        string $sumOverhead,
        string $sumProfit,
    ): array {
        $nodeSeq = count($totals);
        $isVor = $family === 'gge_vor';
        $taxRegime = null;
        $vatRate = null;
        $totalAmount = null;

        if (! $isVor && ($reconciledCurr !== null || $explicitSummaryTotal !== null)) {
            if ($totals === []) {
                if (bccomp($sumOverhead, '0', NativeDecimal::MONEY_SCALE) > 0) {
                    $nodeSeq++;
                    $totals[] = [
                        'node_id' => 'gge-total-'.$nodeSeq,
                        'parent_id' => null,
                        'label' => 'Накладные расходы (НР)',
                        'kind' => TotalKind::Overhead->value,
                        'rate' => null,
                        'value' => $sumOverhead,
                        'chapter_number' => null,
                        'source_location' => 'gge:items:overheads',
                    ];
                }
                if (bccomp($sumProfit, '0', NativeDecimal::MONEY_SCALE) > 0) {
                    $nodeSeq++;
                    $totals[] = [
                        'node_id' => 'gge-total-'.$nodeSeq,
                        'parent_id' => null,
                        'label' => 'Сметная прибыль (СП)',
                        'kind' => TotalKind::Profit->value,
                        'rate' => null,
                        'value' => $sumProfit,
                        'chapter_number' => null,
                        'source_location' => 'gge:items:profits',
                    ];
                }
            }

            // Per 04 §3.1.1: LSR 3.01 XSD does NOT include VAT tags (SubtotalNoVat), whereas SSRSS includes VAT 22% / reserve.
            if ($family === 'gge_summary_estimate') {
                foreach ($rawItems as $idx => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $label = TrackMetadata::scalarString($item['name'] ?? null);
                    $kind = NativeTax::classifyTotalKind($label);
                    $val = NativeDecimal::normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, NativeDecimal::MONEY_SCALE);
                    if ($kind === TotalKind::Vat) {
                        $detected = NativeTax::extractPercentFromText($label);
                        if ($detected !== null) {
                            $vatRate = NativeDecimal::normalizeScale($detected, NativeDecimal::MONEY_SCALE);
                        }
                    }
                    if ($val !== null && in_array($kind, [TotalKind::Vat, TotalKind::ContingencyReserve, TotalKind::GrandTotal], true)) {
                        $nodeSeq++;
                        $totals[] = [
                            'node_id' => 'gge-ssrss-'.$nodeSeq,
                            'parent_id' => null,
                            'label' => $label !== '' ? $label : $kind->label(),
                            'kind' => $kind->value,
                            'rate' => $kind === TotalKind::Vat ? $vatRate : null,
                            'value' => $val,
                            'chapter_number' => null,
                            'source_location' => "gge:ssrss:{$idx}",
                        ];
                        if ($kind === TotalKind::GrandTotal) {
                            $totalAmount = $val;
                        }
                    }
                }
                $taxRegime = NativeTax::inferTaxRegime($vatRate, false);
            }

            $totalAmount ??= $explicitSummaryTotal ?? $reconciledCurr;
            $hasGrandOrSubtotal = array_filter($totals, static fn (array $t): bool => in_array($t['kind'] ?? null, [TotalKind::GrandTotal->value, TotalKind::SubtotalNoVat->value], true)) !== [];
            if (! $hasGrandOrSubtotal) {
                $nodeSeq++;
                $totals[] = [
                    'node_id' => 'gge-total-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по позициям',
                    'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                    'rate' => null,
                    'value' => $totalAmount,
                    'chapter_number' => null,
                    'source_location' => 'gge:items:sum',
                ];
            }
        }

        return [$totals, $taxRegime, $vatRate, $totalAmount];
    }

    private function mapGgeSectionPriceKind(string $priceKey, string $family): TotalKind
    {
        return match ($priceKey) {
            'direct' => TotalKind::DirectCosts,
            'workers_salary', 'salary' => TotalKind::Labor,
            'machinist_salary' => TotalKind::MachinistSalary,
            'machines' => TotalKind::Machines,
            'materials' => TotalKind::Materials,
            'equipment', 'equipment_ext' => TotalKind::Equipment,
            'overhead' => TotalKind::Overhead,
            'profit' => TotalKind::Profit,
            'total' => $family === 'gge_summary_estimate' ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat,
            'equipment_transport', 'building', 'mounting', 'restoration', 'commissioning', 'transport' => TotalKind::Additional,
            default => TotalKind::Other,
        };
    }
}
