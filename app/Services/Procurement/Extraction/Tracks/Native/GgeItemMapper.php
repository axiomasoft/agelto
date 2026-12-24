<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;
use App\Support\Numbers\DecimalNormalizer;

/**
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final readonly class GgeItemMapper
{
    /**
     * @param  array<string, mixed>  $item
     * @return array{AttachedRow, ?string, ?string}
     */
    public function map(
        int $rowIndex,
        array $item,
        string $family,
        bool $isVor,
        string $sourceLocation,
        ?string $laborWorkers,
        ?string $laborMachinists,
    ): array {
        $qty = NativeDecimal::normalizeScale(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, NativeDecimal::QUANTITY_SCALE);
        $rawName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        $code = is_string($item['code'] ?? null) ? trim($item['code']) : null;
        $name = $rawName !== '' ? $rawName : ($code ?? 'Позиция');

        $laborW = NativeDecimal::normalizeScale(is_scalar($item['labor_costs'] ?? null) ? (string) $item['labor_costs'] : null, NativeDecimal::QUANTITY_SCALE);
        if ($laborW !== null) {
            $laborWorkers = NativeDecimal::bcAddDecimal($laborWorkers ?? '0', $laborW, NativeDecimal::QUANTITY_SCALE);
        }
        $laborM = NativeDecimal::normalizeScale(is_scalar($item['machinist_labor_costs'] ?? null) ? (string) $item['machinist_labor_costs'] : null, NativeDecimal::QUANTITY_SCALE);
        if ($laborM !== null) {
            $laborMachinists = NativeDecimal::bcAddDecimal($laborMachinists ?? '0', $laborM, NativeDecimal::QUANTITY_SCALE);
        }

        $unitPriceCurr = null;
        $unitPriceBase = null;
        $totalCurr = null;
        $totalBase = null;
        $equipmentCosts = null;

        if (! $isVor) {
            if ($family === 'gge_market_analysis') {
                $rawQtyFull = DecimalNormalizer::normalize(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, allowLeadingDot: true, maxExponent: 50);
                $rawCurFull = DecimalNormalizer::normalize(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, allowLeadingDot: true, maxExponent: 50);
                $rawBaseFull = DecimalNormalizer::normalize(is_scalar($item['price_base'] ?? null) ? (string) $item['price_base'] : null, allowLeadingDot: true, maxExponent: 50);

                if ($rawCurFull !== null && $rawQtyFull !== null) {
                    $unitPriceCurr = NativeDecimal::normalizeUnitRate($rawCurFull);
                    $mulScale = max(NativeDecimal::INTERMEDIATE_SCALE, NativeDecimal::decimalPlaces($rawQtyFull) + NativeDecimal::decimalPlaces($rawCurFull));
                    $totalCurr = bcround(bcmul($rawQtyFull, $rawCurFull, $mulScale), NativeDecimal::MONEY_SCALE);
                    if ($qty !== null && $unitPriceCurr !== null
                        && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitPriceCurr), $totalCurr, '0.00')) {
                        $unitPriceCurr = null;
                    }
                } elseif ($rawCurFull !== null) {
                    $unitPriceCurr = NativeDecimal::normalizeUnitRate($rawCurFull);
                }

                if ($rawBaseFull !== null && $rawQtyFull !== null) {
                    $unitPriceBase = NativeDecimal::normalizeUnitRate($rawBaseFull);
                    $mulScale = max(NativeDecimal::INTERMEDIATE_SCALE, NativeDecimal::decimalPlaces($rawQtyFull) + NativeDecimal::decimalPlaces($rawBaseFull));
                    $totalBase = bcround(bcmul($rawQtyFull, $rawBaseFull, $mulScale), NativeDecimal::MONEY_SCALE);
                    if ($qty !== null && $unitPriceBase !== null
                        && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitPriceBase), $totalBase, '0.00')) {
                        $unitPriceBase = null;
                    }
                } elseif ($rawBaseFull !== null) {
                    $unitPriceBase = NativeDecimal::normalizeUnitRate($rawBaseFull);
                }

                $transport = NativeDecimal::normalizeScale(is_scalar($item['transport_cost'] ?? null) ? (string) $item['transport_cost'] : null, NativeDecimal::COST4_SCALE);
                $zsr = NativeDecimal::normalizeScale(is_scalar($item['zsr_cost'] ?? null) ? (string) $item['zsr_cost'] : null, NativeDecimal::COST4_SCALE);
                if ($transport !== null || $zsr !== null) {
                    $equipmentCosts = ['transport_cost' => $transport, 'zsr_cost' => $zsr];
                }
            } else {
                $unitPriceCurr = NativeDecimal::normalizeUnitRate(is_string($item['price_per_unit_cur'] ?? null) ? $item['price_per_unit_cur'] : null);
                $unitPriceBase = NativeDecimal::normalizeUnitRate(is_string($item['price_per_unit_base'] ?? null) ? $item['price_per_unit_base'] : null);
                $totalCurr = NativeDecimal::normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, NativeDecimal::MONEY_SCALE);
                $totalBase = NativeDecimal::normalizeScale(is_scalar($item['price_base'] ?? null) ? (string) $item['price_base'] : null, NativeDecimal::MONEY_SCALE);
            }
        }

        $vorFormula = is_string($item['quantity_formula'] ?? null) && trim($item['quantity_formula']) !== ''
            ? trim($item['quantity_formula'])
            : null;

        $vorProjectLink = null;
        if (is_array($item['links'] ?? null) && $item['links'] !== []) {
            $parts = [];
            foreach ($item['links'] as $link) {
                if (! is_array($link)) {
                    continue;
                }
                $segments = array_filter([
                    is_string($link['file_id'] ?? null) ? $link['file_id'] : null,
                    is_string($link['page_number'] ?? null) ? 'стр. '.$link['page_number'] : null,
                    is_string($link['property_value'] ?? null) ? $link['property_value'] : null,
                ]);
                if ($segments !== []) {
                    $parts[] = implode(' ', $segments);
                }
            }
            if ($parts !== []) {
                $vorProjectLink = implode('; ', $parts);
            }
        }

        $resources = [];
        foreach (is_array($item['resources'] ?? null) ? $item['resources'] : [] as $res) {
            if (! is_array($res)) {
                continue;
            }
            $resMap = TrackMetadata::toStringMap($res);
            $resName = is_string($resMap['name'] ?? null) ? trim($resMap['name']) : '';
            $resCode = is_string($resMap['code'] ?? null) ? trim($resMap['code']) : null;
            if ($resName === '' && $resCode === null) {
                continue;
            }
            $resources[] = [
                'resource_type' => $this->mapGgeResourceType($resMap)->value,
                'code' => $resCode,
                'name' => $resName !== '' ? $resName : (string) $resCode,
                'unit' => is_string($res['unit'] ?? null) ? $res['unit'] : null,
                'quantity' => NativeDecimal::normalizeScale(is_scalar($res['quantity'] ?? null) ? (string) $res['quantity'] : null, NativeDecimal::QUANTITY_SCALE),
                'is_deductible' => ($res['is_deductible'] ?? false) === true,
                'price_base' => $isVor ? null : NativeDecimal::normalizeScale(is_scalar($res['price_base'] ?? null) ? (string) $res['price_base'] : null, NativeDecimal::MONEY_SCALE),
                'price_curr' => $isVor ? null : NativeDecimal::normalizeScale(is_scalar($res['price_cur'] ?? null) ? (string) $res['price_cur'] : null, NativeDecimal::MONEY_SCALE),
                'index_code' => null,
                'index_value' => null,
                'transport_cost' => $isVor ? null : NativeDecimal::normalizeScale(is_scalar($res['transport_cost'] ?? null) ? (string) $res['transport_cost'] : null, NativeDecimal::COST4_SCALE),
                'zsr_cost' => $isVor ? null : NativeDecimal::normalizeScale(is_scalar($res['zsr_cost'] ?? null) ? (string) $res['zsr_cost'] : null, NativeDecimal::COST4_SCALE),
            ];
        }

        $row = [
            'row_index' => $rowIndex,
            'row_type' => RowType::Item->value,
            'source_position_number' => is_string($item['num'] ?? null) ? $item['num'] : null,
            'code' => $code,
            'name' => $name,
            'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : null,
            'quantity' => $qty,
            'is_deductible' => ($item['is_deductible'] ?? false) === true,
            'unit_price_base' => $unitPriceBase,
            'unit_price_curr' => $unitPriceCurr,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => $totalBase,
            'total_price_curr' => $totalCurr,
            'work_type_name' => is_string($item['work_type'] ?? null) ? $item['work_type'] : null,
            'vor_formula' => $vorFormula,
            'vor_project_link' => $vorProjectLink,
            'equipment_costs' => $equipmentCosts,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => $resources,
        ];

        return [$row, $laborWorkers, $laborMachinists];
    }

    /**
     * @param  array<string, mixed>  $res
     */
    private function mapGgeResourceType(array $res): ResourceType
    {
        $rawType = strtolower(trim(TrackMetadata::scalarString($res['resource_type'] ?? null, 'resource')));
        if ($rawType === 'material') {
            return ResourceType::Material;
        }
        if ($rawType === 'machine') {
            return ResourceType::Machine;
        }
        if ($rawType === 'equipment') {
            return ResourceType::Equipment;
        }
        if ($rawType === 'worker') {
            return ResourceType::Labor;
        }

        $innerType = mb_strtolower(trim(TrackMetadata::scalarString($res['type'] ?? null)), 'UTF-8');
        $code = trim(TrackMetadata::scalarString($res['code'] ?? null));

        return match (true) {
            str_contains($innerType, 'труд') || str_contains($innerType, 'рабоч') || str_starts_with($code, '1-100-') => ResourceType::Labor,
            str_contains($innerType, 'маш') || str_starts_with($code, '4-100-') => ResourceType::Machine,
            str_contains($innerType, 'обор') => ResourceType::Equipment,
            str_contains($innerType, 'мат') => ResourceType::Material,
            default => ResourceType::Other,
        };
    }
}
