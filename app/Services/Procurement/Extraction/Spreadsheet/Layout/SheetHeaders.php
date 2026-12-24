<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Services\Procurement\Extraction\Spreadsheet\Rows\SheetContext;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\SheetState;

final readonly class SheetHeaders
{
    /**
     * @param  array<string, true>  $headerSignatures
     * @param  array<string, true>  $headerPositionalSignatures
     * @param  array{cells_by_col: array<int, array<string, true>>, roles_by_col: array<int, array<string, true>>, max_col: ?int}  $headerBaseline
     * @param  array{start: int, width: int}|null  $initialNumbering
     */
    public function __construct(
        private SheetContext $sheet,
        private MidSheetHeader $headers,
        private string $sheetGrid,
        private array $headerSignatures,
        private array $headerPositionalSignatures,
        private array $headerBaseline,
        private ?array $initialNumbering,
    ) {}

    /** @param list<string> $cells */
    public function consume(array $cells, int $excelRow, bool $inStrictTotalsBlock, SheetState $state): bool
    {
        $kind = $this->classify($cells, $inStrictTotalsBlock);
        if ($kind === null) {
            return false;
        }
        if ($kind !== 'aligned') {
            $state->layoutShiftRows[] = $excelRow;
            $state->rowDiagnostics[] = [
                'sheet' => $this->sheet->sheetName,
                'excel_row' => $excelRow,
                'source_location' => $this->sheet->anchor($excelRow),
                'reason' => 'mid_sheet_layout_shift',
                'kind' => $kind,
            ];
        }

        return true;
    }

    /** @param list<string> $cells */
    private function classify(array $cells, bool $inStrictTotalsBlock): ?string
    {
        $initialNumbering = $this->initialNumbering;
        $columns = $this->sheet->columns;
        $formVariant = $this->sheet->formVariant;
        $headerBaseline = $this->headerBaseline;

        // Signal A: Column numbering row mid-sheet (identical page-break repeat vs shifted/width-changed layout)
        if (ColumnNumbering::spacedTwelve($cells) !== null) {
            return isset($this->headerPositionalSignatures[HeaderBaseline::rowPositionalSignature($cells)])
                ? 'aligned' : 'shifted_numbering_row';
        }
        $numberingSpan = ColumnNumbering::numberingSpan($cells);
        if ($numberingSpan !== null) {
            $numberingMatches = $initialNumbering !== null
                ? ($numberingSpan['width'] === $initialNumbering['width'] && $numberingSpan['start'] === $initialNumbering['start'])
                : ColumnNumbering::isNumberingSpanAlignedWithSheet(
                    start: $numberingSpan['start'],
                    width: $numberingSpan['width'],
                    sheetGrid: $this->sheetGrid,
                    formVariant: $formVariant,
                    columns: $columns,
                    initialHeaderMaxCol: $headerBaseline['max_col'],
                );

            return $numberingMatches ? 'aligned' : 'shifted_numbering_row';
        }

        // Повторы объединённых граф меняют макет только при исходной сплошной нумерации.
        if (ColumnNumbering::mergedNumberingSpan($cells) !== null) {
            return $initialNumbering !== null ? 'shifted_numbering_row' : 'aligned';
        }

        if (HeaderBaseline::isRepeatedHeaderRow($cells, $this->headerSignatures)) {
            $signature = HeaderBaseline::rowPositionalSignature($cells);

            return $signature === '' || ! isset($this->headerPositionalSignatures[$signature])
                ? 'shifted_repeated_header' : 'aligned';
        }

        // Signal C: Mid-sheet header classification (divergent secondary table vs valid aligned header repeat)
        // Only suppress inside explicit totals_row_start..end so secondary tables after data_row_end are caught.
        $midSheetHeaderState = $this->headers->classifyMidSheetHeaderRow(
            cells: $cells,
            columns: $columns,
            formVariant: $formVariant,
            mdsCols6And7Swapped: $this->sheet->mdsCols6And7Swapped,
            initialHeaderCellsByCol: $headerBaseline['cells_by_col'],
            initialHeaderRolesByCol: $headerBaseline['roles_by_col'],
            inStrictTotalsBlock: $inStrictTotalsBlock,
        );

        return $midSheetHeaderState === 'divergent' ? 'divergent_mid_sheet_header' : $midSheetHeaderState;
    }
}
