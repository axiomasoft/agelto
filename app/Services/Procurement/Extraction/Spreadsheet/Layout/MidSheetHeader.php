<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\MappedCells;

final readonly class MidSheetHeader
{
    public function __construct(private RowClassifier $classifier) {}

    /**
     * Classifies a mid-sheet header row as `'divergent'` (layout shift), `'aligned'` (valid
     * repeated header with minor wording variation), or `null` (ordinary row).
     *
     * @param  list<string>  $cells
     * @param  array<int, array<string, true>>  $initialHeaderCellsByCol
     * @param  array<int, array<string, true>>  $initialHeaderRolesByCol
     * @return 'divergent'|'aligned'|null
     */
    public function classifyMidSheetHeaderRow(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
        bool $mdsCols6And7Swapped,
        array $initialHeaderCellsByCol,
        array $initialHeaderRolesByCol,
        bool $inStrictTotalsBlock,
    ): ?string {
        if ($inStrictTotalsBlock) {
            return null;
        }

        $rawPosNo = CellValue::cellAt($cells, $columns->position_no);
        if (CellValue::number($rawPosNo) !== null) {
            return null;
        }

        $rawCode = CellValue::cellAt($cells, $columns->code);
        $rawName = CellValue::cellAt($cells, $columns->name);
        $primaryLabel = implode(' ', array_filter([$rawPosNo, $rawCode, $rawName], static fn (string $v): bool => $v !== ''));

        if (
            $primaryLabel !== ''
            && (
                $this->classifier->matchesPatternGroup($primaryLabel, 'returnable_row')
                || $this->classifier->matchesPatternGroup($primaryLabel, 'summary')
                || $this->classifier->matchesPatternGroup($primaryLabel, 'subtotal')
                || $this->classifier->matchesPatternGroup($primaryLabel, 'section')
                || $this->classifier->matchesPatternGroup($primaryLabel, 'subsection')
            )
        ) {
            return null;
        }

        if (MappedCells::hasAnyNumericData($cells, $columns)) {
            return null;
        }

        /** @var array<int, string> $matchedRoles */
        $matchedRoles = [];
        /** @var array<int, string> $normalizedNonEmpty */
        $normalizedNonEmpty = [];
        $allNonEmptyAreShortHeaderCandidates = true;

        foreach ($cells as $idx => $rawCell) {
            $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $rawCell)), 'UTF-8');
            if ($text === '') {
                continue;
            }

            $normalizedNonEmpty[$idx] = $text;
            $len = mb_strlen($text, 'UTF-8');
            $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            $wordCount = $words === false ? 999 : count($words);

            if ($len > 60 || $wordCount > 8 || str_contains($text, ';') || CellValue::number($rawCell) !== null) {
                $allNonEmptyAreShortHeaderCandidates = false;
            }

            if ($len > 120 || $wordCount > 15 || str_contains($text, ';')) {
                continue;
            }

            $role = HeaderRoles::resolveContextualHeaderCellRole($text, $idx, $columns, $formVariant);
            if ($role !== null) {
                $matchedRoles[$idx] = $role;
            }
        }

        $matchedCount = count($matchedRoles);
        $distinctRoles = count(array_unique(array_values($matchedRoles)));
        if ($matchedCount < 2 || $distinctRoles < 2) {
            return null;
        }

        if ($matchedCount === 2) {
            if (! $allNonEmptyAreShortHeaderCandidates) {
                return null;
            }

            foreach ($normalizedNonEmpty as $idx => $text) {
                if (
                    ! isset($matchedRoles[$idx])
                    && ! isset($initialHeaderCellsByCol[$idx][$text])
                    && ! HeaderRoles::isNeutralShortHeaderLabel($text)
                ) {
                    return null;
                }
            }
        }

        $expectedUnitPriceGeneric = HeaderRoles::nonNullInts([$columns->unit_price_base, $columns->unit_price_curr]);
        $expectedTotal = HeaderRoles::nonNullInts([
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ]);

        $mdsLaborCols = [];
        $mdsMachinesCols = [];
        if ($formVariant === EstimateFormVariant::Mds8135_11Col) {
            $offset = $columns->position_no ?? 0;
            // MDS 81-35 merged parent headers "Стоимость единицы" span cols 5..7 and "Общая стоимость" span cols 8..10.
            $expectedUnitPriceGeneric = array_values(array_unique([
                ...$expectedUnitPriceGeneric,
                $offset + 4,
                $offset + 5,
                $offset + 6,
            ]));
            $expectedTotal = array_values(array_unique([
                ...$expectedTotal,
                $offset + 7,
                $offset + 8,
                $offset + 9,
            ]));
            $mdsLaborCols = $mdsCols6And7Swapped
                ? [$offset + 5, $offset + 8]
                : [$offset + 6, $offset + 8];
            $mdsMachinesCols = $mdsCols6And7Swapped
                ? [$offset + 6, $offset + 9]
                : [$offset + 5, $offset + 9];
        }

        /** @var array<string, list<int>> $expectedByRole */
        $expectedByRole = [
            'num' => HeaderRoles::nonNullInts([$columns->position_no, $columns->estimate_position_no]),
            'code' => HeaderRoles::nonNullInts([$columns->code]),
            'name' => HeaderRoles::nonNullInts([$columns->name]),
            'unit' => HeaderRoles::nonNullInts([$columns->unit]),
            'qty' => HeaderRoles::nonNullInts([$columns->quantity]),
            'qty_per_unit' => $columns->qty_per_unit !== null
                ? [$columns->qty_per_unit]
                : HeaderRoles::nonNullInts([$columns->quantity]),
            'qty_formula' => HeaderRoles::nonNullInts([$columns->qty_formula]),
            'coef' => HeaderRoles::nonNullInts([$columns->cost_coefficients, $columns->qty_coefficients]),
            'index' => HeaderRoles::nonNullInts([$columns->index_value, $columns->index_code]),
            'unit_price_base' => HeaderRoles::nonNullInts([$columns->unit_price_base]),
            'unit_price_curr' => HeaderRoles::nonNullInts([$columns->unit_price_curr]),
            'unit_price' => $expectedUnitPriceGeneric,
            'total' => $expectedTotal,
            'mds_labor' => $mdsLaborCols,
            'mds_machines' => $mdsMachinesCols,
        ];

        /** @var array<int, list<string>> $mappedRolesByCol */
        $mappedRolesByCol = [];
        foreach ($expectedByRole as $roleName => $indices) {
            foreach ($indices as $colIndex) {
                $mappedRolesByCol[$colIndex][] = $roleName;
            }
        }

        $conflictCount = 0;
        foreach ($matchedRoles as $colIdx => $role) {
            $text = $normalizedNonEmpty[$colIdx] ?? '';
            if (
                ($text !== '' && isset($initialHeaderCellsByCol[$colIdx][$text]))
                || isset($initialHeaderRolesByCol[$colIdx][$role])
            ) {
                continue;
            }

            if (
                ($role === 'mds_labor' && isset($initialHeaderRolesByCol[$colIdx]['mds_machines']))
                || ($role === 'mds_machines' && isset($initialHeaderRolesByCol[$colIdx]['mds_labor']))
            ) {
                $conflictCount++;

                continue;
            }

            $expectedCols = $expectedByRole[$role] ?? [];
            if ($expectedCols !== [] && ! in_array($colIdx, $expectedCols, true)) {
                $conflictCount++;

                continue;
            }

            $mappedRoles = $mappedRolesByCol[$colIdx] ?? null;
            if ($mappedRoles !== null && ! in_array($role, $mappedRoles, true)) {
                $conflictCount++;

                continue;
            }

            if (
                $expectedCols === []
                && in_array($role, [
                    'unit_price',
                    'unit_price_base',
                    'unit_price_curr',
                    'total',
                    'index',
                    'coef',
                    'qty_formula',
                    'mds_labor',
                    'mds_machines',
                ], true)
            ) {
                $conflictCount++;
            }
        }

        if ($matchedCount === 2) {
            return $conflictCount >= 2 ? 'divergent' : null;
        }

        if ($conflictCount >= 1) {
            return 'divergent';
        }

        return 'aligned';
    }
}
