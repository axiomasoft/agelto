<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\ColumnNumbering;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\GridDetector;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\HeaderBaseline;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\MidSheetHeader;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\SheetHeaders;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\EstimateRow;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\EstimateRows;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\ItemArithmetic;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\SheetContext;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\SheetState;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

/** @phpstan-import-type ParsedEstimateItem from SheetState */
final readonly class SheetParser
{
    private MidSheetHeader $midSheetHeader;

    private EstimateRows $dataRows;

    public function __construct(
        RowClassifier $classifier,
        private GridDetector $grid,
        private ItemArithmetic $arithmetic = new ItemArithmetic,
    ) {
        $this->midSheetHeader = new MidSheetHeader($classifier);
        $this->dataRows = new EstimateRows($classifier);
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>, merge_anchors?:array<int,int>}>  $rows
     * @return array{
     *     sheet_name: string,
     *     sheet_number: int,
     *     grid: string,
     *     estimate_type: string,
     *     form_variant: ?string,
     *     calc_method: ?string,
     *     unit_scale_rub: int,
     *     columns: array<string, ?int>,
     *     passport_cells: array<string, string>,
     *     column10_inspection: array<string, mixed>|null,
     *     column10_ambiguous: bool,
     *     column10_swap_corrected: bool,
     *     mds_cols6_col7_swapped: bool,
     *     source_row_start: ?int,
     *     source_row_end: ?int,
     *     sections: list<array<string, mixed>>,
     *     subsections: list<array<string, mixed>>,
     *     items: list<ParsedEstimateItem>,
     *     totals: list<array<string, mixed>>,
     *     anomalous_ranges: list<int>,
     *     unparsed_rows: int,
     *     unparsed_row_indexes: list<int>,
     *     row_diagnostics: list<array<string, mixed>>,
     *     total_candidate_rows: int,
     *     error_rate: numeric-string,
     *     row_limit_exceeded: bool,
     *     layout_shift_detected: bool,
     *     layout_shift_rows: list<int>
     * }|null
     */
    public function parse(
        Column10SwapInspector $inspector,
        string $sheetName,
        int $sheetNumber,
        array $rows,
        ?ColumnMapperSheet $mappedSheet,
        bool $rowLimitExceeded,
        ?float $deadlineAt,
    ): ?array {
        $estimateType = $mappedSheet !== null ? ($mappedSheet->estimate_type ?? EstimateType::LocalEstimate) : EstimateType::LocalEstimate;
        $unitScaleRub = $mappedSheet !== null ? $mappedSheet->unit_scale_rub : 1;
        $passportCells = $mappedSheet !== null ? $mappedSheet->passportMap() : [];
        $totalsZeroRow = $mappedSheet?->totals_row_start;
        $dataEndZeroRow = $mappedSheet?->data_row_end;

        if ($mappedSheet !== null) {
            // Path 1: ColumnMapperOutput v2 guided parsing
            $headerRows = $this->grid->collectHeaderRowsForMappedSheet($rows, $mappedSheet);
            $mergedHeaders = Column10SwapInspector::flattenMergedHeaders($headerRows);
            $headerSignatures = HeaderBaseline::buildHeaderRepeatSignatures($headerRows);
            $headerPositionalSignatures = HeaderBaseline::buildHeaderPositionalSignatures($headerRows);

            $dataStartPosition = $this->grid->findDataStartPosition($rows, $mappedSheet);
            $initialNumbering = ColumnNumbering::findInitialNumbering($rows, $dataStartPosition);
            $sampleDataCells = [];
            for ($i = $dataStartPosition; $i < count($rows) && count($sampleDataCells) < 40; $i++) {
                $sampleRow = $rows[$i] ?? throw new \LogicException("Missing sample row at index {$i}.");
                $sampleDataCells[] = $sampleRow['cells'];
            }

            $inspection = $inspector->inspectAndCorrectSheet($mappedSheet, $mergedHeaders, $sampleDataCells);
            $effectiveSheet = $inspection->correctedSheet ?? $mappedSheet;
            $formVariant = $effectiveSheet->form_variant ?? $inspection->detectedVariant;
            $calcMethod = $effectiveSheet->calc_method ?? $inspection->detectedCalcMethod;
            $columns = $effectiveSheet->columns;
            $mdsCols6And7Swapped = $inspection->mdsCols6And7Swapped;
            $sheetGrid = $this->grid->gridCodeForVariant($formVariant);
            $headerBaseline = HeaderBaseline::buildInitialHeaderBaseline($headerRows, $columns, $formVariant);
        } else {
            // Path 2: Standalone auto-detection (no LLM column_mapper)
            $detected = $this->grid->detectStandaloneGrid($rows, $inspector);
            if ($detected === null) {
                return null;
            }

            $sheetGrid = $detected['grid'];
            if ($sheetGrid === 'act') {
                $estimateType = EstimateType::Act;
            } elseif ($sheetGrid === 'summary' || $sheetGrid === 'ks3') {
                $estimateType = $sheetGrid === 'ks3' ? EstimateType::SummaryCertificate : EstimateType::SummaryEstimate;
                $labels = implode(' ', array_merge(...$detected['header_rows']));
                $unitScaleRub = preg_match('/тыс\.?\s*руб/iu', $labels) ? 1000 : 1;
            } elseif ($sheetGrid === 'quantities') {
                $estimateType = EstimateType::BillOfQuantities;
            }
            $formVariant = $detected['form_variant'];
            $calcMethod = $detected['calc_method'];
            $columns = $detected['columns'];
            $inspection = $detected['inspection'];
            $mdsCols6And7Swapped = $detected['mds_swapped'];
            $dataStartPosition = $detected['data_start_position'];
            $headerSignatures = $detected['header_signatures'];
            $headerPositionalSignatures = $detected['header_positional_signatures'];
            $headerBaseline = HeaderBaseline::buildInitialHeaderBaseline($detected['header_rows'], $columns, $formVariant);
            $initialNumbering = $detected['initial_numbering'];
        }

        $context = new SheetContext(
            $sheetName, $sheetNumber, $columns, $formVariant, $estimateType,
            $formVariant === EstimateFormVariant::Rim421_12Col || $calcMethod === CalcMethod::ResourceIndex,
            $mdsCols6And7Swapped, $unitScaleRub,
        );
        $headers = new SheetHeaders(
            $context, $this->midSheetHeader, $sheetGrid, $headerSignatures,
            $headerPositionalSignatures, $headerBaseline, $initialNumbering,
        );
        $state = new SheetState;
        $sourceRowStart = null;
        $sourceRowEnd = null;
        $processedDataRows = 0;
        $summary = false;

        for ($i = $dataStartPosition; $i < count($rows); $i++) {
            $processedDataRows++;
            if ($deadlineAt !== null && ($processedDataRows % ParseLimits::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
                throw OperationBudgetExceeded::forOperation(operation: 'разбора строк сметы', availableSeconds: 0, requiredSeconds: 1);
            }

            $row = $rows[$i] ?? throw new \LogicException("Missing data row at index {$i}.");
            $excelRow = $row['excel_row'];
            $zeroRow = $excelRow - 1;
            $cells = $row['cells'];

            $inStrictTotalsBlock = $totalsZeroRow !== null && $zeroRow >= $totalsZeroRow;
            if ($headers->consume($cells, $excelRow, $inStrictTotalsBlock, $state)) {
                continue;
            }

            $inTotalsBlock = $inStrictTotalsBlock
                || ($dataEndZeroRow !== null && $zeroRow > $dataEndZeroRow);
            // В автономном режиме границы концевика нет в карте колонок.
            // Ограничиваем её явной шапкой итогов и строками без реквизитов работы.
            if ($mappedSheet === null) {
                $title = CellValue::cellAt($cells, $columns->name);
                $position = CellValue::cellAt($cells, $columns->position_no);
                $code = CellValue::cellAt($cells, $columns->code);
                $heading = trim($position.' '.$code.' '.$title);
                $marker = preg_match('/^итоги\s+по\s+(?:смете|акту|(?:под)?разделу|главе)\b/iu', $heading) === 1;
                $summary = $marker || ($summary && $position === '' && $code === ''
                    && CellValue::cellAt($cells, $columns->unit) === ''
                    && preg_match('/^(?:раздел|подраздел|глава)\b/iu', $title) !== 1);
                if ($summary && CellValue::cellAt($cells, $columns->quantity) !== '') {
                    // Не принимать трудозатраты из справочного блока за новую работу или сумму.
                    $state->unparsedRowIndexes[] = $excelRow;

                    continue;
                }
                // У РИМ расшифровка подытога часто не имеет отдельного заголовка.
                // Следующую работу даже без номера отличают единица, количество или цена.
                $unit = CellValue::cellAt($cells, $columns->unit);
                $state->rimSummary = $state->rimSummary && $position === '' && $code === ''
                    && ($unit === '' || $unit === $title)
                    && CellValue::cellAt($cells, $columns->quantity) === ''
                    && CellValue::cellAt($cells, $columns->unit_price_curr) === ''
                    && CellValue::cellAt($cells, $columns->unit_price_base) === ''
                    && preg_match('/^(?:раздел|подраздел|глава)\b/iu', $title) !== 1;
                $inTotalsBlock = $summary || $state->rimSummary;
            }
            $sourceRowStart ??= $excelRow;
            $sourceRowEnd = $excelRow;

            $this->dataRows->consume(new EstimateRow($context, $excelRow, $cells, $inTotalsBlock, $row['merge_anchors'] ?? []), $state);
        }

        $this->arithmetic->validate($context, $state);
        $unparsedRows = count($state->unparsedRowIndexes);
        $totalCandidateRows = count($state->items) + $unparsedRows;
        $problemRows = $unparsedRows + count($state->anomalousRanges);
        $errorRate = $totalCandidateRows > 0
            ? bcdiv((string) $problemRows, (string) $totalCandidateRows, 6)
            : '0.000000';

        return [
            'sheet_name' => $sheetName,
            'sheet_number' => $sheetNumber,
            'grid' => $sheetGrid,
            'estimate_type' => $estimateType->value,
            'form_variant' => $formVariant?->value,
            'calc_method' => $calcMethod?->value,
            'unit_scale_rub' => $unitScaleRub,
            'columns' => $columns->asMap(),
            'passport_cells' => $passportCells,
            'column10_inspection' => $inspection?->toTelemetryArray(),
            'column10_ambiguous' => $inspection !== null && $inspection->ambiguous,
            'column10_swap_corrected' => $inspection !== null && $inspection->swapCorrected,
            'mds_cols6_col7_swapped' => $mdsCols6And7Swapped,
            'source_row_start' => $sourceRowStart,
            'source_row_end' => $sourceRowEnd,
            'sections' => $state->sections,
            'subsections' => $state->subsections,
            'items' => $state->items,
            'totals' => $state->totals,
            'anomalous_ranges' => $state->anomalousRanges,
            'unparsed_rows' => $unparsedRows,
            'unparsed_row_indexes' => $state->unparsedRowIndexes,
            'row_diagnostics' => $state->rowDiagnostics,
            'total_candidate_rows' => $totalCandidateRows,
            'error_rate' => $errorRate,
            'row_limit_exceeded' => $rowLimitExceeded,
            'layout_shift_detected' => $state->layoutShiftRows !== [],
            'layout_shift_rows' => $state->layoutShiftRows,
        ];
    }
}
