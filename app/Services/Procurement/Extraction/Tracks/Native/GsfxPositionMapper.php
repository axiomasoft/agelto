<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Dto\Procurement\Prepare\Gsfx\GsfxPosition;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Support\Numbers\DecimalNormalizer;

/**
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final readonly class GsfxPositionMapper
{
    /**
     * @param  array<string, string>  $workTypeIndex
     * @return array{AttachedRow, ?string, ?string}
     */
    public function map(
        int $rowIndex,
        GsfxPosition $position,
        GsfxDocument $doc,
        array $workTypeIndex,
        string $sourceLocation,
        ?string $laborWorkers,
        ?string $laborMachinists,
    ): array {
        $resources = [];
        $resourceCurrSum = null;
        $resourceSumScale = 0;

        foreach ($position->resources as $resource) {
            $resType = $this->mapGsfxResourceType($resource->resource_type);
            $resQty = NativeDecimal::normalizeScale($resource->quantity, NativeDecimal::QUANTITY_SCALE);
            $resPriceBase = NativeDecimal::normalizeScale($resource->price_base, NativeDecimal::MONEY_SCALE);
            $resPriceCurr = NativeDecimal::normalizeScale($resource->price_curr, NativeDecimal::MONEY_SCALE);

            if ($resType === ResourceType::Labor && $resQty !== null) {
                if ($resource->resource_type === 'Tzm') {
                    $laborMachinists = NativeDecimal::bcAddDecimal($laborMachinists ?? '0', $resQty, NativeDecimal::QUANTITY_SCALE);
                } else {
                    $laborWorkers = NativeDecimal::bcAddDecimal($laborWorkers ?? '0', $resQty, NativeDecimal::QUANTITY_SCALE);
                }
            }

            $rawResQty = DecimalNormalizer::normalize($resource->quantity, allowLeadingDot: true, maxExponent: 50);
            $rawResPriceCurr = DecimalNormalizer::normalize($resource->price_curr, allowLeadingDot: true, maxExponent: 50);
            if ($resource->resource_type !== 'Work' && $rawResQty !== null && $rawResPriceCurr !== null) {
                $mulScale = NativeDecimal::decimalPlaces($rawResQty) + NativeDecimal::decimalPlaces($rawResPriceCurr);
                $resourceSumScale = max($resourceSumScale, $mulScale);
                $resourceCurrSum = bcadd(
                    $resourceCurrSum ?? '0',
                    bcmul($rawResQty, $rawResPriceCurr, $mulScale),
                    $resourceSumScale,
                );
            }

            $resIndexValue = null;
            if ($resource->index_code !== null && $doc->index_catalog !== null) {
                $entry = $doc->index_catalog->resources[$resource->index_code] ?? null;
                if ($entry !== null) {
                    $rawIdx = $resource->resource_type === 'Mat' ? $entry->mt : $entry->em;
                    $resIndexValue = NativeDecimal::normalizeScale($rawIdx, NativeDecimal::QUANTITY_SCALE);
                }
            }

            $resources[] = [
                'resource_type' => $resType->value,
                'code' => $resource->code,
                'name' => trim($resource->name) !== '' ? $resource->name : ($resource->code ?? 'Ресурс'),
                'unit' => $resource->unit,
                'quantity' => $resQty,
                'is_deductible' => false,
                'price_base' => $resPriceBase,
                'price_curr' => $resPriceCurr,
                'index_code' => $resource->index_code,
                'index_value' => $resIndexValue,
                'transport_cost' => null,
                'zsr_cost' => null,
            ];

            if ($resource->tzm2022 !== null) {
                $tzmQty = NativeDecimal::normalizeScale($resource->tzm2022->quantity, NativeDecimal::QUANTITY_SCALE);
                $tzmPrice = NativeDecimal::normalizeScale($resource->tzm2022->price, NativeDecimal::MONEY_SCALE);
                $resources[] = [
                    'resource_type' => ResourceType::Labor->value,
                    'code' => null,
                    'name' => trim($resource->name) !== '' ? $resource->name.' (ТЗМ-2022)' : 'Затраты труда машинистов (ТЗМ-2022)',
                    'unit' => 'чел.-ч',
                    'quantity' => $tzmQty,
                    'is_deductible' => false,
                    'price_base' => null,
                    'price_curr' => $tzmPrice,
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => null,
                    'zsr_cost' => null,
                ];
            }
        }

        $totalBase = NativeDecimal::normalizeScale($position->price_base, NativeDecimal::MONEY_SCALE);
        $totalCurr = NativeDecimal::normalizeScale($position->price_curr, NativeDecimal::MONEY_SCALE)
            ?? NativeDecimal::normalizeScale($position->total_curr, NativeDecimal::MONEY_SCALE);
        if ($totalBase === null && $totalCurr === null && $resourceCurrSum !== null) {
            $totalCurr = bcround($resourceCurrSum, NativeDecimal::MONEY_SCALE);
        }

        $posIndexValue = null;
        if ($position->index_code !== null && $doc->index_catalog !== null) {
            $entry = $doc->index_catalog->positions[$position->index_code] ?? null;
            $posIndexValue = NativeDecimal::normalizeScale($entry?->mt, NativeDecimal::QUANTITY_SCALE);
        }

        $modifiers = [];
        foreach ($position->coefficients as $coef) {
            $coefVal = NativeDecimal::firstNonNull([
                NativeDecimal::normalizeScale($coef->value_oz, NativeDecimal::QUANTITY_SCALE),
                NativeDecimal::normalizeScale($coef->value_em, NativeDecimal::QUANTITY_SCALE),
                NativeDecimal::normalizeScale($coef->value_zm, NativeDecimal::QUANTITY_SCALE),
                NativeDecimal::normalizeScale($coef->value_mt, NativeDecimal::QUANTITY_SCALE),
            ]);
            if ($coefVal === null) {
                continue;
            }
            $modifiers[] = [
                'code' => $coef->code,
                'value' => $coefVal,
                'kind' => 'correction',
            ];
        }

        $qty = NativeDecimal::normalizeScale($position->quantity, NativeDecimal::QUANTITY_SCALE);
        $isDeductible = ($qty !== null && bccomp($qty, '0', NativeDecimal::QUANTITY_SCALE) < 0)
            || ($totalCurr !== null && bccomp($totalCurr, '0', NativeDecimal::MONEY_SCALE) < 0);

        $row = [
            'row_index' => $rowIndex,
            'row_type' => RowType::Item->value,
            'source_position_number' => $position->number,
            'code' => $position->code,
            'name' => trim($position->name) !== '' ? $position->name : ($position->code ?? 'Позиция'),
            'unit' => $position->unit,
            'quantity' => $qty,
            'is_deductible' => $isDeductible,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => $position->index_code,
            'index_value' => $posIndexValue,
            'total_price_base' => $totalBase,
            'total_price_curr' => $totalCurr,
            'work_type_name' => $position->work_type_id !== null ? ($workTypeIndex[$position->work_type_id] ?? null) : null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => $modifiers,
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => $resources,
        ];

        return [$row, $laborWorkers, $laborMachinists];
    }

    private function mapGsfxResourceType(string $rawType): ResourceType
    {
        return match ($rawType) {
            'Mat' => ResourceType::Material,
            'Mch' => ResourceType::Machine,
            'Equipment' => ResourceType::Equipment,
            'Tzr', 'Tzm' => ResourceType::Labor,
            default => ResourceType::Other,
        };
    }
}
