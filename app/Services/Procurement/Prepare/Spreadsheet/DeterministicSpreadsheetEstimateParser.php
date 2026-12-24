<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\ParsingDictionaries;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Extraction\Spreadsheet\Input\SpreadsheetFileReader;
use App\Services\Procurement\Extraction\Spreadsheet\Input\TextGridCodec;
use App\Services\Procurement\Extraction\Spreadsheet\ParseLimits;
use App\Services\Procurement\Extraction\Spreadsheet\Rows\SheetState;
use App\Services\Procurement\Extraction\Spreadsheet\WorkbookParser;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;

/**
 * Общий вход для файлов и TextGrid. Листы обрабатываются независимо,
 * WorkbookParser объединяет позиции и пересчитывает индексы разделов.
 *
 * @phpstan-import-type ParsedEstimateItem from SheetState
 */
final class DeterministicSpreadsheetEstimateParser
{
    public const int MAX_ROWS_PER_SHEET = ParseLimits::MAX_ROWS_PER_SHEET;

    public const int DEADLINE_CHECK_INTERVAL = ParseLimits::DEADLINE_CHECK_INTERVAL;

    public const int RIK_PREFIX_COMPARE_LENGTH = 250;

    public const string TEXT_GRID_ESCAPED_MARKER = TextGridCodec::TEXT_GRID_ESCAPED_MARKER;

    private readonly RowClassifier $classifier;

    private readonly WorkbookParser $workbook;

    private readonly SpreadsheetFileReader $reader;

    public function __construct(
        XlsxResourceGuard $xlsxGuard = new XlsxResourceGuard,
        private readonly ?SpreadsheetSheetFilter $sheetFilter = null,
        ?Column10SwapInspector $column10Inspector = null,
        ?ParsingDictionaryRepository $dictionaries = null,
        ?LibreOfficeConverter $libreOffice = null,
    ) {
        $this->classifier = new RowClassifier(new ParsingDictionaries($dictionaries));
        $this->workbook = new WorkbookParser($this->classifier, $column10Inspector, $dictionaries);
        $this->reader = new SpreadsheetFileReader($xlsxGuard, $sheetFilter, $libreOffice, $this->workbook);
    }

    /**
     * ПК «РИК» `.xls` anomaly helper: binary `.xls` truncates cell strings at 255 chars,
     * so cross-checks compare normalized 250-char prefixes (04 §3.2.1).
     */
    public static function namesMatchRikPrefix(string $left, string $right): bool
    {
        $a = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $left)), 'UTF-8');
        $b = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $right)), 'UTF-8');

        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        $prefixA = mb_substr($a, 0, self::RIK_PREFIX_COMPARE_LENGTH, 'UTF-8');
        $prefixB = mb_substr($b, 0, self::RIK_PREFIX_COMPARE_LENGTH, 'UTF-8');

        return mb_strlen($prefixA, 'UTF-8') >= self::RIK_PREFIX_COMPARE_LENGTH
            && $prefixA === $prefixB;
    }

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
        int $maxRowsPerSheet = self::MAX_ROWS_PER_SHEET,
    ): array {
        return $this->reader->parse($filePath, $extension, $columnMap, $deadlineAt, $maxRowsPerSheet);
    }

    /**
     * Parses a prepared `text_grid` representation (from TextGridRenderer) deterministically
     * using ColumnMapperOutput v2 (Track 2a) or auto-detected grids.
     *
     * @return array<string, mixed>
     */
    public function parseTextGrid(
        string $textGrid,
        ?ColumnMapperOutput $columnMap = null,
        ?float $deadlineAt = null,
        int $maxRowsPerSheet = self::MAX_ROWS_PER_SHEET,
        mixed $gridMerges = null,
    ): array {
        $filter = $this->sheetFilter ?? new SpreadsheetSheetFilter;
        $decodedSheets = self::decodeTextGridSheets($textGrid, $maxRowsPerSheet, $deadlineAt);

        $rawSheets = [];
        $filteredServiceSheets = [];
        $hiddenStructuredSheets = [];

        if ($gridMerges !== null && (! is_array($gridMerges) || ! array_is_list($gridMerges) || count($gridMerges) !== count($decodedSheets))) {
            throw new \UnexpectedValueException('Spreadsheet merge metadata does not match sheets.');
        }
        foreach ($decodedSheets as $index => $sheet) {
            if ($gridMerges !== null) {
                $sheet['rows'] = TextGridCodec::withoutMergeCopies($sheet['rows'], $gridMerges[$index] ?? null);
            }
            $name = $sheet['name'];
            $explicitlyMapped = $columnMap?->sheetByName($name);

            if ($explicitlyMapped === null && $filter->isServiceSheet($name) && ! $filter->isSmetaRuStructured($name)) {
                $filteredServiceSheets[] = $name;

                continue;
            }

            if ($sheet['rows'] === []) {
                $filteredServiceSheets[] = $name;

                continue;
            }

            $rawSheets[] = $sheet;
        }

        return $this->workbook->parse(
            rawSheets: $rawSheets,
            columnMap: $columnMap,
            filteredServiceSheets: $filteredServiceSheets,
            hiddenStructuredSheets: $hiddenStructuredSheets,
            preservedSmetaRuFallback: false,
            deadlineAt: $deadlineAt,
        );
    }

    public static function escapeTextGridCell(string $cell): string
    {
        return TextGridCodec::escapeTextGridCell($cell);
    }

    public static function unescapeTextGridCell(string $cell): string
    {
        return TextGridCodec::unescapeTextGridCell($cell);
    }

    /**
     * Decodes a `text_grid` string (`## SHEET: ...`, `[sheet:N:row:R]`, `<row>\t<c0>\t<c1>...`)
     * into structured sheet/row arrays with 1-based Excel row numbers preserved and embedded cell
     * newlines/tabs preserved without splitting rows or shifting columns.
     *
     * @return list<array{name: string, sheet_number: int, rows: list<array{excel_row: int, cells: list<string>}>, row_limit_exceeded: bool}>
     */
    public static function decodeTextGridSheets(
        string $textGrid,
        int $maxRowsPerSheet = self::MAX_ROWS_PER_SHEET,
        ?float $deadlineAt = null,
    ): array {
        return TextGridCodec::decodeTextGridSheets($textGrid, $maxRowsPerSheet, $deadlineAt);
    }

    /**
     * Classifies a total row caption into one of the 19 `TotalKind` 2026 values + optional VAT/charge rate
     * using DB dictionary `estimate_total_labels` (longest-alias-first, tie-broken by `sort_order`).
     *
     * @return array{total_kind: TotalKind, is_section_subtotal: bool, rate: numeric-string|null}
     */
    public function classifyTotalLabel(
        string $label,
        bool $inTotalsBlock = false,
        ?EstimateFormVariant $formVariant = null,
        ?EstimateType $estimateType = null,
    ): array {
        return $this->classifier->classifyTotalLabel($label, $inTotalsBlock, $formVariant, $estimateType);
    }

    /**
     * Classifies a sub-row resource into a canonical `ResourceType` using `estimate_resource_types` DB dictionary.
     */
    public function classifyResourceType(string $name, string $code = '', string $unit = ''): ResourceType
    {
        return $this->classifier->classifyResourceType($name, $code, $unit);
    }

    public static function isFormulaError(string $value): bool
    {
        return CellValue::isFormulaError($value);
    }
}
