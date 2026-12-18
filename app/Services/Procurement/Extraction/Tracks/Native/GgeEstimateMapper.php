<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class GgeEstimateMapper
{
    public function __construct(
        private GgeItemMapper $items = new GgeItemMapper,
        private GgeTotals $totals = new GgeTotals,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return AttachedEstimate
     */
    public function map(array $payload, array $meta, ?string $filename): array
    {
        $family = is_string($payload['schema_family'] ?? null)
            ? $payload['schema_family']
            : (is_string($meta['schema_family'] ?? null) ? $meta['schema_family'] : 'gge_unknown');

        if ($family === 'gge_unknown') {
            throw new NativeParseException('unrecognized_gge_schema', 'Unrecognized GGE schema family.');
        }
        if ($family === 'gge_explanatory_note') {
            throw new NativeParseException('explanatory_note_not_estimate', 'GGE ExplanatoryNote (П13.1) is metadata, not a tabular estimate.');
        }

        [$estimateType, $formVariant, $calcMethod] = match ($family) {
            'gge_bim' => [EstimateType::LocalEstimate, EstimateFormVariant::Bim421_12Col, CalcMethod::BaseIndex],
            'gge_rim' => [EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex],
            'gge_vor' => [EstimateType::BillOfQuantities, EstimateFormVariant::Vor301, null],
            'gge_market_analysis' => [EstimateType::MarketAnalysis, EstimateFormVariant::MarketAnalysis402, null],
            'gge_object_estimate' => [EstimateType::ObjectEstimate, EstimateFormVariant::ObjectEstimate301, null],
            'gge_summary_estimate' => [EstimateType::SummaryEstimate, EstimateFormVariant::SummaryEstimate301, null],
            'gge_costs_summary' => [EstimateType::SummaryEstimate, EstimateFormVariant::Other, null],
            default => throw new NativeParseException('unrecognized_gge_schema', "Unsupported GGE schema family: {$family}."),
        };

        $rawSections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($rawItems === []) {
            throw new NativeParseException('empty_native_items', "GGE document ({$family}) contains no items.");
        }

        $rows = [];
        $rowIndex = 0;
        $itemCount = 0;
        $hasActiveSection = false;
        $sections = new NativeSectionHeaders($rawSections, 'gge');
        $laborWorkers = null;
        $laborMachinists = null;
        $sumCurr = '0.00';
        $sumBase = '0.00';
        $sumOverhead = '0.00';
        $sumProfit = '0.00';
        $hasItemPrices = false;
        $isVor = $family === 'gge_vor';
        $isSummaryFamily = in_array($family, ['gge_object_estimate', 'gge_summary_estimate', 'gge_costs_summary'], true);
        $explicitSummaryTotal = null;
        $nonTreeCurrSum = '0.00';

        $tree = $isSummaryFamily ? GgeSummaryTree::fromItems($rawItems, $family) : null;
        $totals = $this->totals->sections($rawSections, $family);

        foreach ($rawItems as $itemIdx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $header = $sections->next($item, $rowIndex + 1);
            if ($header !== null) {
                $rows[] = $header;
                $rowIndex++;
                $hasActiveSection = true;
            }

            $itemKind = is_string($item['kind'] ?? null) ? strtolower($item['kind']) : 'item';
            $isContainerKind = in_array($itemKind, ['summary', 'chapter', 'objectestimate', 'estimate'], true);
            $nodeSeqVal = is_int($item['node_seq'] ?? null) ? $item['node_seq'] : null;
            if ($tree !== null && $isContainerKind && $nodeSeqVal !== null && $tree->hasChildren($nodeSeqVal)) {
                $containerCurr = $tree->ownPrice($nodeSeqVal);
                if ($itemKind === 'summary') {
                    if ($containerCurr !== null) {
                        $explicitSummaryTotal = $containerCurr;
                    }

                    continue;
                }

                $rowIndex++;
                $containerNum = is_string($item['num'] ?? null) ? trim($item['num']) : '';
                $containerName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
                $containerTitle = trim(($containerNum !== '' && $containerName !== '' ? "{$containerNum}. {$containerName}" : ($containerName !== '' ? $containerName : $containerNum)));
                $rowType = $hasActiveSection ? RowType::SubsectionHeader : RowType::SectionHeader;
                $rows[] = NativeLayout::makeHeaderRow(
                    rowIndex: $rowIndex,
                    rowType: $rowType,
                    name: $containerTitle !== '' ? $containerTitle : 'Раздел',
                    sourceLocation: "gge:{$itemKind}:{$itemIdx}",
                );
                if ($rowType === RowType::SectionHeader) {
                    $hasActiveSection = true;
                }

                continue;
            }

            $rowIndex++;
            $itemCount++;
            [$mapped, $laborWorkers, $laborMachinists] = $this->items->map(
                rowIndex: $rowIndex,
                item: TrackMetadata::toStringMap($item),
                family: $family,
                isVor: $isVor,
                sourceLocation: "gge:item:{$itemIdx}",
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
            );
            $rows[] = $mapped;

            if (is_string($mapped['total_price_curr'] ?? null)) {
                $hasItemPrices = true;
                $sumCurr = NativeDecimal::bcAddDecimal($sumCurr, $mapped['total_price_curr'], NativeDecimal::MONEY_SCALE);
                if ($nodeSeqVal === null) {
                    $nonTreeCurrSum = NativeDecimal::bcAddDecimal($nonTreeCurrSum, $mapped['total_price_curr'], NativeDecimal::MONEY_SCALE);
                }
            }
            if (is_string($mapped['total_price_base'] ?? null)) {
                $sumBase = NativeDecimal::bcAddDecimal($sumBase, $mapped['total_price_base'], NativeDecimal::MONEY_SCALE);
            }
            $oh = NativeDecimal::normalizeScale(is_scalar($item['overheads_price_cur'] ?? null) ? (string) $item['overheads_price_cur'] : null, NativeDecimal::MONEY_SCALE);
            if ($oh !== null) {
                $sumOverhead = bcadd($sumOverhead, $oh, NativeDecimal::MONEY_SCALE);
            }
            $pr = NativeDecimal::normalizeScale(is_scalar($item['profits_price_cur'] ?? null) ? (string) $item['profits_price_cur'] : null, NativeDecimal::MONEY_SCALE);
            if ($pr !== null) {
                $sumProfit = bcadd($sumProfit, $pr, NativeDecimal::MONEY_SCALE);
            }
        }

        $reconciledCurr = $tree?->total($nonTreeCurrSum) ?? ($hasItemPrices ? $sumCurr : null);

        if ($itemCount === 0 && $reconciledCurr === null && $explicitSummaryTotal === null) {
            throw new NativeParseException('empty_native_items', "GGE document ({$family}) contains no estimate items.");
        }

        [$totals, $taxRegime, $vatRate, $totalAmount] = $this->totals->finish(
            $totals, $rawItems, $family, $reconciledCurr, $explicitSummaryTotal, $sumOverhead, $sumProfit,
        );

        $guid = is_string($payload['guid'] ?? null) && $payload['guid'] !== '' ? $payload['guid'] : null;
        $objectName = is_string($payload['object_name'] ?? null) && trim($payload['object_name']) !== ''
            ? trim($payload['object_name'])
            : null;
        $schemaVersion = is_string($payload['schema_version'] ?? null) ? $payload['schema_version'] : null;

        return [
            'ordinal' => 1,
            'estimate_number' => null,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => $rowIndex,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $totalAmount,
            'passport' => NativeLayout::makePassport(
                estimateType: $estimateType,
                formVariant: $formVariant,
                calcMethod: $calcMethod,
                taxRegime: $taxRegime,
                vatRate: $vatRate,
                compensationAmount: null,
                baseYear: null,
                priceLevel: null,
                regulatoryBase: null,
                objectName: $objectName,
                software: 'ГГЭ XML '.($schemaVersion ?? $family),
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
                rowsExpected: $itemCount,
                estimateGuid: $guid,
            ),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }
}
