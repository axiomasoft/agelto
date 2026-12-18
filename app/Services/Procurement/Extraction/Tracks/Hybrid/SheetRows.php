<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 * @phpstan-import-type AttachedResource from AttachedEstimateContract
 * @phpstan-import-type AttachedModifier from AttachedEstimateContract
 */
final readonly class SheetRows
{
    /**
     * @param  array<string,mixed>  $sheetData
     * @return array{list<AttachedRow>, int, array<string,string>}
     */
    public function map(int $ordinal, int $sheetNumber, ColumnMapperSheet $mappedSheet, array $sheetData): array
    {
        $resourceSourceLocations = [];
        $unitScaleRub = $mappedSheet->unit_scale_rub;
        // Interleave sections, subsections, and items in strict Excel row order
        /** @var list<array{sort_row: int, sort_tie: int, row: AttachedRow, res_locations: list<string>}> $timeline */
        $timeline = [];
        $tie = 0;

        $sections = is_array($sheetData['sections'] ?? null) ? $sheetData['sections'] : [];
        foreach ($sections as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $r = is_int($sec['row'] ?? null) ? $sec['row'] : 1;
            $title = trim(is_string($sec['name'] ?? null) ? $sec['name'] : '');
            if ($title === '') {
                continue;
            }
            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $this->makeHeaderAttachedRow(
                    rowIndex: $r,
                    rowType: RowType::SectionHeader->value,
                    name: $title,
                    sourceLocation: is_string($sec['source_location'] ?? null) ? $sec['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                ),
                'res_locations' => [],
            ];
        }

        $subsections = is_array($sheetData['subsections'] ?? null) ? $sheetData['subsections'] : [];
        foreach ($subsections as $sub) {
            if (! is_array($sub)) {
                continue;
            }
            $r = is_int($sub['row'] ?? null) ? $sub['row'] : 1;
            $title = trim(is_string($sub['name'] ?? null) ? $sub['name'] : '');
            if ($title === '') {
                continue;
            }
            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $this->makeHeaderAttachedRow(
                    rowIndex: $r,
                    rowType: RowType::SubsectionHeader->value,
                    name: $title,
                    sourceLocation: is_string($sub['source_location'] ?? null) ? $sub['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                ),
                'res_locations' => [],
            ];
        }

        $items = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
        $itemCount = 0;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $r = is_int($item['row'] ?? null) ? $item['row'] : 1;
            $name = trim(is_string($item['name'] ?? null) ? $item['name'] : '');
            if ($name === '') {
                continue;
            }
            $itemCount++;
            $rowType = is_string($item['row_type'] ?? null) && in_array($item['row_type'], ['item', 'summary_row'], true)
                ? $item['row_type']
                : RowType::Item->value;

            /** @var list<AttachedResource> $mappedResources */
            $mappedResources = [];
            /** @var list<string> $resLocations */
            $resLocations = [];
            if ($rowType === RowType::Item->value && is_array($item['resources'] ?? null)) {
                foreach ($item['resources'] as $res) {
                    if (! is_array($res)) {
                        continue;
                    }
                    $resName = trim(is_string($res['name'] ?? null) ? $res['name'] : '');
                    if ($resName === '') {
                        continue;
                    }
                    $resTypeRaw = is_string($res['resource_type'] ?? null) ? $res['resource_type'] : ResourceType::Other->value;
                    $resType = ResourceType::tryFrom($resTypeRaw) ?? ResourceType::Other;
                    $resRow = is_int($res['row'] ?? null) ? $res['row'] : $r;
                    $resLocations[] = is_string($res['source_location'] ?? null) && trim($res['source_location']) !== ''
                        ? $res['source_location']
                        : "sheet:{$sheetNumber}:row:{$resRow}";
                    $mappedResources[] = [
                        'resource_type' => $resType->value,
                        'name' => $resName,
                        'code' => TrackMetadata::nullableString($res['code'] ?? null),
                        'unit' => TrackMetadata::nullableString($res['unit'] ?? null),
                        'quantity' => SheetDecimal::roundScale(TrackMetadata::nullableString($res['quantity'] ?? null), SheetDecimal::QUANTITY_SCALE),
                        'is_deductible' => ($res['is_deductible'] ?? false) === true,
                        'price_base' => SheetDecimal::scaleUnitPrice(TrackMetadata::nullableString($res['price_base'] ?? null), $unitScaleRub),
                        'price_curr' => SheetDecimal::scaleUnitPrice(TrackMetadata::nullableString($res['price_curr'] ?? null), $unitScaleRub),
                        'index_code' => TrackMetadata::nullableString($res['index_code'] ?? null),
                        'index_value' => SheetDecimal::roundScale(TrackMetadata::nullableString($res['index_value'] ?? null), SheetDecimal::QUANTITY_SCALE),
                        'transport_cost' => null,
                        'zsr_cost' => null,
                    ];
                }
            }

            /** @var list<AttachedModifier> $modifiers */
            $modifiers = [];
            $costCoeff = SheetDecimal::roundScale(TrackMetadata::nullableString($item['cost_coefficients'] ?? null), SheetDecimal::QUANTITY_SCALE);
            if ($costCoeff !== null && bccomp($costCoeff, '1', 6) !== 0) {
                $modifiers[] = [
                    'code' => TrackMetadata::nullableString($item['cost_coefficients_raw'] ?? null),
                    'value' => $costCoeff,
                    'kind' => ModifierKind::Other->value,
                ];
            }

            $ks3Amounts = null;
            if (is_array($item['ks3_amounts'] ?? null)) {
                $ks3Amounts = [
                    'since_start' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['ks3_amounts']['since_start'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                    'since_year_start' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['ks3_amounts']['since_year_start'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                    'reporting_period' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['ks3_amounts']['reporting_period'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                ];
            }

            $attachedRow = [
                'row_index' => $r,
                'row_type' => $rowType,
                'name' => $name,
                'source_location' => is_string($item['source_location'] ?? null) ? $item['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                'code' => TrackMetadata::nullableString($item['code'] ?? null),
                'unit' => TrackMetadata::nullableString($item['unit'] ?? null),
                'quantity' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['quantity'] ?? null), SheetDecimal::QUANTITY_SCALE),
                'is_deductible' => ($item['is_deductible'] ?? false) === true,
                'unit_price_base' => SheetDecimal::scaleUnitPrice(TrackMetadata::nullableString($item['unit_price_base'] ?? null), $unitScaleRub),
                'unit_price_curr' => SheetDecimal::scaleUnitPrice(TrackMetadata::nullableString($item['unit_price_curr'] ?? null), $unitScaleRub),
                'index_code' => TrackMetadata::nullableString($item['index_code'] ?? null),
                'index_value' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['index_value'] ?? null), SheetDecimal::QUANTITY_SCALE),
                'total_price_base' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['total_price_base'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'total_price_curr' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['total_price_curr'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'fot_curr' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['fot_curr'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'nr_amount' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['nr_amount'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'sp_amount' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($item['sp_amount'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'nr_rate_base' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['nr_rate_base'] ?? null), 2),
                'nr_coeff' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['nr_coeff'] ?? null), 7),
                'nr_rate_applied' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['nr_rate_applied'] ?? null), 2),
                'sp_rate_base' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['sp_rate_base'] ?? null), 2),
                'sp_coeff' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['sp_coeff'] ?? null), 7),
                'sp_rate_applied' => SheetDecimal::roundScale(TrackMetadata::nullableString($item['sp_rate_applied'] ?? null), 2),
                'source_position_number' => TrackMetadata::nullableString($item['num'] ?? null),
                'work_type_name' => null,
                'vor_formula' => TrackMetadata::nullableString($item['vor_formula'] ?? null),
                'vor_project_link' => TrackMetadata::nullableString($item['vor_project_link'] ?? null),
                'equipment_costs' => null,
                'modifiers' => $modifiers,
                'ks3_amounts' => $ks3Amounts,
                'quality' => null,
                'resources' => $mappedResources,
            ];

            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $attachedRow,
                'res_locations' => $resLocations,
            ];
        }

        usort($timeline, static fn (array $a, array $b): int => [$a['sort_row'], $a['sort_tie']] <=> [$b['sort_row'], $b['sort_tie']]);

        // Ensure strictly increasing unique row_index for AttachedEstimateContract
        /** @var list<AttachedRow> $rows */
        $rows = [];
        $lastRowIndex = 0;
        foreach ($timeline as $entry) {
            $row = $entry['row'];
            $idx = max($lastRowIndex + 1, (int) $row['row_index']);
            $row['row_index'] = $idx;
            $lastRowIndex = $idx;
            foreach ($entry['res_locations'] as $resIdx => $loc) {
                $resourceSourceLocations["{$ordinal}:{$idx}:{$resIdx}"] = $loc;
            }
            $rows[] = $row;
        }

        return [$rows, $itemCount, $resourceSourceLocations];
    }

    /**
     * @return AttachedRow
     */
    private function makeHeaderAttachedRow(int $rowIndex, string $rowType, string $name, string $sourceLocation): array
    {
        return [
            'row_index' => $rowIndex,
            'row_type' => $rowType,
            'source_position_number' => null,
            'code' => null,
            'name' => $name,
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => null,
            'total_price_curr' => null,
            'work_type_name' => null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => [],
        ];
    }
}
