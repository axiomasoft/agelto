<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Extraction\Spreadsheet\Layout\GridDetector;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

final readonly class WorkbookParser
{
    private SheetParser $sheetParser;

    public function __construct(
        RowClassifier $classifier,
        private ?Column10SwapInspector $column10Inspector = null,
        private ?ParsingDictionaryRepository $dictionaries = null,
        private GridDetector $grid = new GridDetector,
    ) {
        $this->sheetParser = new SheetParser($classifier, $grid);
    }

    /**
     * @param  list<array{name: string, sheet_number?: int, rows: list<array{excel_row: int, cells: list<string>, merge_anchors?:array<int,int>}>, row_limit_exceeded: bool}>  $rawSheets
     * @param  list<string>  $filteredServiceSheets
     * @param  list<string>  $hiddenStructuredSheets
     * @return array<string, mixed>
     */
    public function parse(
        array $rawSheets,
        ?ColumnMapperOutput $columnMap,
        array $filteredServiceSheets,
        array $hiddenStructuredSheets,
        bool $preservedSmetaRuFallback,
        ?float $deadlineAt,
    ): array {
        $grid = null;
        $headerSampleRows = [];
        $allSections = [];
        $allSubsections = [];
        $allItems = [];
        $allTotals = [];
        $allAnomalousRanges = [];
        $allUnparsedRowIndexes = [];
        $totalUnparsedRows = 0;
        $totalCandidateRows = 0;
        $anyRowLimitExceeded = false;
        $sheetResults = [];
        $candidateSheets = [];
        $column10Inspections = [];
        $inspector = $this->column10Inspector ?? new Column10SwapInspector($this->dictionaries);

        foreach ($rawSheets as $sheetPosition => $rawSheet) {
            $sheetName = $rawSheet['name'];
            $sheetNumber = $rawSheet['sheet_number'] ?? ($sheetPosition + 1);
            $rows = $rawSheet['rows'];

            $candidateSheets[] = [
                'sheet_name' => $sheetName,
                'sheet_number' => $sheetNumber,
                'non_empty_rows' => count($rows),
                'is_estimate_like' => $this->grid->isEstimateLikeSheet($rows, $inspector),
            ];

            if ($rawSheet['row_limit_exceeded']) {
                $anyRowLimitExceeded = true;
            }

            foreach ($rows as $rowEntry) {
                if (count($headerSampleRows) < 40) {
                    $headerSampleRows[] = $rowEntry['cells'];
                } else {
                    break;
                }
            }

            $mappedSheet = $columnMap?->sheetByName($sheetName);
            if ($columnMap !== null && $mappedSheet !== null && ! $mappedSheet->is_estimate_sheet) {
                $filteredServiceSheets[] = $sheetName;

                continue;
            }

            $parsedSheet = $this->sheetParser->parse(
                inspector: $this->column10Inspector ?? new Column10SwapInspector($this->dictionaries),
                sheetName: $sheetName,
                sheetNumber: $sheetNumber,
                rows: $rows,
                mappedSheet: $mappedSheet,
                rowLimitExceeded: $rawSheet['row_limit_exceeded'],
                deadlineAt: $deadlineAt,
            );

            if ($parsedSheet === null) {
                continue;
            }

            $grid ??= $parsedSheet['grid'];
            $sheetResults[] = $parsedSheet;
            if ($parsedSheet['column10_inspection'] !== null) {
                $column10Inspections[$sheetName] = $parsedSheet['column10_inspection'];
            }

            $sectionOffset = count($allSections);
            // Индексы подразделов тоже локальны для листа: сдвигаем их вместе с разделами.
            $subsectionOffset = count($allSubsections);
            foreach ($parsedSheet['sections'] as $sec) {
                $allSections[] = $sec;
            }
            foreach ($parsedSheet['subsections'] as $sub) {
                if (is_int($sub['parent_section_index'] ?? null)) {
                    $sub['parent_section_index'] += $sectionOffset;
                }
                $allSubsections[] = $sub;
            }
            foreach ($parsedSheet['items'] as $item) {
                if (is_int($item['section_index'] ?? null)) {
                    $item['section_index'] += $sectionOffset;
                }
                if (is_int($item['subsection_index'] ?? null)) {
                    $item['subsection_index'] += $subsectionOffset;
                }
                $allItems[] = $item;
            }
            foreach ($parsedSheet['totals'] as $total) {
                if (is_int($total['section_index'] ?? null)) {
                    $total['section_index'] += $sectionOffset;
                }
                $allTotals[] = $total;
            }
            foreach ($parsedSheet['anomalous_ranges'] as $anomalousRow) {
                $allAnomalousRanges[] = $anomalousRow;
            }
            foreach ($parsedSheet['unparsed_row_indexes'] as $unparsedRow) {
                $allUnparsedRowIndexes[] = $unparsedRow;
            }

            $totalUnparsedRows += $parsedSheet['unparsed_rows'];
            $totalCandidateRows += $parsedSheet['total_candidate_rows'];
        }

        $problemRows = $totalUnparsedRows + count($allAnomalousRanges);
        $errorRate = $totalCandidateRows > 0
            ? bcdiv((string) $problemRows, (string) $totalCandidateRows, 6)
            : '0.000000';

        return [
            'grid' => $grid,
            'requires_header_fallback' => $sheetResults === [],
            'header_sample_rows' => $sheetResults === [] ? $headerSampleRows : [],
            'sections' => $allSections,
            'subsections' => $allSubsections,
            'items' => $allItems,
            'totals' => $allTotals,
            'anomalous_ranges' => $allAnomalousRanges,
            'sheets' => $sheetResults,
            'candidate_sheets' => $candidateSheets,
            'filtered_service_sheets' => $filteredServiceSheets,
            'hidden_structured_sheets' => $hiddenStructuredSheets,
            'preserved_smeta_ru_fallback' => $preservedSmetaRuFallback,
            'column10_inspections' => $column10Inspections,
            'unparsed_rows' => $totalUnparsedRows,
            'unparsed_row_indexes' => $allUnparsedRowIndexes,
            'total_candidate_rows' => $totalCandidateRows,
            'error_rate' => $errorRate,
            'row_limit_exceeded' => $anyRowLimitExceeded,
        ];
    }
}
