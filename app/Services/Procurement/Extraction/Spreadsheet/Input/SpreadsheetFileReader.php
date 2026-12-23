<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Input;

use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\ParseLimits;
use App\Services\Procurement\Extraction\Spreadsheet\WorkbookParser;
use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\EstimateBcMath;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\ODS\Options as OdsOptions;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\ODS\Sheet as OdsSheet;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Reader\XLSX\Sheet as XlsxSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;

final readonly class SpreadsheetFileReader
{
    public function __construct(
        private XlsxResourceGuard $xlsxGuard,
        private ?SpreadsheetSheetFilter $sheetFilter,
        private ?LibreOfficeConverter $libreOffice,
        private WorkbookParser $workbook,
    ) {}

    /**
     * Parses a local `.xlsx`, `.ods`, or `.xls` spreadsheet file deterministically.
     *
     * @return array<string, mixed>
     */
    public function parse(
        string $filePath,
        string $extension,
        ?ColumnMapperOutput $columnMap = null,
        ?float $deadlineAt = null,
        int $maxRowsPerSheet = ParseLimits::MAX_ROWS_PER_SHEET,
    ): array {
        if (str_contains($filePath, '://') || ($realPath = realpath($filePath)) === false || ! is_file($realPath)) {
            throw new RuntimeException('Файл таблицы недоступен или указан через потоковую обёртку.');
        }

        $extension = strtolower(trim($extension));
        $effectivePath = $realPath;
        $effectiveExtension = $extension;
        $tempDir = null;

        try {
            if ($extension === 'xls') {
                if ($this->libreOffice === null) {
                    throw new RuntimeException('Конвертер LibreOffice необходим для разбора бинарного .xls.');
                }
                $tempDir = PipelineTemporaryFile::createDirectory(prefix: 'det_xls_');
                $effectivePath = $this->libreOffice->toXlsx($realPath, $tempDir, $deadlineAt);
                $effectiveExtension = 'xlsx';
            }

            if (! in_array($effectiveExtension, ['xlsx', 'ods'], true)) {
                throw new RuntimeException('Неподдерживаемый формат таблицы.');
            }

            // PR-1 fix: enforce XlsxResourceGuard on BOTH .xlsx AND .ods (content.xml).
            if (! $this->xlsxGuard->accepts($effectivePath, $effectiveExtension)) {
                throw new RuntimeException("Небезопасный или повреждённый {$effectiveExtension}-файл.");
            }

            $rawNumerics = RawSpreadsheetNumericReader::extract($effectivePath, $effectiveExtension);

            $xlsxOptions = new XlsxOptions;
            $xlsxOptions->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $xlsxOptions->SHOULD_LOAD_MERGE_CELLS = true;
            // Без этого ODS RowIterator пропускает пустые строки и нумерует только непустые:
            // номер строки расходится с RawSpreadsheetNumericReader, и точное число
            // подставляется из чужой строки, а source_location смещается.
            $odsOptions = new OdsOptions;
            $odsOptions->SHOULD_PRESERVE_EMPTY_ROWS = true;

            $reader = match ($effectiveExtension) {
                'xlsx' => new XlsxReader($xlsxOptions),
                'ods' => new OdsReader($odsOptions),
            };

            $filter = $this->sheetFilter ?? new SpreadsheetSheetFilter;
            $rawSheets = [];
            $hiddenStructuredSheets = [];
            $filteredServiceSheets = [];
            $smetaRuFallbackSheets = [];

            $reader->open($effectivePath);

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $sheetName = $sheet->getName();
                    $isVisible = $sheet->isVisible();
                    $isSmetaRu = $filter->isSmetaRuStructured($sheetName);
                    $explicitlyMapped = $columnMap?->sheetByName($sheetName);
                    $sheetRawNumerics = $rawNumerics[$sheetName] ?? [];

                    // Stage 1: Visibility filter (with Smeta.ru structured exception)
                    if (! $isVisible) {
                        if ($isSmetaRu) {
                            $hiddenStructuredSheets[] = $sheetName;
                            $extracted = $this->readOpenSpoutSheetRows($sheet, $maxRowsPerSheet, $deadlineAt, $sheetRawNumerics);
                            if ($extracted['rows'] !== []) {
                                $smetaRuFallbackSheets[] = [
                                    'name' => $sheetName,
                                    'rows' => $extracted['rows'],
                                    'row_limit_exceeded' => $extracted['row_limit_exceeded'],
                                ];
                            }
                        } else {
                            $filteredServiceSheets[] = $sheetName;
                        }

                        continue;
                    }

                    // Stage 2: Dictionary service-sheet filter (unless mapper explicitly referenced it)

                    if ($explicitlyMapped === null && $filter->isServiceSheet($sheetName)) {
                        $filteredServiceSheets[] = $sheetName;
                        if ($isSmetaRu) {
                            $extracted = $this->readOpenSpoutSheetRows($sheet, $maxRowsPerSheet, $deadlineAt, $sheetRawNumerics);
                            if ($extracted['rows'] !== []) {
                                $smetaRuFallbackSheets[] = [
                                    'name' => $sheetName,
                                    'rows' => $extracted['rows'],
                                    'row_limit_exceeded' => $extracted['row_limit_exceeded'],
                                ];
                            }
                        }

                        continue;
                    }

                    $extracted = $this->readOpenSpoutSheetRows($sheet, $maxRowsPerSheet, $deadlineAt, $sheetRawNumerics);
                    if ($extracted['rows'] === []) {
                        $filteredServiceSheets[] = $sheetName;

                        continue;
                    }

                    $rawSheets[] = [
                        'name' => $sheetName,
                        'rows' => $extracted['rows'],
                        'row_limit_exceeded' => $extracted['row_limit_exceeded'],
                    ];
                }
            } finally {
                $reader->close();
            }

            $preservedFallback = false;
            if ($rawSheets === [] && $smetaRuFallbackSheets !== []) {
                $rawSheets = $smetaRuFallbackSheets;
                $preservedFallback = true;
            }

            return $this->workbook->parse(
                rawSheets: $rawSheets,
                columnMap: $columnMap,
                filteredServiceSheets: $filteredServiceSheets,
                hiddenStructuredSheets: $hiddenStructuredSheets,
                preservedSmetaRuFallback: $preservedFallback,
                deadlineAt: $deadlineAt,
            );
        } finally {
            if ($tempDir !== null) {
                PipelineTemporaryFile::deleteDirectory($tempDir);
            }
        }
    }

    /**
     * @param  array<int, array<int, string>>  $sheetRawNumerics
     * @return array{rows: list<array{excel_row: int, cells: list<string>, merge_anchors?:array<int,int>}>, row_limit_exceeded: bool}
     */
    private function readOpenSpoutSheetRows(
        OdsSheet|XlsxSheet $sheet,
        int $maxRowsPerSheet,
        ?float $deadlineAt,
        array $sheetRawNumerics = [],
    ): array {
        $rows = [];
        $iterated = 0;
        $emptyRow = null;
        $limitExceeded = false;

        $merges = [];
        if ($sheet instanceof XlsxSheet) {
            foreach ($sheet->getMergeCells() as $range) {
                [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($range);
                if ($top === $bottom && $left < $right && $top <= $maxRowsPerSheet) {
                    $merges[$top][$right - 1] = $left - 1;
                }
            }
        }

        foreach ($sheet->getRowIterator() as $rowIndex => $row) {
            $iterated++;
            if ($deadlineAt !== null && ($iterated % ParseLimits::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
                throw OperationBudgetExceeded::forOperation(operation: 'чтения таблицы', availableSeconds: 0, requiredSeconds: 1);
            }

            // OpenSpout повторно отдаёт тот же объект для пустого хвоста ODS.
            // Не обрываем чтение на разрыве — после него могут остаться данные.
            if ($iterated > 1_048_576) {
                $limitExceeded = true;

                break;
            }
            if ($row === $emptyRow) {
                continue;
            }

            $excelRow = is_int($rowIndex) ? $rowIndex : $iterated;
            $rawRowCells = array_values($row->getCells());
            $cells = [];
            foreach ($rawRowCells as $colZero => $cell) {
                if ($cell instanceof ErrorCell) {
                    $cells[] = trim($cell->getRawValue());
                } elseif (($cell instanceof NumericCell || $cell instanceof FormulaCell) && isset($sheetRawNumerics[$excelRow][$colZero + 1])) {
                    $cells[] = $sheetRawNumerics[$excelRow][$colZero + 1];
                } elseif ($cell instanceof FormulaCell) {
                    $cells[] = self::cellText($cell->getComputedValue() ?? $cell->getValue());
                } else {
                    $cells[] = self::cellText($cell->getValue());
                }
            }

            if (CellValue::isEmpty($cells)) {
                $emptyRow = $row;

                continue;
            }

            if ($excelRow > $maxRowsPerSheet) {
                $limitExceeded = true;

                break;
            }

            $rows[] = [
                'excel_row' => $excelRow,
                'cells' => $cells,
                'merge_anchors' => $merges[$excelRow] ?? [],
            ];
        }

        return ['rows' => $rows, 'row_limit_exceeded' => $limitExceeded];
    }

    private static function cellText(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_float($value)) {
            // 15 значащих цифр без двоичного хвоста, как в estimates-kit.
            return EstimateBcMath::floatText($value);
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
