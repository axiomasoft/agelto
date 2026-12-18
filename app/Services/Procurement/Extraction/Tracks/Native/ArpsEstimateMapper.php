<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;
use App\Support\Numbers\DecimalNormalizer;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class ArpsEstimateMapper
{
    /**
     * @param  array<string, mixed>  $payload
     * @return AttachedEstimate
     */
    public function map(array $payload, ?string $filename): array
    {
        $passport = is_array($payload['passport'] ?? null) ? $payload['passport'] : [];
        $rawSections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($rawItems === []) {
            throw new NativeParseException('empty_native_items', 'ARPS 1.10 document contains no items.');
        }

        $rows = [];
        $rowIndex = 0;
        $itemCount = 0;
        $sections = new NativeSectionHeaders($rawSections, 'arps');
        $laborWorkers = null;
        $laborMachinists = null;
        $sumCurr = '0.00';

        foreach ($rawItems as $itemIdx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $header = $sections->next($item, $rowIndex + 1);
            if ($header !== null) {
                $rows[] = $header;
                $rowIndex++;
            }

            $rowIndex++;
            $itemCount++;

            $rawQtyFull = DecimalNormalizer::normalize(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, allowLeadingDot: true, maxExponent: 50);
            $qty = NativeDecimal::normalizeScale($rawQtyFull, NativeDecimal::QUANTITY_SCALE);
            $rawUnitDirectFull = DecimalNormalizer::normalize(is_scalar($item['direct_cost'] ?? null) ? (string) $item['direct_cost'] : null, allowLeadingDot: true, maxExponent: 50);
            $totalDirect = NativeDecimal::normalizeScale(is_scalar($item['total_direct_cost'] ?? null) ? (string) $item['total_direct_cost'] : null, NativeDecimal::MONEY_SCALE);
            if ($totalDirect === null && $rawQtyFull !== null && $rawUnitDirectFull !== null) {
                $mulScale = max(NativeDecimal::INTERMEDIATE_SCALE, NativeDecimal::decimalPlaces($rawQtyFull) + NativeDecimal::decimalPlaces($rawUnitDirectFull));
                $totalDirect = bcround(bcmul($rawQtyFull, $rawUnitDirectFull, $mulScale), NativeDecimal::MONEY_SCALE);
            }
            $unitDirect = NativeDecimal::normalizeUnitRate($rawUnitDirectFull);

            // Preserve source-derived extended amount and full-precision rate consistent with AttachedEstimateContract.
            if ($qty !== null && $unitDirect !== null && $totalDirect !== null
                && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitDirect), $totalDirect, '0.00')) {
                $unitDirect = null;
            }

            if ($totalDirect !== null) {
                $sumCurr = bcadd($sumCurr, $totalDirect, NativeDecimal::MONEY_SCALE);
            }

            $lw = NativeDecimal::normalizeScale(is_scalar($item['labor_workers'] ?? null) ? (string) $item['labor_workers'] : null, NativeDecimal::QUANTITY_SCALE);
            if ($lw !== null && $qty !== null) {
                $laborWorkers = bcadd($laborWorkers ?? '0', bcmul($lw, $qty, NativeDecimal::QUANTITY_SCALE), NativeDecimal::QUANTITY_SCALE);
            }
            $lm = NativeDecimal::normalizeScale(is_scalar($item['labor_machinists'] ?? null) ? (string) $item['labor_machinists'] : null, NativeDecimal::QUANTITY_SCALE);
            if ($lm !== null && $qty !== null) {
                $laborMachinists = bcadd($laborMachinists ?? '0', bcmul($lm, $qty, NativeDecimal::QUANTITY_SCALE), NativeDecimal::QUANTITY_SCALE);
            }

            $modifiers = [];
            foreach (is_array($item['coefficients'] ?? null) ? $item['coefficients'] : [] as $coef) {
                if (! is_array($coef)) {
                    continue;
                }
                $coefFields = is_array($coef['fields'] ?? null) ? $coef['fields'] : [];
                $coefVal = NativeDecimal::normalizeScale(is_scalar($coefFields[5] ?? null) ? (string) $coefFields[5] : null, NativeDecimal::QUANTITY_SCALE);
                if ($coefVal === null) {
                    continue;
                }
                $modifiers[] = [
                    'code' => is_string($coef['code'] ?? null) ? $coef['code'] : null,
                    'value' => $coefVal,
                    'kind' => ($coef['amendment_type'] ?? null) === '1' ? 'winter' : 'correction',
                ];
            }

            $resources = [];
            foreach (is_array($item['resources'] ?? null) ? $item['resources'] : [] as $res) {
                if (! is_array($res)) {
                    continue;
                }
                $resName = is_string($res['name'] ?? null) ? trim($res['name']) : '';
                $resCode = is_string($res['code'] ?? null) ? trim($res['code']) : null;
                if ($resName === '' && $resCode === null) {
                    continue;
                }
                $resType = match (TrackMetadata::scalarString($res['resource_type'] ?? null, '2')) {
                    '0' => ResourceType::Labor,
                    '1' => ResourceType::Machine,
                    default => ResourceType::Material,
                };
                $resQtyRaw = $res['quantity_total'] ?? $res['quantity'] ?? null;
                $resQty = NativeDecimal::normalizeScale(is_scalar($resQtyRaw) ? (string) $resQtyRaw : null, NativeDecimal::QUANTITY_SCALE);
                $resPriceRaw = $res['unit_price'] ?? $res['direct_cost'] ?? null;
                $resPrice = NativeDecimal::normalizeScale(is_scalar($resPriceRaw) ? (string) $resPriceRaw : null, NativeDecimal::MONEY_SCALE);

                $resources[] = [
                    'resource_type' => $resType->value,
                    'code' => $resCode,
                    'name' => $resName !== '' ? $resName : (string) $resCode,
                    'unit' => is_string($res['unit'] ?? null) ? $res['unit'] : null,
                    'quantity' => $resQty,
                    'is_deductible' => false,
                    'price_base' => null,
                    'price_curr' => $resPrice,
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => null,
                    'zsr_cost' => null,
                ];
            }

            $rows[] = [
                'row_index' => $rowIndex,
                'row_type' => RowType::Item->value,
                'source_position_number' => is_string($item['line_num'] ?? null) ? $item['line_num'] : null,
                'code' => is_string($item['code'] ?? null) ? $item['code'] : null,
                'name' => is_string($item['name'] ?? null) && trim($item['name']) !== '' ? trim($item['name']) : 'Позиция',
                'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : null,
                'quantity' => $qty,
                'is_deductible' => false,
                'unit_price_base' => null,
                'unit_price_curr' => $unitDirect,
                'index_code' => null,
                'index_value' => null,
                'total_price_base' => null,
                'total_price_curr' => $totalDirect,
                'work_type_name' => null,
                'vor_formula' => null,
                'vor_project_link' => null,
                'equipment_costs' => null,
                'modifiers' => $modifiers,
                'ks3_amounts' => null,
                'quality' => null,
                'source_location' => "arps:item:{$itemIdx}",
                'resources' => $resources,
            ];
        }

        [$totals, $vatRate, $hasUsnSignal, $compensationAmount, $grandTotal] = (new ArpsTotals)->map($payload, $passport, $sumCurr);

        $period = is_string($passport['period'] ?? null) ? trim($passport['period']) : null;
        $isAct = $period !== null && $period !== '' && $period !== '0';

        $priceLevel = is_string($passport['price_level'] ?? null) ? trim($passport['price_level']) : null;
        $baseYear = TrackMetadata::extractYear($priceLevel);
        $softwareVersion = is_string($passport['software_version'] ?? null) ? $passport['software_version'] : '';
        $software = is_string($passport['software'] ?? null) && $passport['software'] !== ''
            ? trim($passport['software'].' '.$softwareVersion)
            : 'АРПС 1.10';

        return [
            'ordinal' => 1,
            'estimate_number' => is_string($passport['doc_num'] ?? null) ? $passport['doc_num'] : null,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => $rowIndex,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $grandTotal,
            'passport' => NativeLayout::makePassport(
                estimateType: $isAct ? EstimateType::Act : EstimateType::LocalEstimate,
                formVariant: $isAct ? EstimateFormVariant::Ks2Okud0322005 : EstimateFormVariant::Mds8135_11Col,
                calcMethod: CalcMethod::BaseIndex,
                taxRegime: NativeTax::inferTaxRegime($vatRate, $hasUsnSignal),
                vatRate: $vatRate,
                compensationAmount: $compensationAmount,
                baseYear: $baseYear,
                priceLevel: $priceLevel,
                regulatoryBase: is_string($passport['snb'] ?? null) ? $passport['snb'] : null,
                objectName: is_string($passport['object'] ?? null) ? $passport['object'] : null,
                software: $software,
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
                rowsExpected: $itemCount,
                address: is_string($passport['address'] ?? null) ? $passport['address'] : null,
                reference: is_string($passport['basis'] ?? null) ? $passport['basis'] : null,
                contractNumber: is_string($passport['contract'] ?? null) ? $passport['contract'] : null,
                documentNumber: $isAct && is_string($passport['doc_num'] ?? null) ? $passport['doc_num'] : null,
            ),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }
}
