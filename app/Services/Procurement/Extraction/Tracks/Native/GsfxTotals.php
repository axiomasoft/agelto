<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 */
final readonly class GsfxTotals
{
    /**
     * @param  list<array{label: string, kind: string, value: ?string, chapter_number: ?int, source_location: string}>  $chapterTotals
     * @return array{0: list<AttachedTotal>, 1: ?TaxRegime, 2: ?string, 3: ?string, 4: ?string}
     */
    public function map(GsfxDocument $doc, string $computedCurrSum, array $chapterTotals = []): array
    {
        $totals = [];
        $nodeSeq = 0;
        $taxRegime = null;
        $vatRate = null;
        $compensationAmount = null;
        $hasUsnSignal = false;
        $hasGrandTotal = false;
        $addZatrGrandTotal = null;

        foreach ($chapterTotals as $chTotal) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'gsfx-chapter-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $chTotal['label'],
                'kind' => $chTotal['kind'],
                'rate' => null,
                'value' => $chTotal['value'],
                'chapter_number' => $chTotal['chapter_number'],
                'source_location' => $chTotal['source_location'],
            ];
            if ($chTotal['kind'] === TotalKind::GrandTotal->value && $chTotal['value'] !== null) {
                $hasGrandTotal = true;
                $addZatrGrandTotal ??= $chTotal['value'];
            }
        }

        foreach ($doc->add_zatr_glavas as $glava) {
            $chapterNumber = ($glava->glava !== null && ctype_digit($glava->glava)) ? (int) $glava->glava : null;
            foreach ($glava->items as $itemIdx => $addZatr) {
                $nodeSeq++;
                $isPercent = $addZatr->options !== null && str_contains($addZatr->options, 'Percent');
                $valNorm = $isPercent ? null : NativeDecimal::normalizeScale($addZatr->value, NativeDecimal::MONEY_SCALE);
                $rateNorm = $isPercent ? NativeDecimal::normalizeScale($addZatr->value, NativeDecimal::QUANTITY_SCALE) : null;
                $kind = NativeTax::classifyTotalKind($addZatr->caption);

                if ($kind === TotalKind::InputVatCompensation) {
                    $hasUsnSignal = true;
                    $compensationAmount ??= $valNorm;
                }
                if ($kind === TotalKind::Vat) {
                    $detectedRate = $rateNorm ?? NativeTax::extractPercentFromText($addZatr->caption) ?? NativeTax::extractPercentFromText($addZatr->formula);
                    if ($detectedRate !== null) {
                        $vatRate = NativeDecimal::normalizeScale($detectedRate, NativeDecimal::MONEY_SCALE);
                    }
                }
                if ($kind === TotalKind::GrandTotal) {
                    $hasGrandTotal = true;
                    if ($valNorm !== null) {
                        $addZatrGrandTotal = $valNorm;
                    }
                }

                $totals[] = [
                    'node_id' => 'gsfx-total-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => trim($addZatr->caption) !== '' ? $addZatr->caption : 'Итог',
                    'kind' => $kind->value,
                    'rate' => $rateNorm,
                    'value' => $valNorm,
                    'chapter_number' => $chapterNumber,
                    'source_location' => "gsfx:add_zatr:{$glava->glava}:{$itemIdx}",
                ];
            }
        }

        $taxRegime = NativeTax::inferTaxRegime($vatRate, $hasUsnSignal);

        $passportTotal = NativeDecimal::normalizeScale($doc->passport->total, NativeDecimal::MONEY_SCALE);
        $hasComputedCurr = NativeDecimal::bcCmpDecimal($computedCurrSum, '0', NativeDecimal::MONEY_SCALE) !== 0;
        $grandTotal = $passportTotal ?? $addZatrGrandTotal ?? ($hasComputedCurr ? $computedCurrSum : null);

        if (! $hasGrandTotal && $grandTotal !== null) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'gsfx-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по смете',
                'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                'rate' => null,
                'value' => $grandTotal,
                'chapter_number' => null,
                'source_location' => $passportTotal !== null ? 'gsfx:passport:total' : 'gsfx:items:sum',
            ];
        }

        return [$totals, $taxRegime, $vatRate, $compensationAmount, $grandTotal];
    }
}
