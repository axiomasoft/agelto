<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\DecimalNormalizer;
use App\Support\Numbers\EstimateBcMath;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\ODS\Options as OdsOptions;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\ODS\Sheet as OdsSheet;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Reader\XLSX\Sheet as XlsxSheet;
use RuntimeException;

/**
 * Deterministic Spreadsheet Estimate Parser v2 (PR-1, 04 §3.2.4).
 *
 * - Dynamic 0-based column reading via ColumnMapperOutput v2 (or Column10SwapInspector auto-detection);
 *   zero hardcoded `$offset+4/+5/+6` offsets.
 * - Full PHP 8.6 BCMath arithmetic (zero floats for money, quantities, prices, indices, or error ratios).
 * - XlsxResourceGuard enforced on BOTH `.xlsx` AND `.ods` (`content.xml`); `.xls` converted via LibreOffice.
 * - 2-stage sheet filtering (visibility + Smeta.ru structured fallback + `excel_service_sheets` dictionary).
 * - Hard cap 50,000 rows/sheet + deadline check every 500 rows.
 * - DB dictionary-driven row classification (`spreadsheet_row_patterns`, `estimate_total_labels`,
 *   `estimate_resource_types`) covering all 19 TotalKind 2026 values and 6 ResourceType values.
 *
 * @phpstan-type ParsedEstimateItem array{
 *     sheet: string,
 *     row: int,
 *     source_location: string,
 *     row_type: string,
 *     section_index: ?int,
 *     subsection_index: ?int,
 *     num: string,
 *     estimate_position_no?: ?string,
 *     code: string,
 *     name: string,
 *     unit: string,
 *     quantity: ?numeric-string,
 *     unit_price: ?string,
 *     unit_price_base: ?numeric-string,
 *     unit_price_curr: ?numeric-string,
 *     total_price_base: ?numeric-string,
 *     total_price_curr: ?numeric-string,
 *     amount: ?string,
 *     index_code: string,
 *     index_value: ?numeric-string,
 *     cost_coefficients: ?numeric-string,
 *     cost_coefficients_raw?: ?string,
 *     labor_hours: ?string,
 *     is_deductible: bool,
 *     vor_formula: ?string,
 *     vor_project_link: ?string,
 *     ks3_amounts: array{since_start: ?string, since_year_start: ?string, reporting_period: ?string}|null,
 *     mds_breakdown?: array{
 *         unit_labor: ?string,
 *         unit_machines: ?string,
 *         unit_machinist_salary: ?string,
 *         total_labor: ?string,
 *         total_machines: ?string,
 *         total_machinist_salary: ?string
 *     }|null,
 *     resources: list<array<string, mixed>>,
 *     cost_elements: list<array<string, mixed>>,
 *     total_anchor?: string, direct_costs_curr?: ?numeric-string, direct_costs_base?: ?numeric-string,
 *     fot_curr?: ?numeric-string, nr_amount?: ?numeric-string, sp_amount?: ?numeric-string,
 *     nr_rate_base?: ?numeric-string, nr_coeff?: ?numeric-string, nr_rate_applied?: ?numeric-string,
 *     sp_rate_base?: ?numeric-string, sp_coeff?: ?numeric-string, sp_rate_applied?: ?numeric-string
 * }
 */
final class DeterministicSpreadsheetEstimateParser
{
    public const int MAX_ROWS_PER_SHEET = 50_000;

    public const int DEADLINE_CHECK_INTERVAL = 500;

    public const int RIK_PREFIX_COMPARE_LENGTH = 250;

    public const string TEXT_GRID_ESCAPED_MARKER = '## TEXT_GRID_FORMAT: escaped_v1';

    /** @var numeric-string */
    private const string DEFAULT_LINE_TOLERANCE_RUB = '0.05';

    /** @var numeric-string */
    private const string DEFAULT_LINE_TOLERANCE_RATIO = '0.001';

    /** @var list<string> */
    private const array FORMULA_ERROR_TOKENS = [
        '#REF!', '#DIV/0!', '#VALUE!', '#NAME?', '#N/A', '#NUM!', '#NULL!', '#CALC!', '#SPILL!',
    ];

    /** @var array<string, list<string>> */
    private const array DEFAULT_ROW_PATTERNS = [
        'summary' => [
            '(?:итого|всего)\s+по\s+(?:смете|акту)',
            'всего\s+с\s+(?:учетом\s+)?ндс',
            '^\s*(?:в\s+т\.?\s*ч\.?\s*)?ндс\b',
            'компенсаци[яи]\s+(?:затрат\s+на\s+уплату\s+|входного\s+)?ндс',
            'итого\s+с\s+(?:учетом\s+)?компенсаци',
            'резерв\s+средств\s+на\s+непредвиден',
            'лимитирован\w*\s+затрат',
            'временн\w*\s+здани',
            'зимн\w*\s+удорожан',
        ],
        'returnable_row' => [
            'возвратн(?:ые|ых)\s+сумм',
            'возврат\s+материалов',
        ],
        'subtotal' => [
            '(?:итого|всего)\s+по\s+(?:(?:под)?разделу|главе)',
            '^\s*итого\b',
            '^\s*всего\b',
        ],
        'section' => ['^\s*(?:раздел|глава)\b'],
        'subsection' => ['^\s*подраздел\b'],
        'cost_element' => [
            'накладные\s+расходы',
            'сметная\s+прибыль',
            '^\s*НР\b',
            '^\s*СП\b',
            '^\s*ФОТ\b',
        ],
        'equipment_row' => ['\bоборудован\w*', '\bЗСР\b', 'заготовительно-складск'],
        'deductible_row' => ['\bисключ\w*', '\bзамена\b', 'за\s+минусом'],
        'resource' => ['\b(?:ресурс|материал|машин|труд|перевозк)\w*', '^\s*ТЦ_'],
    ];

    /**
     * Ordered fallback aligned with `resources/estimates/ai/dictionaries/estimate_total_labels.json`.
     *
     * @var list<array{canonical_key: string, sort_order: int, aliases: list<string>}>
     */
    private const array DEFAULT_TOTAL_LABELS = [
        ['canonical_key' => 'grand_total', 'sort_order' => 10, 'aliases' => ['всего по смете', 'итого по смете с ндс', 'всего с ндс', 'всего по смете с учетом ндс', 'всего по смете (ндс не облагается)', 'всего по акту с ндс', 'итого с учетом ндс', 'всего за отчетный период', 'всего по форме', 'всего по акту', 'всего к оплате', 'всего сметная стоимость', 'всего по сметному расчету', 'всего по сводному сметному расчету']],
        ['canonical_key' => 'subtotal_with_compensation', 'sort_order' => 15, 'aliases' => ['итого с учетом компенсации ндс при усн', 'итого с компенсацией ндс', 'всего с учетом компенсации ндс']],
        ['canonical_key' => 'subtotal_no_vat', 'sort_order' => 20, 'aliases' => ['итого по смете', 'итого без ндс', 'итого по разделам', 'всего без ндс', 'итого по позициям', 'сумма позиций', 'итого по смете без ндс']],
        ['canonical_key' => 'section_subtotal', 'sort_order' => 25, 'aliases' => ['итого по разделу', 'всего по разделу', 'итого по подразделу', 'всего по подразделу', 'итого по главе', 'всего по главе']],
        ['canonical_key' => 'input_vat_compensation', 'sort_order' => 30, 'aliases' => ['компенсация ндс при усн', 'компенсация затрат на уплату ндс при применении усн', 'компенсация затрат на уплату ндс', 'компенсация входного ндс', 'возмещение затрат по уплате ндс при усн']],
        ['canonical_key' => 'vat_standard_22', 'sort_order' => 35, 'aliases' => ['ндс 22%', 'ндс (22%)', 'в том числе ндс 22%', 'в т.ч. ндс 22%', 'налог на добавленную стоимость 22%']],
        ['canonical_key' => 'vat_transitional_20', 'sort_order' => 40, 'aliases' => ['ндс 20%', 'ндс (20%)', 'в том числе ндс 20%', 'в т.ч. ндс 20%']],
        ['canonical_key' => 'vat_reduced_10', 'sort_order' => 45, 'aliases' => ['ндс 10%', 'ндс (10%)', 'в том числе ндс 10%']],
        ['canonical_key' => 'vat_usn_5', 'sort_order' => 50, 'aliases' => ['ндс 5%', 'ндс (5%)', 'ндс по ставке 5%', 'в том числе ндс 5%']],
        ['canonical_key' => 'vat_usn_7', 'sort_order' => 55, 'aliases' => ['ндс 7%', 'ндс (7%)', 'ндс по ставке 7%', 'в том числе ндс 7%']],
        ['canonical_key' => 'vat', 'sort_order' => 60, 'aliases' => ['ндс', 'в том числе ндс', 'в т.ч. ндс', 'налог на добавленную стоимость']],
        ['canonical_key' => 'returnable_informational', 'sort_order' => 65, 'aliases' => ['возвратные суммы', 'в том числе возвратные суммы', 'возврат материалов', 'за итогом: возвратные суммы', 'справочно: возвратные суммы']],
        ['canonical_key' => 'direct_costs', 'sort_order' => 70, 'aliases' => ['итого прямые затраты', 'прямые затраты', 'всего прямые затраты']],
        ['canonical_key' => 'labor', 'sort_order' => 75, 'aliases' => ['оплата труда рабочих', 'фонд оплаты труда', 'фот', 'в том числе оплата труда', 'озп']],
        ['canonical_key' => 'machinist_salary', 'sort_order' => 78, 'aliases' => ['оплата труда машинистов', 'в том числе оплата труда машинистов', 'зпм', 'отм']],
        ['canonical_key' => 'machines', 'sort_order' => 80, 'aliases' => ['эксплуатация машин', 'эксплуатация машин и механизмов', 'эм без зпм']],
        ['canonical_key' => 'materials', 'sort_order' => 85, 'aliases' => ['материалы', 'материальные ресурсы', 'итого материалы']],
        ['canonical_key' => 'equipment', 'sort_order' => 88, 'aliases' => ['оборудование', 'итого оборудование', 'стоимость оборудования']],
        ['canonical_key' => 'overhead', 'sort_order' => 90, 'aliases' => ['итого накладные расходы', 'накладные расходы', 'всего нр', 'итого нр']],
        ['canonical_key' => 'profit', 'sort_order' => 95, 'aliases' => ['итого сметная прибыль', 'сметная прибыль', 'всего сп', 'итого сп']],
        ['canonical_key' => 'contingency_reserve', 'sort_order' => 98, 'aliases' => ['резерв средств на непредвиденные работы и затраты', 'непредвиденные затраты', 'непредвиденные расходы']],
        ['canonical_key' => 'limited', 'sort_order' => 100, 'aliases' => ['временные здания и сооружения', 'зимнее удорожание', 'лимитированные затраты', 'прочие работы и затраты']],
    ];

    /** @var array<string, list<string>> */
    private const array DEFAULT_RESOURCE_TYPES = [
        'equipment' => ['оборудование', 'об', 'поставка оборудования', 'инженерное оборудование', 'технологическое оборудование', 'зср', 'заготовительно-складские расходы', 'equipment'],
        'labor' => ['зп', 'от', 'озп', 'зпм', 'отм', 'трудозатраты', 'чел.час', 'чел.-ч', 'оплата труда рабочих', 'оплата труда машинистов'],
        'machine' => ['эм', 'эм без зпм', 'маш.час', 'маш.-ч', 'машины и механизмы', 'эксплуатация машин', 'фсэм', 'mch'],
        'material' => ['мат', 'материалы', 'материальные ресурсы', 'фссц', 'фсбц', 'тц_', 'mat'],
        'overhead' => ['нр', 'сп', 'накладные расходы', 'сметная прибыль', 'прибыль'],
        'other' => ['перевозка грузов', 'дополнительная перевозка', 'погрузочно-разгрузочные работы', 'прр', 'фссцпг', 'шефмонтаж', 'прочие затраты'],
    ];

    /**
     * Exact prior stock snapshots that may still exist in previously seeded databases.
     *
     * @var array<string, list<list<string>>>
     */
    private const array LEGACY_ROW_PATTERNS = [
        'section' => [
            ['^\s*раздел\b'],
        ],
        'subtotal' => [
            ['(?:итого|всего)\s+по\s+(?:под)?разделу', '^\s*итого\b'],
        ],
    ];

    /**
     * @var array<string, list<list<string>>>
     */
    private const array LEGACY_TOTAL_ALIASES = [
        'section_subtotal' => [
            ['итого по разделу', 'всего по разделу', 'итого по подразделу', 'всего по подразделу'],
        ],
        'grand_total' => [
            ['всего по смете', 'итого по смете с ндс', 'всего с ндс', 'всего по смете с учетом ндс', 'всего по смете (ндс не облагается)', 'всего по акту с ндс', 'итого с учетом ндс'],
        ],
    ];

    /** @var array<string, list<string>>|null */
    private ?array $rowPatternsCache = null;

    /** @var array<string, list<non-empty-string>>|null */
    private ?array $compiledRowPatternsCache = null;

    /** @var list<array{canonical_key: string, sort_order: int, aliases: list<string>}>|null */
    private ?array $totalLabelsCache = null;

    /** @var array<string, list<string>>|null */
    private ?array $resourceTypesCache = null;

    public function __construct(
        private readonly XlsxResourceGuard $xlsxGuard = new XlsxResourceGuard,
        private readonly ?SpreadsheetSheetFilter $sheetFilter = null,
        private readonly ?Column10SwapInspector $column10Inspector = null,
        private readonly ?ParsingDictionaryRepository $dictionaries = null,
        private readonly ?LibreOfficeConverter $libreOffice = null,
    ) {}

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

            return $this->parseWorkbookSheets(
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
    ): array {
        $filter = $this->sheetFilter ?? new SpreadsheetSheetFilter;
        $decodedSheets = self::decodeTextGridSheets($textGrid, $maxRowsPerSheet, $deadlineAt);

        $rawSheets = [];
        $filteredServiceSheets = [];
        $hiddenStructuredSheets = [];

        foreach ($decodedSheets as $sheet) {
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

        return $this->parseWorkbookSheets(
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
        return str_replace(
            ['\\', "\r\n", "\r", "\n", "\t"],
            ['\\\\', '\\n', '\\n', '\\n', '\\t'],
            $cell,
        );
    }

    public static function unescapeTextGridCell(string $cell): string
    {
        if (! str_contains($cell, '\\')) {
            return $cell;
        }

        return (string) preg_replace_callback(
            '/\\\\([\\\\ntr])/',
            static fn (array $m): string => match ($m[1]) {
                '\\' => '\\',
                'n', 'r' => "\n",
                't' => "\t",
            },
            $cell,
        );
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
        $normalized = str_replace("\r\n", "\n", $textGrid);
        $lines = explode("\n", $normalized);

        /** @var list<array{name: string, sheet_number: int, entries: list<array{anchor_row: ?int, raw: string}>, row_limit_exceeded: bool, has_anchors: bool}> $rawSheetBuckets */
        $rawSheetBuckets = [];
        $currentName = null;
        $currentNumber = 0;
        /** @var list<array{anchor_row: ?int, raw: string}> $currentEntries */
        $currentEntries = [];
        $currentLimitExceeded = false;
        $currentHasAnchors = false;
        $sheetNumber = 0;
        $pendingAnchorRow = null;
        $lineCounter = 0;
        $hasEscapedMarker = false;

        foreach ($lines as $rawLine) {
            $lineCounter++;
            if ($deadlineAt !== null && ($lineCounter % self::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
                throw OperationBudgetExceeded::forOperation(operation: 'разбора текстовой сетки таблицы', availableSeconds: 0, requiredSeconds: 1);
            }

            if ($rawLine === '') {
                continue;
            }

            if (trim($rawLine) === self::TEXT_GRID_ESCAPED_MARKER) {
                $hasEscapedMarker = true;

                continue;
            }

            if (preg_match('/^##\s*SHEET:\s*(.+)$/u', $rawLine, $sheetMatch) === 1) {
                if ($currentName !== null) {
                    $rawSheetBuckets[] = [
                        'name' => $currentName,
                        'sheet_number' => $currentNumber,
                        'entries' => $currentEntries,
                        'row_limit_exceeded' => $currentLimitExceeded,
                        'has_anchors' => $currentHasAnchors,
                    ];
                }
                $sheetNumber++;
                $currentName = trim($sheetMatch[1]);
                $currentNumber = $sheetNumber;
                $currentEntries = [];
                $currentLimitExceeded = false;
                $currentHasAnchors = false;
                $pendingAnchorRow = null;

                continue;
            }

            if (preg_match('/^\[sheet:(\d+):row:(\d+)\]$/', trim($rawLine), $anchorMatch) === 1) {
                if ($currentName === null) {
                    $sheetNumber++;
                    $currentName = 'Sheet1';
                    $currentNumber = $sheetNumber;
                }
                $currentHasAnchors = true;
                $pendingAnchorRow = (int) $anchorMatch[2];

                continue;
            }

            if ($currentName === null) {
                $sheetNumber++;
                $currentName = 'Sheet1';
                $currentNumber = $sheetNumber;
            }

            // Preserve embedded newlines in unescaped anchored text_grid rows: any continuation
            // line appearing after an anchored row (before the next [sheet:N:row:R] anchor)
            // belongs to the previous row rather than creating a spurious shifted row.
            if ($currentHasAnchors && $pendingAnchorRow === null && $currentEntries !== []) {
                $lastIdx = array_key_last($currentEntries);
                $currentEntries[$lastIdx]['raw'] .= "\n".$rawLine;

                continue;
            }

            if (count($currentEntries) >= $maxRowsPerSheet) {
                $currentLimitExceeded = true;
                $pendingAnchorRow = null;

                continue;
            }

            $currentEntries[] = [
                'anchor_row' => $pendingAnchorRow,
                'raw' => $rawLine,
            ];
            $pendingAnchorRow = null;
        }

        if ($currentName !== null) {
            $rawSheetBuckets[] = [
                'name' => $currentName,
                'sheet_number' => $currentNumber,
                'entries' => $currentEntries,
                'row_limit_exceeded' => $currentLimitExceeded,
                'has_anchors' => $currentHasAnchors,
            ];
        }

        $sheets = [];
        foreach ($rawSheetBuckets as $bucket) {
            $entries = array_map(
                static fn (array $entry): array => [
                    'anchor_row' => $entry['anchor_row'],
                    'parts' => explode("\t", $entry['raw']),
                ],
                $bucket['entries'],
            );
            $hasUniformRowPrefix = false;

            if (! $bucket['has_anchors'] && $entries !== []) {
                $hasUniformRowPrefix = true;
                $prevPrefix = 0;
                foreach ($entries as $entry) {
                    $first = trim($entry['parts'][0]);
                    if (count($entry['parts']) < 2 || ! ctype_digit($first)) {
                        $hasUniformRowPrefix = false;

                        break;
                    }
                    $num = (int) $first;
                    if ($num <= $prevPrefix) {
                        $hasUniformRowPrefix = false;

                        break;
                    }
                    $prevPrefix = $num;
                }
            }

            $rows = [];
            $autoRow = 0;
            foreach ($entries as $entry) {
                $parts = $entry['parts'];
                $excelRow = $entry['anchor_row'];

                if ($excelRow !== null) {
                    if (ctype_digit(trim($parts[0])) && (int) trim($parts[0]) === $excelRow) {
                        array_shift($parts);
                    }
                } elseif ($hasUniformRowPrefix) {
                    $excelRow = (int) trim((string) array_shift($parts));
                } else {
                    $excelRow = $autoRow + 1;
                }

                $autoRow = max($autoRow, $excelRow);
                $cells = array_map(
                    static fn (string $c): string => trim($hasEscapedMarker ? self::unescapeTextGridCell($c) : $c),
                    $parts,
                );
                if (self::isEmpty($cells)) {
                    continue;
                }

                $rows[] = [
                    'excel_row' => $excelRow,
                    'cells' => $cells,
                ];
            }

            $sheets[] = [
                'name' => $bucket['name'],
                'sheet_number' => $bucket['sheet_number'],
                'rows' => $rows,
                'row_limit_exceeded' => $bucket['row_limit_exceeded'],
            ];
        }

        return $sheets;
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
        $lower = mb_strtolower(trim($label), 'UTF-8');

        // «Итого с НДС», «Всего с учётом НДС», «Итого по смете с учётом НДС» — общий итог,
        // а не сам налог: иначе короткий алиас «ндс» (или «итого по смете») выигрывает у
        // формулировок, которых нет в словаре, и итог с налогом попадает в Vat/SubtotalNoVat.
        $normalizedTotal = str_replace('ё', 'е', $lower);
        if (preg_match('/(?:^|\s)(?:итого|всего)\b.*\b(?:с|включая)\s+(?:учетом\s+)?ндс\b/u', $normalizedTotal) === 1
            && preg_match('/без\s+ндс|по\s+(?:под)?раздел|по\s+глав/u', $normalizedTotal) !== 1) {
            return ['total_kind' => TotalKind::GrandTotal, 'is_section_subtotal' => false, 'rate' => null];
        }

        $entries = $this->totalLabels();

        $bestKey = null;
        $bestLength = -1;
        $bestOrder = PHP_INT_MAX;

        foreach ($entries as $entry) {
            foreach ($entry['aliases'] as $alias) {
                $needle = mb_strtolower(trim($alias), 'UTF-8');
                if ($needle === '') {
                    continue;
                }
                if (str_contains($lower, $needle)) {
                    $len = mb_strlen($needle, 'UTF-8');
                    if ($len > $bestLength || ($len === $bestLength && $entry['sort_order'] < $bestOrder)) {
                        $bestKey = $entry['canonical_key'];
                        $bestLength = $len;
                        $bestOrder = $entry['sort_order'];
                    }
                }
            }
        }

        $extractedRate = $this->extractPercent($label);

        return match ($bestKey) {
            'grand_total' => ['total_kind' => TotalKind::GrandTotal, 'is_section_subtotal' => false, 'rate' => null],
            'subtotal_with_compensation' => ['total_kind' => TotalKind::SubtotalWithCompensation, 'is_section_subtotal' => false, 'rate' => null],
            'subtotal_no_vat' => ['total_kind' => TotalKind::SubtotalNoVat, 'is_section_subtotal' => false, 'rate' => null],
            'section_subtotal' => ['total_kind' => TotalKind::SubtotalNoVat, 'is_section_subtotal' => true, 'rate' => null],
            'input_vat_compensation' => ['total_kind' => TotalKind::InputVatCompensation, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'vat_standard_22' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '22'],
            'vat_transitional_20' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '20'],
            'vat_reduced_10' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '10'],
            'vat_usn_5' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '5'],
            'vat_usn_7' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '7'],
            'vat' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'returnable_informational' => ['total_kind' => TotalKind::ReturnableInformational, 'is_section_subtotal' => false, 'rate' => null],
            'direct_costs' => ['total_kind' => TotalKind::DirectCosts, 'is_section_subtotal' => false, 'rate' => null],
            'labor' => ['total_kind' => TotalKind::Labor, 'is_section_subtotal' => false, 'rate' => null],
            'machinist_salary' => ['total_kind' => TotalKind::MachinistSalary, 'is_section_subtotal' => false, 'rate' => null],
            'machines' => ['total_kind' => TotalKind::Machines, 'is_section_subtotal' => false, 'rate' => null],
            'materials' => ['total_kind' => TotalKind::Materials, 'is_section_subtotal' => false, 'rate' => null],
            'equipment' => ['total_kind' => TotalKind::Equipment, 'is_section_subtotal' => false, 'rate' => null],
            'overhead' => ['total_kind' => TotalKind::Overhead, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'profit' => ['total_kind' => TotalKind::Profit, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'contingency_reserve' => ['total_kind' => TotalKind::ContingencyReserve, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'limited' => ['total_kind' => TotalKind::Limited, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            default => $this->classifyFallbackTotalLabel($lower, $extractedRate, $inTotalsBlock, $formVariant, $estimateType),
        };
    }

    /**
     * @param  numeric-string|null  $extractedRate
     * @return array{total_kind: TotalKind, is_section_subtotal: bool, rate: numeric-string|null}
     */
    private function classifyFallbackTotalLabel(
        string $lower,
        ?string $extractedRate,
        bool $inTotalsBlock,
        ?EstimateFormVariant $formVariant,
        ?EstimateType $estimateType,
    ): array {
        if (str_contains($lower, 'дополн')) {
            return ['total_kind' => TotalKind::Additional, 'is_section_subtotal' => false, 'rate' => $extractedRate];
        }

        $isFinalFormContext = $inTotalsBlock
            || in_array($formVariant, [
                EstimateFormVariant::Ks2Okud0322005,
                EstimateFormVariant::Ks3Okud0322001,
                EstimateFormVariant::ObjectEstimate301,
                EstimateFormVariant::SummaryEstimate301,
            ], true)
            || in_array($estimateType, [
                EstimateType::Act,
                EstimateType::SummaryCertificate,
                EstimateType::ObjectEstimate,
                EstimateType::SummaryEstimate,
            ], true);

        $isBareGrandLabel = preg_match('/^\s*всего\s*[:.]?\s*(?:\([^)]*\))?\s*$/iu', $lower) === 1;
        $isContextualFinalTotal = ($isFinalFormContext || $isBareGrandLabel)
            && preg_match('/^\s*(?:всего|итого\s+(?:к\s+оплате|по\s+форме|по\s+документу|по\s+акту|за\s+(?:отчетный\s+)?период))\b/iu', $lower) === 1
            && preg_match('/(?:проч|дополн|справоч|возврат|часов|трудозатрат|чел\.?-?ч|раздел|подраздел|глав)/iu', $lower) !== 1;

        return [
            'total_kind' => $isContextualFinalTotal ? TotalKind::GrandTotal : TotalKind::Other,
            'is_section_subtotal' => false,
            'rate' => $isContextualFinalTotal ? null : $extractedRate,
        ];
    }

    /**
     * Classifies a sub-row resource into a canonical `ResourceType` using `estimate_resource_types` DB dictionary.
     */
    public function classifyResourceType(string $name, string $code = '', string $unit = ''): ResourceType
    {
        $haystack = mb_strtolower(trim($name.' '.$code.' '.$unit), 'UTF-8');

        if ($this->matchesPatternGroup($haystack, 'equipment_row')) {
            return ResourceType::Equipment;
        }

        $codeTrim = trim($code);
        if (str_starts_with($codeTrim, '1-100-') || str_starts_with($codeTrim, '4-100-')) {
            return ResourceType::Labor;
        }
        if (str_starts_with($codeTrim, '91.')) {
            return ResourceType::Machine;
        }
        if (preg_match('/^(?:ТЦ_|ФССЦ|ФСБЦ|0[1-9]\.|1[0-9]\.|2[0-9]\.)/u', $codeTrim) === 1) {
            return ResourceType::Material;
        }

        $bestType = null;
        $bestLength = -1;
        foreach ($this->resourceTypes() as $canonicalKey => $aliases) {
            foreach ($aliases as $alias) {
                $needle = mb_strtolower(trim($alias), 'UTF-8');
                if ($needle === '') {
                    continue;
                }
                $matched = mb_strlen($needle, 'UTF-8') <= 3
                    ? preg_match('/(?:^|[\s,.;:(\[])'.preg_quote($needle, '/').'(?:$|[\s,.;:)\]])/iu', $haystack) === 1
                    : str_contains($haystack, $needle);
                if ($matched && mb_strlen($needle, 'UTF-8') > $bestLength) {
                    $bestLength = mb_strlen($needle, 'UTF-8');
                    $bestType = $canonicalKey;
                }
            }
        }

        return match ($bestType) {
            'equipment' => ResourceType::Equipment,
            'labor' => ResourceType::Labor,
            'machine' => ResourceType::Machine,
            'material' => ResourceType::Material,
            'overhead' => ResourceType::Overhead,
            default => ResourceType::Other,
        };
    }

    /**
     * @param  array<int, array<int, string>>  $sheetRawNumerics
     * @return array{rows: list<array{excel_row: int, cells: list<string>}>, row_limit_exceeded: bool}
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

        foreach ($sheet->getRowIterator() as $rowIndex => $row) {
            $iterated++;
            if ($deadlineAt !== null && ($iterated % self::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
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

            if (self::isEmpty($cells)) {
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
            ];
        }

        return ['rows' => $rows, 'row_limit_exceeded' => $limitExceeded];
    }

    /**
     * @param  list<array{name: string, sheet_number?: int, rows: list<array{excel_row: int, cells: list<string>}>, row_limit_exceeded: bool}>  $rawSheets
     * @param  list<string>  $filteredServiceSheets
     * @param  list<string>  $hiddenStructuredSheets
     * @return array<string, mixed>
     */
    private function parseWorkbookSheets(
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
                'is_estimate_like' => $this->isEstimateLikeSheet($rows, $inspector),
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

            $parsedSheet = $this->parseSingleSheet(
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

        if ($grid === null && $sheetResults === []) {
            return [
                'grid' => null,
                'requires_header_fallback' => true,
                'header_sample_rows' => $headerSampleRows,
                'sections' => [],
                'subsections' => [],
                'items' => [],
                'totals' => [],
                'anomalous_ranges' => [],
                'sheets' => [],
                'candidate_sheets' => $candidateSheets,
                'filtered_service_sheets' => $filteredServiceSheets,
                'hidden_structured_sheets' => $hiddenStructuredSheets,
                'preserved_smeta_ru_fallback' => $preservedSmetaRuFallback,
                'column10_inspections' => $column10Inspections,
                'unparsed_rows' => 0,
                'unparsed_row_indexes' => [],
                'total_candidate_rows' => 0,
                'error_rate' => '0.000000',
                'row_limit_exceeded' => $anyRowLimitExceeded,
            ];
        }

        $problemRows = $totalUnparsedRows + count($allAnomalousRanges);
        $errorRate = $totalCandidateRows > 0
            ? bcdiv((string) $problemRows, (string) $totalCandidateRows, 6)
            : '0.000000';

        return [
            'grid' => $grid,
            'requires_header_fallback' => false,
            'header_sample_rows' => [],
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

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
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
    private function parseSingleSheet(
        string $sheetName,
        int $sheetNumber,
        array $rows,
        ?ColumnMapperSheet $mappedSheet,
        bool $rowLimitExceeded,
        ?float $deadlineAt,
    ): ?array {
        $inspector = $this->column10Inspector ?? new Column10SwapInspector($this->dictionaries);
        $inspection = null;
        $mdsCols6And7Swapped = false;
        $sheetGrid = null;
        $formVariant = $mappedSheet?->form_variant;
        $calcMethod = $mappedSheet?->calc_method;
        $estimateType = $mappedSheet !== null ? ($mappedSheet->estimate_type ?? EstimateType::LocalEstimate) : EstimateType::LocalEstimate;
        $unitScaleRub = $mappedSheet !== null ? $mappedSheet->unit_scale_rub : 1;
        $passportCells = $mappedSheet !== null ? $mappedSheet->passportMap() : [];
        $columns = null;
        $dataStartPosition = 0;
        $totalsZeroRow = $mappedSheet?->totals_row_start;
        $dataEndZeroRow = $mappedSheet?->data_row_end;
        $headerSignatures = [];
        $headerPositionalSignatures = [];
        /** @var array{cells_by_col: array<int, array<string, true>>, roles_by_col: array<int, array<string, true>>, max_col: ?int} $headerBaseline */
        $headerBaseline = ['cells_by_col' => [], 'roles_by_col' => [], 'max_col' => null];
        /** @var array{start: int, width: int}|null $initialNumbering */
        $initialNumbering = null;

        if ($mappedSheet !== null) {
            // Path 1: ColumnMapperOutput v2 guided parsing
            $headerRows = $this->collectHeaderRowsForMappedSheet($rows, $mappedSheet);
            $mergedHeaders = Column10SwapInspector::flattenMergedHeaders($headerRows);
            $headerSignatures = $this->buildHeaderRepeatSignatures($headerRows);
            $headerPositionalSignatures = $this->buildHeaderPositionalSignatures($headerRows);

            $dataStartPosition = $this->findDataStartPosition($rows, $mappedSheet);
            $initialNumbering = $this->findInitialNumbering($rows, $dataStartPosition);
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
            $sheetGrid = $this->gridCodeForVariant($formVariant);
            $headerBaseline = $this->buildInitialHeaderBaseline($headerRows, $columns, $formVariant);
        } else {
            // Path 2: Standalone auto-detection (no LLM column_mapper)
            $detected = $this->detectStandaloneGrid($rows, $inspector);
            if ($detected === null) {
                return null;
            }

            $sheetGrid = $detected['grid'];
            $formVariant = $detected['form_variant'];
            $calcMethod = $detected['calc_method'];
            $columns = $detected['columns'];
            $inspection = $detected['inspection'];
            $mdsCols6And7Swapped = $detected['mds_swapped'];
            $dataStartPosition = $detected['data_start_position'];
            $headerSignatures = $detected['header_signatures'];
            $headerPositionalSignatures = $detected['header_positional_signatures'];
            $headerBaseline = $this->buildInitialHeaderBaseline($detected['header_rows'], $columns, $formVariant);
            $initialNumbering = $detected['initial_numbering'];
        }

        $sections = [];
        $subsections = [];
        $items = [];
        $totals = [];
        $anomalousRanges = [];
        $unparsedRowIndexes = [];
        $rowDiagnostics = [];
        /** @var list<int> $layoutShiftRows */
        $layoutShiftRows = [];
        $currentSection = null;
        $currentSubsection = null;
        $currentItem = null;
        $currentChapterNumber = null;
        $sourceRowStart = null;
        $sourceRowEnd = null;
        $processedDataRows = 0;
        $unparsedRows = 0;

        for ($i = $dataStartPosition; $i < count($rows); $i++) {
            $processedDataRows++;
            if ($deadlineAt !== null && ($processedDataRows % self::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
                throw OperationBudgetExceeded::forOperation(operation: 'разбора строк сметы', availableSeconds: 0, requiredSeconds: 1);
            }

            $row = $rows[$i] ?? throw new \LogicException("Missing data row at index {$i}.");
            $excelRow = $row['excel_row'];
            $zeroRow = $excelRow - 1;
            $cells = $row['cells'];

            // Signal A: Column numbering row mid-sheet (identical page-break repeat vs shifted/width-changed layout)
            $numberingSpan = self::numberingSpan($cells);
            if ($numberingSpan !== null) {
                $numberingMatches = $initialNumbering !== null
                    ? ($numberingSpan['width'] === $initialNumbering['width'] && $numberingSpan['start'] === $initialNumbering['start'])
                    : $this->isNumberingSpanAlignedWithSheet(
                        start: $numberingSpan['start'],
                        width: $numberingSpan['width'],
                        sheetGrid: $sheetGrid,
                        formVariant: $formVariant,
                        columns: $columns,
                        initialHeaderMaxCol: $headerBaseline['max_col'],
                    );

                if (! $numberingMatches) {
                    $layoutShiftRows[] = $excelRow;
                    $rowDiagnostics[] = [
                        'sheet' => $sheetName,
                        'excel_row' => $excelRow,
                        'source_location' => "sheet:{$sheetNumber}:row:{$excelRow}",
                        'reason' => 'mid_sheet_layout_shift',
                        'kind' => 'shifted_numbering_row',
                    ];
                }

                continue;
            }

            // Signal A': нумерация граф с объединёнными ячейками. excel_prepare размножает значение
            // merge-якоря («1 2 3 3 3 4 …»), numberingSpan её не узнаёт, и строка с «1» в графе
            // номера становилась фиктивной позицией. Если исходная нумерация была без
            // объединений, физическая раскладка граф изменилась — это сдвиг макета.
            if (self::mergedNumberingSpan($cells) !== null) {
                if ($initialNumbering !== null) {
                    $layoutShiftRows[] = $excelRow;
                    $rowDiagnostics[] = [
                        'sheet' => $sheetName,
                        'excel_row' => $excelRow,
                        'source_location' => "sheet:{$sheetNumber}:row:{$excelRow}",
                        'reason' => 'mid_sheet_layout_shift',
                        'kind' => 'shifted_numbering_row',
                    ];
                }

                continue;
            }

            // Signal B: Repeated header row mid-sheet (identical columns vs horizontally shifted columns)
            if ($this->isRepeatedHeaderRow($cells, $headerSignatures)) {
                $positionalSig = $this->rowPositionalSignature($cells);
                if ($positionalSig === '' || ! isset($headerPositionalSignatures[$positionalSig])) {
                    $layoutShiftRows[] = $excelRow;
                    $rowDiagnostics[] = [
                        'sheet' => $sheetName,
                        'excel_row' => $excelRow,
                        'source_location' => "sheet:{$sheetNumber}:row:{$excelRow}",
                        'reason' => 'mid_sheet_layout_shift',
                        'kind' => 'shifted_repeated_header',
                    ];
                }

                continue;
            }

            $inStrictTotalsBlock = $totalsZeroRow !== null && $zeroRow >= $totalsZeroRow;
            $inTotalsBlock = $inStrictTotalsBlock
                || ($dataEndZeroRow !== null && $zeroRow > $dataEndZeroRow);

            // Signal C: Mid-sheet header classification (divergent secondary table vs valid aligned header repeat)
            // Only suppress inside explicit totals_row_start..end so secondary tables after data_row_end are caught.
            $midSheetHeaderState = $this->classifyMidSheetHeaderRow(
                cells: $cells,
                columns: $columns,
                formVariant: $formVariant,
                mdsCols6And7Swapped: $mdsCols6And7Swapped,
                initialHeaderCellsByCol: $headerBaseline['cells_by_col'],
                initialHeaderRolesByCol: $headerBaseline['roles_by_col'],
                inStrictTotalsBlock: $inStrictTotalsBlock,
            );
            if ($midSheetHeaderState === 'divergent') {
                $layoutShiftRows[] = $excelRow;
                $rowDiagnostics[] = [
                    'sheet' => $sheetName,
                    'excel_row' => $excelRow,
                    'source_location' => "sheet:{$sheetNumber}:row:{$excelRow}",
                    'reason' => 'mid_sheet_layout_shift',
                    'kind' => 'divergent_mid_sheet_header',
                ];

                continue;
            }
            if ($midSheetHeaderState === 'aligned') {
                continue;
            }

            $sourceRowStart ??= $excelRow;
            $sourceRowEnd = $excelRow;

            $this->processDataRow(
                sheetName: $sheetName,
                sheetNumber: $sheetNumber,
                excelRow: $excelRow,
                cells: $cells,
                columns: $columns,
                formVariant: $formVariant,
                estimateType: $estimateType,
                rim: $formVariant === EstimateFormVariant::Rim421_12Col || $calcMethod === CalcMethod::ResourceIndex,
                mdsCols6And7Swapped: $mdsCols6And7Swapped,
                inTotalsBlock: $inTotalsBlock,
                currentSection: $currentSection,
                currentSubsection: $currentSubsection,
                currentItem: $currentItem,
                currentChapterNumber: $currentChapterNumber,
                sections: $sections,
                subsections: $subsections,
                items: $items,
                totals: $totals,
                anomalousRanges: $anomalousRanges,
                unparsedRowIndexes: $unparsedRowIndexes,
                rowDiagnostics: $rowDiagnostics,
                unparsedRows: $unparsedRows,
            );
        }

        // К концу листа позиции закрыты даже без явного итога (следующей расценкой
        // или границей раздела). Только теперь отсутствие суммы является ошибкой.
        $alreadyInvalid = array_fill_keys($anomalousRanges, true);
        foreach ($items as $item) {
            if ($item['row_type'] !== 'item' || ! $estimateType->hasCostTotals() || $formVariant === EstimateFormVariant::Vor301 || isset($alreadyInvalid[$item['row']])) {
                continue;
            }
            $reason = $this->missingRequiredOperandsReason($formVariant, $estimateType, $item['quantity'], $item['total_price_base'], $item['total_price_curr']);
            $targets = [$item['total_price_curr']];
            if (isset($item['total_anchor'], $item['total_price_curr'])) {
                $additions = bcadd($item['nr_amount'] ?? '0', $item['sp_amount'] ?? '0', 6);
                $pz = $item['direct_costs_curr'] ?? null;
                if ($pz !== null && ! $this->withinLineTolerance(bcadd($pz, $additions, 6), $item['total_price_curr'], $unitScaleRub)) {
                    $reason ??= 'arithmetic_mismatch';
                }
                // Графа цены единицы может относиться к прямым затратам или ко всей позиции.
                // Не теряем проверку количества, даже если итог вынесен на отдельную строку.
                if (isset($item['nr_amount']) || isset($item['sp_amount'])) {
                    $targets[] = $pz ?? bcsub($item['total_price_curr'], $additions, 6);
                }
            }
            if (array_all($targets, fn (?string $target): bool => $this->isItemArithmeticAnomalous(
                $formVariant, $item['quantity'], $item['unit_price_base'], $item['unit_price_curr'],
                $item['cost_coefficients'], $item['index_value'], $item['total_price_base'], $target, $unitScaleRub,
            ))) {
                $reason ??= 'arithmetic_mismatch';
            }
            if ($reason !== null) {
                $anomalousRanges[] = $item['row'];
                $rowDiagnostics[] = ['sheet' => $sheetName, 'row' => $item['row'], 'source_location' => $item['source_location'], 'reason' => $reason];
            }
        }
        sort($anomalousRanges);
        $totalCandidateRows = count($items) + $unparsedRows;
        $problemRows = $unparsedRows + count($anomalousRanges);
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
            'sections' => $sections,
            'subsections' => $subsections,
            'items' => $items,
            'totals' => $totals,
            'anomalous_ranges' => $anomalousRanges,
            'unparsed_rows' => $unparsedRows,
            'unparsed_row_indexes' => $unparsedRowIndexes,
            'row_diagnostics' => $rowDiagnostics,
            'total_candidate_rows' => $totalCandidateRows,
            'error_rate' => $errorRate,
            'row_limit_exceeded' => $rowLimitExceeded,
            'layout_shift_detected' => $layoutShiftRows !== [],
            'layout_shift_rows' => $layoutShiftRows,
        ];
    }

    /**
     * @param  list<string>  $cells
     * @param  list<array<string, mixed>>  $sections
     * @param  list<array<string, mixed>>  $subsections
     * @param  list<ParsedEstimateItem>  $items
     * @param  list<array<string, mixed>>  $totals
     * @param  list<int>  $anomalousRanges
     * @param  list<int>  $unparsedRowIndexes
     * @param  list<array<string, mixed>>  $rowDiagnostics
     */
    private function processDataRow(
        string $sheetName,
        int $sheetNumber,
        int $excelRow,
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
        EstimateType $estimateType,
        bool $rim,
        bool $mdsCols6And7Swapped,
        bool $inTotalsBlock,
        ?int &$currentSection,
        ?int &$currentSubsection,
        ?int &$currentItem,
        ?int &$currentChapterNumber,
        array &$sections,
        array &$subsections,
        array &$items,
        array &$totals,
        array &$anomalousRanges,
        array &$unparsedRowIndexes,
        array &$rowDiagnostics,
        int &$unparsedRows,
    ): void {
        $anchor = "sheet:{$sheetNumber}:row:{$excelRow}";
        $rawPosNo = $this->cellAt($cells, $columns->position_no);
        $rawCode = $this->cellAt($cells, $columns->code);
        $rawName = $this->cellAt($cells, $columns->name);
        $rawUnit = $this->cellAt($cells, $columns->unit);

        // Classify hierarchical dotted sub-ordinals (1.1, 1.2) BEFORE decimal normalization
        // so resource sub-rows never get misparsed as top-level numeric ordinals.
        $trimmedPosNo = trim($rawPosNo);
        $isSubOrdinal = preg_match('/^\d+(?:\.\d+)+$/', $trimmedPosNo) === 1;
        $ordinal = $isSubOrdinal ? null : self::number($rawPosNo);
        $label = $this->buildRowLabel($cells, $columns, $rawPosNo, $rawCode, $rawName);
        $displayName = $this->resolveDisplayName($rawName, $cells, $columns);

        // Grand-Smeta anomaly: ignore empty/zero-only spacer rows without any text/name/code/pos
        if ($rawPosNo === '' && $rawCode === '' && $displayName === '' && self::isZeroOrBlankRow($cells)) {
            return;
        }

        $ks3RowAmounts = ($estimateType === EstimateType::SummaryCertificate || $formVariant === EstimateFormVariant::Ks3Okud0322001)
            ? [
                'since_start' => self::number($this->cellAt($cells, $columns->ks3_from_start)),
                'since_year_start' => self::number($this->cellAt($cells, $columns->ks3_ytd)),
                'reporting_period' => self::number($this->cellAt($cells, $columns->ks3_period)),
            ]
            : null;

        // В РИМ затраты и итог идут ниже расценки. Сворачиваем их до общих итогов,
        // иначе ПЗ попадает в подитоги сметы, а НР и СП повторно учитываются как ресурсы.
        // Концовка сметы/раздела («Итого прямые затраты по смете») сюда не относится: если
        // последняя позиция не закрыта «Всего по позиции», она бы поглотила итоги сметы.
        if ($rim && $currentItem !== null && $ordinal === null && ! $isSubOrdinal && ! $inTotalsBlock
            && preg_match('/\bпо\s+(?:смете|(?:под)?разделу|главе|акту|объекту)\b/iu', $label) !== 1) {
            $title = trim($rawName !== '' ? $rawName : $label);
            // В выгрузках встречаются и код «НР» с названием вида работ в соседней
            // графе, и шифр норматива с названием «НР ...» в графе наименования.
            if (preg_match('/^(?:НР|СП|ФОТ|ПЗ)$/iuD', $rawCode)) {
                $title = $label;
            }
            $kind = match (true) {
                preg_match('/^(?:всего|итого)\s+по\s+позици[иею]\b/iu', $title) === 1 => 'total',
                preg_match('/^(?:(?:итого|всего)\s+)?(?:прямые\s+затраты|ПЗ)\b/iu', $title) === 1 => 'direct_costs',
                preg_match('/^(?:ФОТ|фонд\s+оплаты\s+труда)\b/iu', $title) === 1 => 'fot',
                preg_match('/^(?:НР|накладные\s+расходы)\b/iu', $title) === 1 => 'nr',
                preg_match('/^(?:СП|сметная\s+прибыль)\b/iu', $title) === 1 => 'sp',
                default => null,
            };
            if ($kind !== null) {
                $base = self::number($this->cellAt($cells, $columns->total_price_base));
                $curr = self::number($this->cellAt($cells, $columns->total_price_curr));
                $item = $items[$currentItem] ?? throw new \LogicException('Missing current estimate item.');
                if ($kind === 'total') {
                    $item['total_anchor'] = $anchor;
                    $item['total_price_curr'] = $curr;
                    $item['total_price_base'] = $base ?? $item['total_price_base'];
                    $item['amount'] = $curr ?? $base;
                    $item['is_deductible'] = $item['is_deductible'] || ($curr !== null && bccomp($curr, '0', 2) < 0);
                } else {
                    $rate = $this->extractPercent($title);
                    $item['cost_elements'][] = ['row' => $excelRow, 'source_location' => $anchor, 'name' => $title, 'amount' => $curr, 'rate' => $rate];
                    if ($kind === 'direct_costs') {
                        $item['direct_costs_base'] = $base;
                        $item['direct_costs_curr'] = $curr;
                    } elseif ($kind === 'fot') {
                        $item['fot_curr'] = $curr;
                    } else {
                        // В процентных строках графы количества задают норматив, коэффициент
                        // и применённую ставку. Сумму берём только из денежной графы.
                        $norm = self::number($this->cellAt($cells, $columns->qty_per_unit)) ?? $rate;
                        $coeff = Column10SwapInspector::parseMultiplier($this->cellAt($cells, $columns->qty_coefficients));
                        $applied = self::number($this->cellAt($cells, $columns->quantity))
                            ?? ($norm !== null && $coeff !== null ? bcmul($norm, $coeff, 6) : $norm);
                        $item[$kind.'_rate_base'] = $norm;
                        $item[$kind.'_coeff'] = $coeff;
                        $item[$kind.'_rate_applied'] = $applied;
                        $item[$kind.'_amount'] = $curr;
                    }
                }
                $items[$currentItem] = $item;
                if ($kind === 'total') {
                    $currentItem = null;
                }

                return;
            }
        }

        // 1. Returnable informational rows (NEVER part of totals or VAT base)
        if ($ordinal === null && $this->matchesPatternGroup($label, 'returnable_row')) {
            $amountInfo = $this->extractTotalAmountInfo($cells, $columns, $formVariant, $estimateType);
            $totals[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'kind' => 'returnable_informational',
                'total_kind' => TotalKind::ReturnableInformational->value,
                'rate' => null,
                'name' => $displayName !== '' ? $displayName : $label,
                'amount' => $amountInfo['amount'],
                'formula_error' => $amountInfo['formula_error'],
                'section_index' => $currentSection,
                'chapter_number' => null,
                'ks3_amounts' => $ks3RowAmounts,
                'is_section_subtotal' => false,
            ];

            return;
        }

        // 2. Summary / Totals rows (explicit totals block OR summary patterns)
        if ($ordinal === null && ! $isSubOrdinal && ($inTotalsBlock || $this->matchesPatternGroup($label, 'summary'))) {
            $currentItem = null;
            $totalTitle = $displayName !== '' ? $displayName : $label;
            $classified = $this->classifyTotalLabel($totalTitle, $inTotalsBlock, $formVariant, $estimateType);
            $amountInfo = $this->extractTotalAmountInfo($cells, $columns, $formVariant, $estimateType);
            // Ignore decorative signature/footer text in totals tail with no amount, no formula error, and no known total keyword
            if ($inTotalsBlock
                && $amountInfo['amount'] === null
                && $amountInfo['formula_error'] === null
                && $classified['total_kind'] === TotalKind::Other
                && ! $this->matchesPatternGroup($label, 'summary')
                && ! $this->matchesPatternGroup($label, 'subtotal')) {
                return;
            }

            $chapterNum = $this->extractTotalChapterNumber($totalTitle, $classified['is_section_subtotal'] ? $currentChapterNumber : null);

            $totals[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'kind' => $classified['is_section_subtotal'] ? 'subtotal' : 'summary',
                'total_kind' => $classified['total_kind']->value,
                'rate' => $classified['rate'],
                'name' => $totalTitle,
                'amount' => $amountInfo['amount'],
                'formula_error' => $amountInfo['formula_error'],
                'section_index' => $currentSection,
                'chapter_number' => $chapterNum,
                'ks3_amounts' => $ks3RowAmounts,
                'is_section_subtotal' => $classified['is_section_subtotal'],
            ];

            return;
        }

        // 3. Subtotals (Итого по разделу / по главе / Итого ...)
        if ($ordinal === null && ! $isSubOrdinal && $this->matchesPatternGroup($label, 'subtotal')) {
            $currentItem = null;
            $totalTitle = $displayName !== '' ? $displayName : $label;
            $classified = $this->classifyTotalLabel($totalTitle, $inTotalsBlock, $formVariant, $estimateType);
            $amountInfo = $this->extractTotalAmountInfo($cells, $columns, $formVariant, $estimateType);
            $chapterNum = $this->extractTotalChapterNumber($totalTitle, $currentChapterNumber);
            $isSectionSubtotal = $classified['is_section_subtotal']
                || str_contains(mb_strtolower($label, 'UTF-8'), 'раздел')
                || str_contains(mb_strtolower($label, 'UTF-8'), 'глав');

            $totals[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'kind' => 'subtotal',
                'total_kind' => $classified['total_kind']->value,
                'rate' => $classified['rate'],
                'name' => $totalTitle,
                'amount' => $amountInfo['amount'],
                'formula_error' => $amountInfo['formula_error'],
                'section_index' => $currentSection,
                'chapter_number' => $chapterNum,
                'ks3_amounts' => $ks3RowAmounts,
                'is_section_subtotal' => $isSectionSubtotal,
            ];

            return;
        }

        // 4. Subsection header
        if ($ordinal === null && ! $isSubOrdinal && $this->matchesPatternGroup($label, 'subsection')) {
            $currentSubsection = count($subsections);
            $currentItem = null;
            $subsections[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'parent_section_index' => $currentSection,
                'name' => $displayName !== '' ? $displayName : $label,
            ];

            return;
        }

        // 5. Section / Chapter header (dictionary-driven, checked BEFORE name continuation)
        if ($ordinal === null && ! $isSubOrdinal && $this->matchesPatternGroup($label, 'section')) {
            $currentSection = count($sections);
            $currentSubsection = null;
            $currentItem = null;
            $sectionName = $displayName !== '' ? $displayName : $label;
            $chapterNum = $this->extractChapterHeaderNumber($sectionName) ?? $this->extractChapterHeaderNumber($label);
            $currentChapterNumber = $chapterNum;
            $sections[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'name' => $sectionName,
                'chapter_number' => $chapterNum,
            ];

            return;
        }

        // 6. Cost element (НР / СП / ФОТ) inside item or as summary total
        if ($ordinal === null && ! $isSubOrdinal && $this->matchesPatternGroup($label, 'cost_element')) {
            $amountInfo = $this->extractTotalAmountInfo($cells, $columns, $formVariant, $estimateType);
            $amount = $amountInfo['amount'];
            if ($currentItem !== null) {
                $element = [
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'code' => $rawCode,
                    'name' => $displayName !== '' ? $displayName : $label,
                    'unit' => $rawUnit,
                    'quantity' => self::number($this->cellAt($cells, $columns->quantity)),
                    'amount' => $amount,
                    'rate' => $this->extractPercent($displayName !== '' ? $displayName : $label),
                ];
                $item = $items[$currentItem] ?? throw new \LogicException("Missing current item at index {$currentItem}.");
                $costElements = $item['cost_elements'];
                $costElements[] = $element;
                $item['cost_elements'] = $costElements;

                $resources = $item['resources'];
                $resources[] = [
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'resource_type' => $this->classifyResourceType($element['name'], $rawCode, $rawUnit)->value,
                    'code' => $rawCode,
                    'name' => $element['name'],
                    'unit' => $rawUnit,
                    'quantity' => $element['quantity'],
                    'price_base' => self::number($this->cellAt($cells, $columns->unit_price_base)),
                    'price_curr' => $amount,
                    'amount' => $amount,
                    'index_code' => $this->cellAt($cells, $columns->index_code),
                    'index_value' => self::number($this->cellAt($cells, $columns->index_value)),
                    'is_deductible' => $amount !== null && bccomp($amount, '0', 2) < 0,
                ];
                $item['resources'] = $resources;
                $items[$currentItem] = $item;
            } else {
                $classified = $this->classifyTotalLabel($displayName !== '' ? $displayName : $label, $inTotalsBlock, $formVariant, $estimateType);
                $totals[] = [
                    'sheet' => $sheetName,
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'kind' => 'summary',
                    'total_kind' => $classified['total_kind']->value,
                    'rate' => $classified['rate'],
                    'name' => $displayName !== '' ? $displayName : $label,
                    'amount' => $amount,
                    'formula_error' => $amountInfo['formula_error'],
                    'section_index' => $currentSection,
                    'chapter_number' => null,
                    'ks3_amounts' => $ks3RowAmounts,
                    'is_section_subtotal' => false,
                ];
            }

            return;
        }

        // 7. KS-3 summary_row MUST run BEFORE generic child-resource fallback so unnumbered named KS-3 rows
        // are never collapsed into parent + resource; reporting_period is required exclusively.
        if ($estimateType === EstimateType::SummaryCertificate || $formVariant === EstimateFormVariant::Ks3Okud0322001) {
            $fromStart = self::number($this->cellAt($cells, $columns->ks3_from_start));
            $ytd = self::number($this->cellAt($cells, $columns->ks3_ytd));
            $period = self::number($this->cellAt($cells, $columns->ks3_period));
            $hasKs3FormulaError = $this->hasFormulaErrorInMappedColumns($cells, $columns);
            if ($displayName !== '' && ($fromStart !== null || $ytd !== null || $period !== null || $hasKs3FormulaError)) {
                if ($hasKs3FormulaError || $period === null) {
                    $anomalousRanges[] = $excelRow;
                    $rowDiagnostics[] = [
                        'sheet' => $sheetName,
                        'row' => $excelRow,
                        'source_location' => $anchor,
                        'reason' => $hasKs3FormulaError ? 'formula_error_in_ks3_row' : 'missing_ks3_reporting_period',
                    ];
                }
                $items[] = [
                    'sheet' => $sheetName,
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'row_type' => 'summary_row',
                    'section_index' => $currentSection,
                    'subsection_index' => $currentSubsection,
                    'num' => $rawPosNo,
                    'code' => $rawCode,
                    'name' => $displayName,
                    'unit' => $rawUnit,
                    'quantity' => null,
                    'unit_price' => null,
                    'unit_price_base' => null,
                    'unit_price_curr' => null,
                    'total_price_base' => null,
                    'total_price_curr' => $period,
                    'amount' => $period,
                    'index_code' => '',
                    'index_value' => null,
                    'cost_coefficients' => null,
                    'labor_hours' => null,
                    'is_deductible' => false,
                    'vor_formula' => null,
                    'vor_project_link' => null,
                    'ks3_amounts' => [
                        'since_start' => $fromStart,
                        'since_year_start' => $ytd,
                        'reporting_period' => $period,
                    ],
                    'resources' => [],
                    'cost_elements' => [],
                ];
                $currentItem = array_key_last($items);

                return;
            }
        }

        // 8. Resource / Equipment / Deductible sub-row under current item (never swallows top-level integer ordinals!)
        // «N.k» — ресурс только под позицией N. В ВОР и коммерческих сметах «1.1, 1.2, 1.3» —
        // иерархическая нумерация самих позиций: без проверки префикса все позиции после
        // первой уходили в resources[] позиции 1.1. Позиция без номера сохраняет прежнее поведение.
        $parentNum = $currentItem !== null ? trim((string) ($items[$currentItem]['num'] ?? '')) : '';
        $isChildOrdinal = $isSubOrdinal
            && ! in_array($estimateType, [EstimateType::BillOfQuantities, EstimateType::DefectList], true)
            && $formVariant !== EstimateFormVariant::Vor301
            && ($parentNum === '' || str_starts_with($trimmedPosNo, $parentNum.'.'));
        $isResourceSubRow = $currentItem !== null
            && $ordinal === null
            && (
                ($isChildOrdinal && ! preg_match('/^(?:ГЭСН|ФЕР|ТЕР)/iu', $rawCode))
                || (trim($rawPosNo) === '' && (
                    $this->matchesPatternGroup($label, 'resource')
                    || $this->matchesPatternGroup($label, 'equipment_row')
                    || $this->matchesPatternGroup($label, 'deductible_row')
                    || ($rawCode !== '' && $displayName !== '')
                    || ($displayName !== '' && $this->hasAnyNumericData($cells, $columns))
                ))
            );

        if ($isResourceSubRow) {
            $resQty = $this->parseQuantityCell($cells, $columns, $formVariant, $rawUnit);
            $resUnitBase = self::number($this->cellAt($cells, $columns->unit_price_base));
            $resUnitCurr = self::number($this->cellAt($cells, $columns->unit_price_curr));
            $resTotalCurr = self::number($this->cellAt($cells, $columns->total_price_curr));
            $resTotalBase = self::number($this->cellAt($cells, $columns->total_price_base));
            $hasMappedTotalCol = $columns->total_price_curr !== null || $columns->total_price_base !== null;
            $resFormulaErr = $this->hasFormulaErrorInMappedColumns($cells, $columns);
            if ($resFormulaErr) {
                $anomalousRanges[] = $excelRow;
                $rowDiagnostics[] = [
                    'sheet' => $sheetName,
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'reason' => 'formula_error_in_resource',
                ];
            }
            $resAmount = $resFormulaErr
                ? null
                : ($resTotalCurr ?? $resTotalBase ?? ($hasMappedTotalCol ? null : self::lastNumber($cells)));
            $isDeductible = $this->matchesPatternGroup($label, 'deductible_row')
                || ($resQty['quantity'] !== null && bccomp($resQty['quantity'], '0', 6) < 0)
                || ($resAmount !== null && bccomp($resAmount, '0', 2) < 0);

            $item = $items[$currentItem] ?? throw new \LogicException("Missing current item at index {$currentItem}.");
            $resources = $item['resources'];
            $resources[] = [
                'row' => $excelRow,
                'source_location' => $anchor,
                'resource_type' => $this->classifyResourceType($displayName, $rawCode, $resQty['unit'] ?? '')->value,
                'code' => $rawCode,
                'name' => $displayName,
                'unit' => $resQty['unit'] ?? '',
                'quantity' => $resQty['quantity'],
                'price_base' => $resUnitBase,
                'price_curr' => $resUnitCurr ?? $resTotalCurr,
                'amount' => $resAmount,
                'index_code' => $this->cellAt($cells, $columns->index_code),
                'index_value' => self::number($this->cellAt($cells, $columns->index_value)),
                'is_deductible' => $isDeductible,
            ];
            $item['resources'] = $resources;
            $items[$currentItem] = $item;

            return;
        }

        // 9. Multi-line wrapped position name continuation (text ONLY in name column, all numbers/codes empty)
        if ($currentItem !== null
            && $rawPosNo === ''
            && $rawCode === ''
            && $rawUnit === ''
            && $rawName !== ''
            && ! $this->hasAnyNumericData($cells, $columns)
            && ! $this->hasFormulaErrorInMappedColumns($cells, $columns)) {
            $item = $items[$currentItem] ?? throw new \LogicException("Missing current item at index {$currentItem}.");
            $item['name'] = trim($item['name'].' '.$rawName);
            $items[$currentItem] = $item;

            return;
        }

        // 10. ВОР item (no price columns)
        if ($estimateType === EstimateType::BillOfQuantities || $formVariant === EstimateFormVariant::Vor301 || $estimateType === EstimateType::DefectList) {
            $qtyParsed = $this->parseQuantityCell($cells, $columns, $formVariant, $rawUnit);
            $hasVorFormulaError = $this->hasFormulaErrorInMappedColumns($cells, $columns);
            if ($displayName !== '' && ($ordinal !== null || $isSubOrdinal || $qtyParsed['quantity'] !== null || $hasVorFormulaError)) {
                if ($hasVorFormulaError || $qtyParsed['quantity'] === null) {
                    $anomalousRanges[] = $excelRow;
                    $rowDiagnostics[] = [
                        'sheet' => $sheetName,
                        'row' => $excelRow,
                        'source_location' => $anchor,
                        'reason' => $hasVorFormulaError ? 'formula_error_in_vor_row' : 'missing_required_quantity',
                    ];
                }
                $items[] = [
                    'sheet' => $sheetName,
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'row_type' => 'item',
                    'section_index' => $currentSection,
                    'subsection_index' => $currentSubsection,
                    'num' => $rawPosNo,
                    'code' => $rawCode,
                    'name' => $displayName,
                    'unit' => $qtyParsed['unit'] ?? '',
                    'quantity' => $qtyParsed['quantity'],
                    'unit_price' => null,
                    'unit_price_base' => null,
                    'unit_price_curr' => null,
                    'total_price_base' => null,
                    'total_price_curr' => null,
                    'amount' => null,
                    'index_code' => '',
                    'index_value' => null,
                    'cost_coefficients' => null,
                    'labor_hours' => null,
                    'is_deductible' => $qtyParsed['quantity'] !== null && bccomp($qtyParsed['quantity'], '0', 6) < 0,
                    'vor_formula' => $this->nullableNonEmpty($this->cellAt($cells, $columns->qty_formula)),
                    'vor_project_link' => $this->nullableNonEmpty($this->cellAt($cells, $columns->vor_project_link)),
                    'ks3_amounts' => null,
                    'resources' => [],
                    'cost_elements' => [],
                ];
                $currentItem = array_key_last($items);

                return;
            }
        }

        // 11. Standard item row (12-col BIM, 12-col RIM, 11-col МДС 81-35, 10-col Resource, КС-2, commercial)
        $hasCellFormulaError = $this->hasFormulaErrorInMappedColumns($cells, $columns);
        $hasUnparseableNumericCell = $this->hasUnparseableTextInNumericColumns($cells, $columns, $formVariant);

        if ($ordinal !== null || $isSubOrdinal || ($rawCode !== '' && $displayName !== '') || ($displayName !== '' && $this->hasAnyNumericData($cells, $columns))) {
            $qtyParsed = $this->parseQuantityCell($cells, $columns, $formVariant, $rawUnit);
            $quantity = $qtyParsed['quantity'];
            $unit = $qtyParsed['unit'] ?? '';

            $unitPriceBase = self::number($this->cellAt($cells, $columns->unit_price_base));
            $unitPriceCurr = self::number($this->cellAt($cells, $columns->unit_price_curr));
            $totalPriceBase = self::number($this->cellAt($cells, $columns->total_price_base));
            $totalPriceCurr = self::number($this->cellAt($cells, $columns->total_price_curr));

            $rawCostCoeff = $this->cellAt($cells, $columns->cost_coefficients);
            $costCoeff = Column10SwapInspector::parseMultiplier($rawCostCoeff);
            $invalidCostCoeff = ! self::isBlankOrDash($rawCostCoeff) && $costCoeff === null;

            $rawQtyCoeff = $this->cellAt($cells, $columns->qty_coefficients);
            $qtyCoeff = Column10SwapInspector::parseMultiplier($rawQtyCoeff);
            $invalidQtyCoeff = ! self::isBlankOrDash($rawQtyCoeff) && $qtyCoeff === null;

            $rawIndex = $this->cellAt($cells, $columns->index_value);
            $indexValue = self::number($rawIndex);
            $indexCode = $this->cellAt($cells, $columns->index_code);
            if ($indexCode === '' && $indexValue === null && $rawIndex !== '' && ! self::isFormulaError($rawIndex)) {
                $indexCode = $rawIndex;
            }

            $rawLabor = $this->cellAt($cells, $columns->labor_hours);
            $laborHours = null;
            if ($rawLabor !== '') {
                $splitLabor = Column10SwapInspector::splitTwoStoryCell($rawLabor);
                $laborHours = $splitLabor['bottom'] ?? $splitLabor['top'];
            }

            $mdsBreakdown = null;
            if ($formVariant === EstimateFormVariant::Mds8135_11Col) {
                $offset = $columns->position_no ?? 0;
                $col6 = $this->cellAt($cells, $offset + 5);
                $col7 = $this->cellAt($cells, $offset + 6);
                $col10 = $this->cellAt($cells, $offset + 9);
                $emUnit = Column10SwapInspector::splitTwoStoryCell($mdsCols6And7Swapped ? $col7 : $col6);
                $emTotal = Column10SwapInspector::splitTwoStoryCell($col10);
                $mdsBreakdown = [
                    'unit_labor' => self::number($mdsCols6And7Swapped ? $col6 : $col7),
                    'unit_machines' => $emUnit['top'],
                    'unit_machinist_salary' => $emUnit['bottom'],
                    'total_labor' => self::number($this->cellAt($cells, $offset + 8)),
                    'total_machines' => $emTotal['top'],
                    'total_machinist_salary' => $emTotal['bottom'],
                ];
            }

            // «Замена» в имени позиции — вид работ («Замена оконных блоков»), а не вычет:
            // для позиций учитываем только явные маркеры исключения и отрицательные значения.
            $isDeductible = $this->matchesPatternGroup((string) preg_replace('/\bзамена\b/iu', ' ', $label), 'deductible_row')
                || ($quantity !== null && bccomp($quantity, '0', 6) < 0)
                || ($totalPriceCurr !== null && bccomp($totalPriceCurr, '0', 2) < 0)
                || ($totalPriceBase !== null && bccomp($totalPriceBase, '0', 2) < 0);

            if ($hasCellFormulaError || $hasUnparseableNumericCell || $invalidCostCoeff || $invalidQtyCoeff) {
                $anomalousRanges[] = $excelRow;
                $rowDiagnostics[] = [
                    'sheet' => $sheetName,
                    'row' => $excelRow,
                    'source_location' => $anchor,
                    'reason' => match (true) {
                        $hasCellFormulaError => 'formula_error',
                        $invalidCostCoeff || $invalidQtyCoeff => 'invalid_multiplier',
                        default => 'unparseable_numeric',
                    },
                ];
            }

            $items[] = [
                'sheet' => $sheetName,
                'row' => $excelRow,
                'source_location' => $anchor,
                'row_type' => 'item',
                'section_index' => $currentSection,
                'subsection_index' => $currentSubsection,
                'num' => $rawPosNo,
                'estimate_position_no' => $this->nullableNonEmpty($this->cellAt($cells, $columns->estimate_position_no)),
                'code' => $rawCode,
                'name' => $displayName,
                'unit' => $unit,
                'quantity' => $quantity,
                'unit_price' => $unitPriceCurr ?? $unitPriceBase,
                'unit_price_base' => $unitPriceBase,
                'unit_price_curr' => $unitPriceCurr,
                'total_price_base' => $totalPriceBase,
                'total_price_curr' => $totalPriceCurr,
                'amount' => $totalPriceCurr ?? $totalPriceBase,
                'index_code' => $indexCode,
                'index_value' => $indexValue,
                'cost_coefficients' => $costCoeff,
                'cost_coefficients_raw' => $rawCostCoeff !== '' ? $rawCostCoeff : null,
                'labor_hours' => $laborHours,
                'is_deductible' => $isDeductible,
                'vor_formula' => $this->nullableNonEmpty($this->cellAt($cells, $columns->qty_formula)),
                'vor_project_link' => $this->nullableNonEmpty($this->cellAt($cells, $columns->vor_project_link)),
                'ks3_amounts' => null,
                'mds_breakdown' => $mdsBreakdown,
                'resources' => [],
                'cost_elements' => [],
            ];
            $currentItem = array_key_last($items);

            return;
        }

        // 12. Unclassified / ambiguous data row inside active data region
        if (! $inTotalsBlock) {
            $unparsedRows++;
            $unparsedRowIndexes[] = $excelRow;
        }
    }

    /**
     * Strict BCMath item arithmetic check per form variant (zero floats!).
     *
     * @param  numeric-string|null  $quantity
     * @param  numeric-string|null  $unitPriceBase
     * @param  numeric-string|null  $unitPriceCurr
     * @param  numeric-string|null  $costCoeff
     * @param  numeric-string|null  $indexValue
     * @param  numeric-string|null  $totalPriceBase
     * @param  numeric-string|null  $totalPriceCurr
     */
    private function isItemArithmeticAnomalous(
        ?EstimateFormVariant $formVariant,
        ?string $quantity,
        ?string $unitPriceBase,
        ?string $unitPriceCurr,
        ?string $costCoeff,
        ?string $indexValue,
        ?string $totalPriceBase,
        ?string $totalPriceCurr,
        int $unitScaleRub = 1,
    ): bool {
        $coeff = $costCoeff ?? '1';

        if ($formVariant === EstimateFormVariant::Bim421_12Col) {
            if ($quantity !== null && $unitPriceBase !== null && $totalPriceBase !== null) {
                $expectedBase = bcmul(bcmul($quantity, $unitPriceBase, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedBase, $totalPriceBase, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceBase))) {
                    return true;
                }
            }
            if ($totalPriceBase !== null && $indexValue !== null && $totalPriceCurr !== null) {
                $expectedCurr = bcmul($totalPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedCurr, $totalPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($unitPriceBase !== null && $indexValue !== null && $unitPriceCurr !== null) {
                $expectedUnitCurr = bcmul($unitPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedUnitCurr, $unitPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
                $expectedTotalCurr = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedTotalCurr, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                    return true;
                }
            }

            return false;
        }

        if ($formVariant === EstimateFormVariant::Rim421_12Col) {
            if ($unitPriceBase !== null && $indexValue !== null && $unitPriceCurr !== null) {
                $expectedUnitCurr = bcmul($unitPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedUnitCurr, $unitPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
                $expectedTotalCurr = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedTotalCurr, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                    return true;
                }
            }

            return false;
        }

        // 11-col MDS, 10-col Resource, KS-2, commercial: check whichever (unit, total) pair is present
        if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
            $expected = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
            if (! $this->withinLineTolerance($expected, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                return true;
            }
        }
        if ($quantity !== null && $unitPriceBase !== null && $totalPriceBase !== null) {
            $expected = bcmul(bcmul($quantity, $unitPriceBase, 6), $coeff, 6);
            if (! $this->withinLineTolerance($expected, $totalPriceBase, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceBase))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     * @param  numeric-string|null  $roundingSlack
     */
    private function withinLineTolerance(string $expected, string $actual, int $unitScaleRub = 1, ?string $roundingSlack = null): bool
    {
        $scale = $unitScaleRub > 1 ? 6 : 4;
        $diff = bcsub($expected, $actual, $scale);
        if (bccomp($diff, '0', $scale) < 0) {
            $diff = bcsub('0', $diff, $scale);
        }

        $absExpected = bccomp($expected, '0', $scale) < 0 ? bcsub('0', $expected, $scale) : $expected;
        $relative = bcmul($absExpected, self::DEFAULT_LINE_TOLERANCE_RATIO, $scale);
        $absFloor = $unitScaleRub > 1
            ? bcdiv(self::DEFAULT_LINE_TOLERANCE_RUB, (string) $unitScaleRub, $scale)
            : self::DEFAULT_LINE_TOLERANCE_RUB;
        $tolerance = bccomp($relative, $absFloor, $scale) > 0
            ? $relative
            : $absFloor;
        if ($roundingSlack !== null && bccomp($roundingSlack, $tolerance, $scale) > 0) {
            $tolerance = $roundingSlack;
        }

        return bccomp($diff, $tolerance, $scale) <= 0;
    }

    /**
     * Погрешность итога от округления напечатанной цены за единицу.
     *
     * Цена в смете показана с округлением (обычно до копеек), а итог посчитан от точной:
     * 1500 × 0,37 (точно 0,3705) даёт расхождение 0,75 ₽ при допуске 0,1 % = 0,555 ₽.
     * Допускаем |кол-во × коэффициент| × половину последнего разряда цены.
     *
     * @param  numeric-string  $quantity
     * @param  numeric-string  $coeff
     * @param  numeric-string  $unitPrice
     * @return numeric-string
     */
    private function priceRoundingSlack(string $quantity, string $coeff, string $unitPrice): string
    {
        $fraction = explode('.', $unitPrice, 2)[1] ?? '';
        // Не грубее копейки: целая цена после нормализации («370.00» → «370») не должна
        // раздувать допуск до половины рубля на единицу количества.
        $digits = max(2, min(6, strlen(rtrim($fraction, '0'))));
        $halfUnit = bcdiv('0.5', bcpow('10', (string) $digits, 0), 7);
        $magnitude = bcmul($quantity, $coeff, 6);
        if (bccomp($magnitude, '0', 6) < 0) {
            $magnitude = bcsub('0', $magnitude, 6);
        }

        return bcmul($magnitude, $halfUnit, 6);
    }

    /**
     * @param  numeric-string|null  $quantity
     * @param  numeric-string|null  $totalPriceBase
     * @param  numeric-string|null  $totalPriceCurr
     */
    private function missingRequiredOperandsReason(
        ?EstimateFormVariant $formVariant,
        EstimateType $estimateType,
        ?string $quantity,
        ?string $totalPriceBase,
        ?string $totalPriceCurr,
    ): ?string {
        if (! $estimateType->hasCostTotals()) {
            return $quantity === null ? 'missing_required_quantity' : null;
        }

        if ($estimateType === EstimateType::SummaryCertificate || $formVariant === EstimateFormVariant::Ks3Okud0322001) {
            return null;
        }

        if (in_array($estimateType, [EstimateType::ObjectEstimate, EstimateType::SummaryEstimate], true)
            || in_array($formVariant, [EstimateFormVariant::ObjectEstimate301, EstimateFormVariant::SummaryEstimate301], true)) {
            return ($totalPriceCurr === null && $totalPriceBase === null) ? 'missing_required_line_total' : null;
        }

        if ($quantity === null) {
            return 'missing_required_quantity';
        }

        if (in_array($formVariant, [EstimateFormVariant::Rim421_12Col, EstimateFormVariant::Resource421_10Col, EstimateFormVariant::Ks2Okud0322005], true)) {
            return $totalPriceCurr === null ? 'missing_required_line_total' : null;
        }

        return ($totalPriceCurr === null && $totalPriceBase === null) ? 'missing_required_line_total' : null;
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return array{
     *     grid: string,
     *     form_variant: EstimateFormVariant,
     *     calc_method: CalcMethod,
     *     columns: ColumnMapperColumns,
     *     inspection: ?Column10InspectionResult,
     *     mds_swapped: bool,
     *     data_start_position: int,
     *     header_signatures: array<string, true>,
     *     header_positional_signatures: array<string, true>,
     *     header_rows: list<list<string>>,
     *     initial_numbering: array{start: int, width: int}
     * }|null
     */
    private function detectStandaloneGrid(array $rows, Column10SwapInspector $inspector): ?array
    {
        $limit = min(count($rows), 80);

        for ($i = 0; $i < $limit; $i++) {
            $row = $rows[$i] ?? throw new \LogicException("Missing grid row at index {$i}.");
            $numbering = self::numbering($row['cells']);
            if ($numbering === null) {
                continue;
            }

            [$gridCode, $offset] = $numbering;
            $initialNumbering = [
                'start' => $offset,
                'width' => match ($gridCode) {
                    'order_421_12' => 12,
                    'mds_81_35_11' => 11,
                    default => 10,
                },
            ];
            $headerRows = [];
            for ($h = max(0, $i - 3); $h < $i; $h++) {
                $headerRow = $rows[$h] ?? throw new \LogicException("Missing header row at index {$h}.");
                $headerRows[] = $headerRow['cells'];
            }
            $mergedHeaders = Column10SwapInspector::flattenMergedHeaders($headerRows);
            $headerSignatures = $this->buildHeaderRepeatSignatures($headerRows);
            $headerPositionalSignatures = $this->buildHeaderPositionalSignatures($headerRows);

            $sampleData = [];
            for ($d = $i + 1; $d < count($rows) && count($sampleData) < 40; $d++) {
                $sampleData[] = $rows[$d]['cells'];
            }

            if ($gridCode === 'order_421_12') {
                $inspection = $inspector->inspect12ColumnGrid($mergedHeaders, $sampleData, $offset);
                $variant = $inspection->detectedVariant ?? EstimateFormVariant::Bim421_12Col;
                $method = $inspection->detectedCalcMethod ?? ($variant === EstimateFormVariant::Rim421_12Col ? CalcMethod::ResourceIndex : CalcMethod::BaseIndex);
                if ($variant === EstimateFormVariant::Rim421_12Col) {
                    $columns = ColumnMapperColumns::forRim421_12Col($offset);
                } elseif ($inspection->detectedBimLayout === 'unit_indexed') {
                    $columns = ColumnMapperColumns::forBim421_12ColUnitIndexed($offset);
                } else {
                    $columns = ColumnMapperColumns::forBim421_12Col($offset);
                }

                return [
                    'grid' => $variant === EstimateFormVariant::Rim421_12Col ? 'order_421_12_rim' : 'order_421_12',
                    'form_variant' => $variant,
                    'calc_method' => $method,
                    'columns' => $columns,
                    'inspection' => $inspection,
                    'mds_swapped' => false,
                    'data_start_position' => $i + 1,
                    'header_signatures' => $headerSignatures,
                    'header_positional_signatures' => $headerPositionalSignatures,
                    'header_rows' => $headerRows,
                    'initial_numbering' => $initialNumbering,
                ];
            }

            if ($gridCode === 'mds_81_35_11') {
                $mds = $inspector->inspectMds11ColHeaders($mergedHeaders, $offset);

                return [
                    'grid' => 'mds_81_35_11',
                    'form_variant' => EstimateFormVariant::Mds8135_11Col,
                    'calc_method' => CalcMethod::BaseIndex,
                    'columns' => ColumnMapperColumns::forMds8135_11Col($offset),
                    'inspection' => null,
                    'mds_swapped' => $mds['swapped'],
                    'data_start_position' => $i + 1,
                    'header_signatures' => $headerSignatures,
                    'header_positional_signatures' => $headerPositionalSignatures,
                    'header_rows' => $headerRows,
                    'initial_numbering' => $initialNumbering,
                ];
            }

            return [
                'grid' => 'order_421_resource_10',
                'form_variant' => EstimateFormVariant::Resource421_10Col,
                'calc_method' => CalcMethod::Resource,
                'columns' => ColumnMapperColumns::forResource421_10Col($offset),
                'inspection' => null,
                'mds_swapped' => false,
                'data_start_position' => $i + 1,
                'header_signatures' => $headerSignatures,
                'header_positional_signatures' => $headerPositionalSignatures,
                'header_rows' => $headerRows,
                'initial_numbering' => $initialNumbering,
            ];
        }

        return null;
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return list<list<string>>
     */
    private function collectHeaderRowsForMappedSheet(array $rows, ColumnMapperSheet $sheet): array
    {
        $start = $sheet->header_row_start;
        $end = $sheet->header_row_end;
        $collected = [];

        if ($start !== null || $end !== null) {
            $minZero = $start ?? 0;
            $maxZero = $end ?? $minZero;

            foreach ($rows as $entry) {
                $zero = $entry['excel_row'] - 1;
                if ($zero >= $minZero && $zero <= $maxZero && self::numberingSpan($entry['cells']) === null) {
                    $collected[] = $entry['cells'];
                }
            }
        }

        if ($collected === [] && $sheet->data_row_start !== null) {
            $minZero = max(0, $sheet->data_row_start - 4);
            foreach ($rows as $entry) {
                $zero = $entry['excel_row'] - 1;
                if ($zero >= $minZero && $zero < $sheet->data_row_start && self::numberingSpan($entry['cells']) === null) {
                    $collected[] = $entry['cells'];
                }
            }
        }

        return $collected;
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     */
    private function findDataStartPosition(array $rows, ColumnMapperSheet $sheet): int
    {
        $targetZero = $sheet->data_row_start ?? ($sheet->header_row_end !== null ? $sheet->header_row_end + 1 : 0);

        foreach ($rows as $idx => $entry) {
            if (($entry['excel_row'] - 1) >= $targetZero) {
                return $idx;
            }
        }

        return count($rows);
    }

    private function gridCodeForVariant(?EstimateFormVariant $variant): string
    {
        return match ($variant) {
            EstimateFormVariant::Bim421_12Col => 'order_421_12',
            EstimateFormVariant::Rim421_12Col => 'order_421_12_rim',
            EstimateFormVariant::Mds8135_11Col => 'mds_81_35_11',
            EstimateFormVariant::Resource421_10Col => 'order_421_resource_10',
            null => 'mapped_custom',
            default => $variant->value,
        };
    }

    /**
     * @param  list<string>  $cells
     * @return array{quantity: numeric-string|null, unit: ?string}
     */
    private function parseQuantityCell(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
        string $rawUnit,
    ): array {
        $rawQty = $this->cellAt($cells, $columns->quantity);

        // 11-column МДС 81-35 combined col 4 ("Количество и ед. изм.")
        if (($columns->quantity !== null && $columns->quantity === $columns->unit)
            || ($formVariant === EstimateFormVariant::Mds8135_11Col && $rawUnit !== '' && $rawQty === $rawUnit)) {
            return Column10SwapInspector::splitQuantityAndUnit($rawQty !== '' ? $rawQty : $rawUnit);
        }

        $quantity = self::number($rawQty);
        if ($quantity === null && $rawQty !== '' && ! self::isFormulaError($rawQty)) {
            $split = Column10SwapInspector::splitQuantityAndUnit($rawQty);
            if ($split['quantity'] !== null) {
                return [
                    'quantity' => $split['quantity'],
                    'unit' => $rawUnit !== '' ? $rawUnit : $split['unit'],
                ];
            }
        }

        return [
            'quantity' => $quantity,
            'unit' => $rawUnit !== '' ? $rawUnit : null,
        ];
    }

    /**
     * @param  list<string>  $cells
     * @return array{amount: numeric-string|null, formula_error: ?string}
     */
    private function extractTotalAmountInfo(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant = null,
        ?EstimateType $estimateType = null,
    ): array {
        $isKs3 = $estimateType === EstimateType::SummaryCertificate
            || $formVariant === EstimateFormVariant::Ks3Okud0322001;

        if ($isKs3) {
            if ($columns->ks3_period === null) {
                // KS-3 reporting-period totals require ks3_period exclusively; never fall back to cumulative columns.
                return ['amount' => null, 'formula_error' => null];
            }

            $raw = $this->cellAt($cells, $columns->ks3_period);
            if (self::isFormulaError($raw)) {
                return ['amount' => null, 'formula_error' => trim($raw)];
            }

            return ['amount' => self::number($raw), 'formula_error' => null];
        }

        $mappedCols = array_values(array_filter([
            $columns->total_price_curr,
            $columns->total_price_base,
            $columns->ks3_period,
            $columns->ks3_from_start,
        ], static fn (?int $col): bool => $col !== null));

        if ($mappedCols !== []) {
            foreach ($mappedCols as $col) {
                $raw = $this->cellAt($cells, $col);
                if (self::isFormulaError($raw)) {
                    return ['amount' => null, 'formula_error' => trim($raw)];
                }
            }

            foreach ($mappedCols as $col) {
                $val = self::number($this->cellAt($cells, $col));
                if ($val !== null) {
                    return ['amount' => $val, 'formula_error' => null];
                }
            }

            // NEVER fall back to lastNumber() when total columns are explicitly mapped.
            return ['amount' => null, 'formula_error' => null];
        }

        foreach ($cells as $cell) {
            if (self::isFormulaError($cell)) {
                return ['amount' => null, 'formula_error' => trim($cell)];
            }
        }

        return ['amount' => self::lastNumber($cells), 'formula_error' => null];
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     */
    private function isEstimateLikeSheet(array $rows, Column10SwapInspector $inspector): bool
    {
        if ($this->detectStandaloneGrid($rows, $inspector) !== null) {
            return true;
        }

        $headerLikeRows = 0;
        $numericDataRows = 0;
        $numericTwoColRows = 0;

        foreach (array_slice($rows, 0, 60) as $row) {
            $cells = $row['cells'];
            if ($this->hasEstimateHeaderSignals($cells)) {
                $headerLikeRows++;
            }
            if ($this->isNumericEstimateDataRow($cells)) {
                $numericDataRows++;
                $numericTwoColRows++;
            } elseif ($this->isNumericEstimateDataRow($cells, minNonEmpty: 2)) {
                $numericTwoColRows++;
            }
        }

        return ($headerLikeRows >= 1 && $numericTwoColRows >= 1) || $numericDataRows >= 3;
    }

    /**
     * @param  list<string>  $cells
     */
    private function hasEstimateHeaderSignals(array $cells): bool
    {
        $joined = mb_strtolower(implode(' ', $cells), 'UTF-8');
        $headerSignals = 0;
        foreach (['наименование', 'обоснование', 'шифр', 'ед.', 'единица', 'количество', 'кол-во', 'цена', 'стоимость', 'всего', 'итого', '№'] as $kw) {
            if (str_contains($joined, $kw)) {
                $headerSignals++;
            }
        }

        return $headerSignals >= 2;
    }

    /**
     * @param  list<string>  $cells
     */
    private function isNumericEstimateDataRow(array $cells, int $minNonEmpty = 3): bool
    {
        $nonEmpty = 0;
        $numericCount = 0;
        $hasText = false;
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed === '') {
                continue;
            }
            $nonEmpty++;
            if (self::number($trimmed) !== null) {
                $numericCount++;
            } elseif (! self::isFormulaError($trimmed)) {
                $hasText = true;
            }
        }

        return $nonEmpty >= $minNonEmpty && $numericCount >= 1 && $hasText;
    }

    private function extractChapterHeaderNumber(string $text): ?int
    {
        if (preg_match('/^\s*глава\s+(\d+)\b/iu', trim($text), $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 && $n <= 32_767 ? $n : null;
        }

        return null;
    }

    private function extractTotalChapterNumber(string $text, ?int $fallbackChapterNumber): ?int
    {
        if (preg_match('/\bглав[еы]?\s+(\d+)\b/iu', $text, $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 && $n <= 32_767 ? $n : null;
        }

        return $fallbackChapterNumber;
    }

    private static function isBlankOrDash(string $raw): bool
    {
        $trimmed = trim($raw);

        return $trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–';
    }

    /**
     * @param  list<string>  $cells
     */
    private function buildRowLabel(array $cells, ColumnMapperColumns $columns, string $posNo, string $code, string $name): string
    {
        $parts = array_filter([$posNo, $code, $name], static fn (string $v): bool => $v !== '');
        if ($parts !== []) {
            return implode(' ', $parts);
        }

        $fallback = [];
        foreach (array_slice($cells, 0, 5) as $cell) {
            if ($cell !== '' && self::number($cell) === null) {
                $fallback[] = $cell;
            }
        }

        return implode(' ', $fallback);
    }

    /**
     * @param  list<string>  $cells
     */
    private function resolveDisplayName(string $rawName, array $cells, ColumnMapperColumns $columns): string
    {
        if ($rawName !== '') {
            return $rawName;
        }

        $excludedCols = array_filter([
            $columns->position_no,
            $columns->estimate_position_no,
            $columns->code,
            $columns->unit,
            $columns->qty_per_unit,
            $columns->qty_coefficients,
            $columns->quantity,
            $columns->qty_formula,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->cost_coefficients,
            $columns->index_code,
            $columns->index_value,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->labor_hours,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
            $columns->vor_project_link,
        ], static fn (?int $idx): bool => $idx !== null);

        foreach ($cells as $idx => $cell) {
            if ($cell !== '' && ! in_array($idx, $excludedCols, true) && self::number($cell) === null && ! self::isFormulaError($cell)) {
                return $cell;
            }
        }

        return '';
    }

    /**
     * @param  list<string>  $cells
     */
    private function hasAnyNumericData(array $cells, ColumnMapperColumns $columns): bool
    {
        foreach ([
            $columns->quantity,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ] as $col) {
            if ($col === null) {
                continue;
            }
            $raw = $this->cellAt($cells, $col);
            if ($raw === '') {
                continue;
            }
            if (self::number($raw) !== null) {
                return true;
            }
            if ($col === $columns->quantity && $columns->quantity === $columns->unit) {
                if (Column10SwapInspector::splitQuantityAndUnit($raw)['quantity'] !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $cells
     */
    private function hasFormulaErrorInMappedColumns(array $cells, ColumnMapperColumns $columns): bool
    {
        foreach ([
            $columns->quantity,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->cost_coefficients,
            $columns->index_value,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ] as $col) {
            if ($col !== null && self::isFormulaError($this->cellAt($cells, $col))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects corrupted non-numeric text sitting in strict money/price/total columns.
     *
     * @param  list<string>  $cells
     */
    private function hasUnparseableTextInNumericColumns(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): bool {
        $strictNumericCols = [
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
        ];

        if ($columns->quantity !== null && $columns->quantity !== $columns->unit && $formVariant !== EstimateFormVariant::Mds8135_11Col) {
            $strictNumericCols[] = $columns->quantity;
        }

        foreach ($strictNumericCols as $col) {
            if ($col === null) {
                continue;
            }
            $raw = $this->cellAt($cells, $col);
            if ($raw === '' || $raw === '-' || $raw === '—' || $raw === '–') {
                continue;
            }
            if (self::number($raw) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<list<string>>  $headerRows
     * @return array<string, true>
     */
    private function buildHeaderRepeatSignatures(array $headerRows): array
    {
        $signatures = [];
        foreach ($headerRows as $row) {
            $sig = $this->rowSignature($row);
            if ($sig !== '') {
                $signatures[$sig] = true;
            }
        }

        return $signatures;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, true>  $headerSignatures
     */
    private function isRepeatedHeaderRow(array $cells, array $headerSignatures): bool
    {
        if ($headerSignatures === []) {
            return false;
        }

        $sig = $this->rowSignature($cells);

        return $sig !== '' && isset($headerSignatures[$sig]);
    }

    /**
     * @param  list<string>  $cells
     */
    private function rowSignature(array $cells): string
    {
        $nonEmpty = array_values(array_filter(
            array_map(static fn (string $c): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $c)), 'UTF-8'), $cells),
            static fn (string $c): bool => $c !== '',
        ));

        return count($nonEmpty) >= 3 ? implode('|', $nonEmpty) : '';
    }

    /**
     * @param  list<list<string>>  $headerRows
     * @return array<string, true>
     */
    private function buildHeaderPositionalSignatures(array $headerRows): array
    {
        $signatures = [];
        foreach ($headerRows as $row) {
            $sig = $this->rowPositionalSignature($row);
            if ($sig !== '') {
                $signatures[$sig] = true;
            }
        }

        return $signatures;
    }

    /**
     * Preserves 0-based column indices so horizontally shifted header repeats do not collide.
     *
     * @param  list<string>  $cells
     */
    private function rowPositionalSignature(array $cells): string
    {
        $parts = [];
        foreach ($cells as $idx => $cell) {
            $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $cell)), 'UTF-8');
            if ($normalized !== '') {
                $parts[] = "{$idx}:{$normalized}";
            }
        }

        return count($parts) >= 3 ? implode('|', $parts) : '';
    }

    /**
     * Captures normalized header texts, classified roles per 0-based column, and the rightmost
     * non-empty header column index from initial table header rows (>= 2 non-empty cells).
     *
     * @param  list<list<string>>  $headerRows
     * @return array{
     *     cells_by_col: array<int, array<string, true>>,
     *     roles_by_col: array<int, array<string, true>>,
     *     max_col: ?int
     * }
     */
    private function buildInitialHeaderBaseline(
        array $headerRows,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): array {
        $cellsByCol = [];
        $rolesByCol = [];
        $maxCol = null;

        /** @var list<array<int, string>> $normalizedRows */
        $normalizedRows = [];
        foreach ($headerRows as $row) {
            /** @var array<int, string> $rowNormalized */
            $rowNormalized = [];
            foreach ($row as $idx => $rawCell) {
                $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $rawCell)), 'UTF-8');
                if ($text !== '') {
                    $rowNormalized[$idx] = $text;
                }
            }

            // Skip single-cell title banners above the table header.
            if (count($rowNormalized) < 2) {
                continue;
            }

            $normalizedRows[] = $rowNormalized;
            foreach (array_keys($rowNormalized) as $idx) {
                $maxCol = $maxCol === null ? $idx : max($maxCol, $idx);
            }
        }

        foreach ($normalizedRows as $rowIdx => $rowNormalized) {
            foreach ($rowNormalized as $idx => $text) {
                $cellsByCol[$idx][$text] = true;

                // Horizontally merged parent headers (repeated text across neighbors OR
                // anchor-only parent cell above sub-row leaf headers) should allow exact repeat
                // text without polluting leaf-column role baselines.
                $isMergedHorizontalSpan = ($rowNormalized[$idx - 1] ?? null) === $text
                    || ($rowNormalized[$idx + 1] ?? null) === $text;
                if (
                    $isMergedHorizontalSpan
                    || $this->hasSubHeaderChildBelow($normalizedRows, $rowIdx, $rowNormalized, $idx, $maxCol)
                ) {
                    continue;
                }

                $role = $this->resolveContextualHeaderCellRole($text, $idx, $columns, $formVariant);
                if ($role !== null) {
                    $rolesByCol[$idx][$role] = true;
                }
            }
        }

        return [
            'cells_by_col' => $cellsByCol,
            'roles_by_col' => $rolesByCol,
            'max_col' => $maxCol,
        ];
    }

    /**
     * Checks whether a header cell at ($rowIdx, $colIdx) acts as a parent group header above
     * at least one lower header row — either directly above a non-empty child in $colIdx, or as
     * an anchor-only merged cell whose empty right neighbor(s) have non-empty child cell(s) below.
     *
     * @param  list<array<int, string>>  $normalizedRows
     * @param  array<int, string>  $currentRow
     */
    private function hasSubHeaderChildBelow(
        array $normalizedRows,
        int $rowIdx,
        array $currentRow,
        int $colIdx,
        ?int $maxCol,
    ): bool {
        $rowCount = count($normalizedRows);
        if ($rowIdx >= $rowCount - 1) {
            return false;
        }

        for ($subRowIdx = $rowIdx + 1; $subRowIdx < $rowCount; $subRowIdx++) {
            if (isset($normalizedRows[$subRowIdx][$colIdx])) {
                return true;
            }
        }

        if ($maxCol === null) {
            return false;
        }

        for ($probeCol = $colIdx + 1; $probeCol <= $maxCol; $probeCol++) {
            if (isset($currentRow[$probeCol])) {
                break;
            }

            for ($subRowIdx = $rowIdx + 1; $subRowIdx < $rowCount; $subRowIdx++) {
                if (isset($normalizedRows[$subRowIdx][$probeCol])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return array{start: int, width: int}|null
     */
    private function findInitialNumbering(array $rows, int $dataStartPosition): ?array
    {
        $limit = min($dataStartPosition, count($rows));
        for ($i = $limit - 1; $i >= 0; $i--) {
            $entry = $rows[$i] ?? null;
            if ($entry === null) {
                continue;
            }
            $span = self::numberingSpan($entry['cells']);
            if ($span !== null) {
                return $span;
            }
        }

        return null;
    }

    private function isNumberingSpanAlignedWithSheet(
        int $start,
        int $width,
        ?string $sheetGrid,
        ?EstimateFormVariant $formVariant,
        ColumnMapperColumns $columns,
        ?int $initialHeaderMaxCol,
    ): bool {
        $expectedWidth = match ($formVariant) {
            EstimateFormVariant::Bim421_12Col, EstimateFormVariant::Rim421_12Col => 12,
            EstimateFormVariant::Mds8135_11Col => 11,
            EstimateFormVariant::Resource421_10Col => 10,
            EstimateFormVariant::Ks2Okud0322005 => 8,
            EstimateFormVariant::Ks3Okud0322001 => 6,
            default => match ($sheetGrid) {
                'order_421_12', 'order_421_12_rim' => 12,
                'mds_81_35_11' => 11,
                'order_421_resource_10' => 10,
                default => null,
            },
        };

        if ($expectedWidth !== null && $width !== $expectedWidth) {
            return false;
        }

        if ($columns->position_no !== null) {
            if ($columns->position_no !== $start) {
                return false;
            }
        } elseif ($start > 0) {
            return false;
        }

        $spanEnd = $start + $width - 1;
        foreach ($columns->asMap() as $mappedIdx) {
            if ($mappedIdx !== null && ($mappedIdx < $start || $mappedIdx > $spanEnd)) {
                return false;
            }
        }

        if ($initialHeaderMaxCol !== null && $spanEnd > $initialHeaderMaxCol) {
            return false;
        }

        if ($expectedWidth === 12) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 6)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 11);
        }

        if ($expectedWidth === 11) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 3)
                && ($columns->total_price_base === null || $columns->total_price_base === $start + 7);
        }

        if ($expectedWidth === 10) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 6)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 9);
        }

        if ($expectedWidth === 8) {
            return ($columns->estimate_position_no === null || $columns->estimate_position_no === $start + 1)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 7);
        }

        if ($expectedWidth === 6) {
            return $columns->ks3_period === null || $columns->ks3_period === $start + 5;
        }

        return true;
    }

    /**
     * Classifies a mid-sheet header row as `'divergent'` (layout shift), `'aligned'` (valid
     * repeated header with minor wording variation), or `null` (ordinary row).
     *
     * @param  list<string>  $cells
     * @param  array<int, array<string, true>>  $initialHeaderCellsByCol
     * @param  array<int, array<string, true>>  $initialHeaderRolesByCol
     * @return 'divergent'|'aligned'|null
     */
    private function classifyMidSheetHeaderRow(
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

        $rawPosNo = $this->cellAt($cells, $columns->position_no);
        if (self::number($rawPosNo) !== null) {
            return null;
        }

        $rawCode = $this->cellAt($cells, $columns->code);
        $rawName = $this->cellAt($cells, $columns->name);
        $primaryLabel = implode(' ', array_filter([$rawPosNo, $rawCode, $rawName], static fn (string $v): bool => $v !== ''));

        if (
            $primaryLabel !== ''
            && (
                $this->matchesPatternGroup($primaryLabel, 'returnable_row')
                || $this->matchesPatternGroup($primaryLabel, 'summary')
                || $this->matchesPatternGroup($primaryLabel, 'subtotal')
                || $this->matchesPatternGroup($primaryLabel, 'section')
                || $this->matchesPatternGroup($primaryLabel, 'subsection')
            )
        ) {
            return null;
        }

        if ($this->hasAnyNumericData($cells, $columns)) {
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

            if ($len > 60 || $wordCount > 8 || str_contains($text, ';') || self::number($rawCell) !== null) {
                $allNonEmptyAreShortHeaderCandidates = false;
            }

            if ($len > 120 || $wordCount > 15 || str_contains($text, ';')) {
                continue;
            }

            $role = $this->resolveContextualHeaderCellRole($text, $idx, $columns, $formVariant);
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
                    && ! self::isNeutralShortHeaderLabel($text)
                ) {
                    return null;
                }
            }
        }

        $expectedUnitPriceGeneric = self::nonNullInts([$columns->unit_price_base, $columns->unit_price_curr]);
        $expectedTotal = self::nonNullInts([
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
            'num' => self::nonNullInts([$columns->position_no, $columns->estimate_position_no]),
            'code' => self::nonNullInts([$columns->code]),
            'name' => self::nonNullInts([$columns->name]),
            'unit' => self::nonNullInts([$columns->unit]),
            'qty' => self::nonNullInts([$columns->quantity]),
            'qty_per_unit' => $columns->qty_per_unit !== null
                ? [$columns->qty_per_unit]
                : self::nonNullInts([$columns->quantity]),
            'qty_formula' => self::nonNullInts([$columns->qty_formula]),
            'coef' => self::nonNullInts([$columns->cost_coefficients, $columns->qty_coefficients]),
            'index' => self::nonNullInts([$columns->index_value, $columns->index_code]),
            'unit_price_base' => self::nonNullInts([$columns->unit_price_base]),
            'unit_price_curr' => self::nonNullInts([$columns->unit_price_curr]),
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

    private function resolveContextualHeaderCellRole(
        string $text,
        int $colIdx,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): ?string {
        $role = $this->classifyHeaderCellRole($text);

        if ($role === 'qty_per_unit') {
            if ($colIdx === $columns->qty_per_unit) {
                return 'qty_per_unit';
            }

            if ($this->isMoneyColumn($colIdx, $columns)) {
                return 'unit_price';
            }

            return 'qty_per_unit';
        }

        if ($role === null && $text === 'всего') {
            if (
                $columns->qty_per_unit !== null
                && $columns->qty_per_unit !== $columns->quantity
                && $colIdx === $columns->qty_per_unit
            ) {
                return 'qty';
            }

            $isMdsUnitTotalCol = $formVariant === EstimateFormVariant::Mds8135_11Col
                && $columns->unit_price_base !== null
                && $colIdx === $columns->unit_price_base;

            if (! $isMdsUnitTotalCol && $this->isMoneyColumn($colIdx, $columns)) {
                return 'total';
            }
        }

        return $role;
    }

    private function isMoneyColumn(int $colIdx, ColumnMapperColumns $columns): bool
    {
        return in_array($colIdx, self::nonNullInts([
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ]), true);
    }

    private static function isNeutralShortHeaderLabel(string $text): bool
    {
        return in_array($text, [
            'всего',
            'в т.ч.',
            'в том числе',
            'из них',
            'чел.-ч',
            'чел-ч',
            'руб.',
            'руб',
            'примечание',
            'примечания',
        ], true);
    }

    private function classifyHeaderCellRole(string $text): ?string
    {
        if (
            mb_strlen($text, 'UTF-8') <= 25
            && (
                str_contains($text, '№ п/п')
                || str_contains($text, 'п/п')
                || preg_match('/^№(?:\s*(?:п[\.\/]?п\.?|поз(?:иции|\.)?))?$/u', $text) === 1
            )
        ) {
            return 'num';
        }

        foreach (['шифр', 'обоснование', 'код ресурса', 'расценка'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'code';
            }
        }

        foreach ([
            'наименование работ',
            'наименование и техническая характеристика',
            'наименование ресурса',
            'наименование затрат',
            'наименование',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'name';
            }
        }

        foreach ([
            'формула',
            'подсчет объема',
            'подсчёт объёма',
            'подсчет объёма',
            'подсчёт объема',
            'расчет объема',
            'расчёт объёма',
            'расчет объёма',
            'расчёт объема',
            'расчет кол-ва',
            'расчёт кол-ва',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'qty_formula';
            }
        }

        foreach (['индекс пересч', 'код индекса', 'фгис цс', 'госр'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'index';
            }
        }
        if (preg_match('/\bиндекс[а-яё]*\b/u', $text) === 1) {
            return 'index';
        }

        foreach ([
            'эксплуатация машин',
            'экспл. машин',
            'экспл.маш',
            'з/п машинистов',
            'зп машинистов',
            'оплата труда машинист',
            'оплаты труда машинист',
            'машинистов',
            'в т.ч. зпм',
            'в т.ч. отм',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'mds_machines';
            }
        }
        if (
            $text === 'эм'
            || $text === 'зпм'
            || $text === 'отм'
            || preg_match('/^эм(?:\s*(?:\/.*|руб\.?|\([^)]*\)|,.*))?$/u', $text) === 1
            || preg_match('/\b(?:зпм|отм)\b/u', $text) === 1
        ) {
            return 'mds_machines';
        }

        foreach ([
            'оплата труда',
            'осн. з/п',
            'осн. зп',
            'основная з/п',
            'з/п осн',
            'з/п рабочих',
            'зп рабочих',
            'заработная плата рабочих',
            'зарплата рабочих',
            'основная зарплата',
            'основная заработная плата',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'mds_labor';
            }
        }
        if ($text === 'от' || preg_match('/^от(?:\s*(?:руб\.?|\([^)]*\)|,.*))?$/u', $text) === 1) {
            return 'mds_labor';
        }

        if (str_contains($text, 'с учетом коэф') || str_contains($text, 'с учётом коэф')) {
            return 'qty';
        }

        $isQtyColWithCoefNote = (str_contains($text, 'количество') || str_contains($text, 'кол-во'))
            && ! str_starts_with($text, 'коэф')
            && ! str_contains($text, 'к количеству')
            && ! str_contains($text, 'к кол-ву');
        if (! $isQtyColWithCoefNote) {
            foreach (['коэффициент', 'коэф.', 'попр. коэф'] as $keyword) {
                if (str_contains($text, $keyword)) {
                    return 'coef';
                }
            }
            if (preg_match('/\bкоэф\.?\b/u', $text) === 1) {
                return 'coef';
            }
        }

        foreach ([
            'всего затрат',
            'общая стоимость',
            'стоимость в текущих',
            'стоимость в базисных',
            'всего в текущ',
            'всего в баз',
            'всего, руб',
            'всего руб',
            'всего (руб',
            'стоимость всего',
            'сумма',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'total';
            }
        }

        foreach ([
            'на ед. в текущем',
            'на единицу в текущем',
            'на единицу измерения в текущем',
            'в текущем ур',
            'текущем уровне цен',
            'текущей цене',
            'текущая цена',
            'тек. цена',
            'цена в текущ',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price_curr';
            }
        }

        foreach ([
            'на ед. в баз',
            'на единицу в баз',
            'на ед. баз',
            'на единицу баз',
            'в базисном ур',
            'базисном уровне цен',
            'базисная цена',
            'баз. цена',
            'базисная стоимость',
            'цена в баз',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price_base';
            }
        }

        foreach ([
            'цена за единицу',
            'цена за ед',
            'стоимость единицы',
            'сметная стоимость на ед',
            'цена на ед',
            'цена ед',
            'цена, руб',
            'цена руб',
            'цена (руб',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price';
            }
        }

        if (preg_match('/^цена(?:\s*\([^)]*\))?$/u', $text) === 1) {
            return 'unit_price';
        }

        if (
            $text === 'на ед.'
            || $text === 'на ед'
            || $text === 'на единицу'
            || $text === 'на единицу измерения'
            || $text === 'на ед. изм.'
            || $text === 'на ед. изм'
            || (
                (str_contains($text, 'на единицу') || str_contains($text, 'на ед.') || preg_match('/\bна ед\b/u', $text) === 1)
                && ! str_contains($text, 'цен')
                && ! str_contains($text, 'стоим')
                && ! str_contains($text, 'руб')
                && ! str_contains($text, 'текущ')
                && ! str_contains($text, 'баз')
            )
        ) {
            return 'qty_per_unit';
        }

        foreach (['количество', 'кол-во', 'объем работ', 'объём работ', 'объем всего', 'объём всего', 'объем', 'объём'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'qty';
            }
        }

        if ($text === 'ед.' || $text === 'ед') {
            return 'unit';
        }
        foreach (['ед. изм', 'единица измерения', 'ед.изм', 'ед изм'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit';
            }
        }

        return null;
    }

    /**
     * @param  list<?int>  $values
     * @return list<int>
     */
    private static function nonNullInts(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if ($value !== null) {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $cells
     */
    private function cellAt(array $cells, ?int $index): string
    {
        if ($index === null || $index < 0) {
            return '';
        }

        return $cells[$index] ?? '';
    }

    private function nullableNonEmpty(string $value): ?string
    {
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return numeric-string|null
     */
    private function extractPercent(string $text): ?string
    {
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $text, $matches) === 1) {
            return DecimalNormalizer::normalize($matches[1], allowLeadingDot: true);
        }

        return null;
    }

    private function matchesPatternGroup(string $text, string $group): bool
    {
        if (trim($text) === '') {
            return false;
        }

        $patterns = $this->compiledRowPatterns()[$group] ?? [];
        foreach ($patterns as $regex) {
            if (@preg_match($regex, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, list<non-empty-string>>
     */
    private function compiledRowPatterns(): array
    {
        if ($this->compiledRowPatternsCache !== null) {
            return $this->compiledRowPatternsCache;
        }

        $compiled = [];
        foreach ($this->rowPatterns() as $group => $patterns) {
            $groupCompiled = [];
            foreach ($patterns as $pattern) {
                if ($pattern === '') {
                    continue;
                }
                $escaped = preg_replace('/(?<!\\\\)\//', '\\/', $pattern);
                $regex = '/'.(is_string($escaped) ? $escaped : $pattern).'/iu';
                if (@preg_match($regex, '') !== false) {
                    $groupCompiled[] = $regex;
                }
            }
            $compiled[$group] = $groupCompiled;
        }

        return $this->compiledRowPatternsCache = $compiled;
    }

    /**
     * @return array<string, list<string>>
     */
    private function rowPatterns(): array
    {
        if ($this->rowPatternsCache !== null) {
            return $this->rowPatternsCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $aliases = $repo->aliasesMap('spreadsheet_row_patterns');
                if ($aliases !== []) {
                    $merged = self::DEFAULT_ROW_PATTERNS;
                    foreach ($aliases as $key => $patterns) {
                        if ($patterns === []) {
                            continue;
                        }
                        $legacySets = self::LEGACY_ROW_PATTERNS[$key] ?? [];
                        if ($legacySets !== [] && in_array($patterns, $legacySets, true) && isset(self::DEFAULT_ROW_PATTERNS[$key])) {
                            $merged[$key] = self::DEFAULT_ROW_PATTERNS[$key];
                        } else {
                            // Словарь расширяет встроенные паттерны, но не отключает их: засеянный
                            // spreadsheet_row_patterns отстаёт от кода (нет «^всего», резерва,
                            // лимитированных и зимних затрат), и такие строки концовки иначе
                            // становились фиктивными позициями с деньгами.
                            $merged[$key] = array_values(array_unique([...(self::DEFAULT_ROW_PATTERNS[$key] ?? []), ...$patterns]));
                        }
                    }

                    return $this->rowPatternsCache = $merged;
                }
            } catch (\Throwable) {
            }
        }

        return $this->rowPatternsCache = self::DEFAULT_ROW_PATTERNS;
    }

    /**
     * @return list<array{canonical_key: string, sort_order: int, aliases: list<string>}>
     */
    private function totalLabels(): array
    {
        if ($this->totalLabelsCache !== null) {
            return $this->totalLabelsCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $dict = $repo->findByCode('estimate_total_labels');
                if ($dict !== null && $dict['entries'] !== []) {
                    $defaultAliasesByKey = [];
                    foreach (self::DEFAULT_TOTAL_LABELS as $stockEntry) {
                        $defaultAliasesByKey[$stockEntry['canonical_key']] = $stockEntry['aliases'];
                    }

                    $entries = [];
                    foreach ($dict['entries'] as $entry) {
                        $key = $entry['canonical_key'];
                        $aliases = $entry['aliases'];
                        $legacySets = self::LEGACY_TOTAL_ALIASES[$key] ?? [];
                        if ($legacySets !== [] && in_array($aliases, $legacySets, true) && isset($defaultAliasesByKey[$key])) {
                            $aliases = $defaultAliasesByKey[$key];
                        }
                        $entries[] = [
                            'canonical_key' => $key,
                            'sort_order' => $entry['sort_order'],
                            'aliases' => $aliases,
                        ];
                    }

                    return $this->totalLabelsCache = $entries;
                }
            } catch (\Throwable) {
            }
        }

        return $this->totalLabelsCache = self::DEFAULT_TOTAL_LABELS;
    }

    /**
     * @return array<string, list<string>>
     */
    private function resourceTypes(): array
    {
        if ($this->resourceTypesCache !== null) {
            return $this->resourceTypesCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $aliases = $repo->aliasesMap('estimate_resource_types');
                if ($aliases !== []) {
                    return $this->resourceTypesCache = $aliases;
                }
            } catch (\Throwable) {
            }
        }

        return $this->resourceTypesCache = self::DEFAULT_RESOURCE_TYPES;
    }

    private function resolveDictionaryRepository(): ?ParsingDictionaryRepository
    {
        if ($this->dictionaries !== null) {
            return $this->dictionaries;
        }

        if (DB::getFacadeRoot() === null) {
            return null;
        }

        try {
            $container = Container::getInstance();

            return $container->bound(ParsingDictionaryRepository::class)
                ? $container->make(ParsingDictionaryRepository::class)
                : new ParsingDictionaryRepository;
        } catch (\Throwable) {
            return null;
        }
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

    /** @param list<string> $cells */
    private static function isZeroOrBlankRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–') {
                continue;
            }
            $num = self::number($trimmed);
            if ($num === null || bccomp($num, '0', 4) !== 0) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $cells */
    private static function isEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== '') {
                return false;
            }
        }

        return true;
    }

    public static function isFormulaError(string $value): bool
    {
        $upper = strtoupper(trim($value));

        return $upper !== '' && in_array($upper, self::FORMULA_ERROR_TOKENS, true);
    }

    /**
     * Detects a maximal contiguous integer column-numbering run `1, 2, ..., W` (W >= 6).
     *
     * @param  list<string>  $cells
     * @return array{start: int, width: int}|null
     */
    private static function numberingSpan(array $cells): ?array
    {
        $count = count($cells);
        if ($count < 6) {
            return null;
        }

        /** @var array{start: int, width: int}|null $best */
        $best = null;
        for ($start = 0; $start <= $count - 6; $start++) {
            $first = $cells[$start] ?? '';
            if (self::number($first) !== '1') {
                continue;
            }

            $width = 1;
            while ($start + $width < $count) {
                $next = $cells[$start + $width] ?? '';
                if (self::number($next) !== (string) ($width + 1)) {
                    break;
                }
                $width++;
            }

            if ($width >= 6 && ($best === null || $width > $best['width'])) {
                $best = ['start' => $start, 'width' => $width];
            }
        }

        return $best;
    }

    /**
     * Строка нумерации граф, в которой объединённые ячейки дали подряд идущие дубли
     * («1 2 3 3 3 4 5 6»). Возвращает логический пролёт без дублей или null, если дублей
     * нет (тогда строку уже обрабатывает {@see numberingSpan()}). Позиции колонок из него
     * брать нельзя: физические индексы смещены объединениями.
     *
     * @param  list<string>  $cells
     * @return array{start: int, width: int}|null
     */
    private static function mergedNumberingSpan(array $cells): ?array
    {
        $deduped = [];
        $previous = null;
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed !== '' && $trimmed === $previous) {
                continue;
            }
            $deduped[] = $cell;
            $previous = $trimmed === '' ? null : $trimmed;
        }

        return count($deduped) === count($cells) ? null : self::numberingSpan($deduped);
    }

    /**
     * @param  list<string>  $cells
     * @return array{0: string, 1: int}|null
     */
    private static function numbering(array $cells): ?array
    {
        $span = self::numberingSpan($cells);
        if ($span === null) {
            return null;
        }

        $grid = match ($span['width']) {
            12 => 'order_421_12',
            11 => 'mds_81_35_11',
            10 => 'order_421_resource_10',
            default => null,
        };

        return $grid !== null ? [$grid, $span['start']] : null;
    }

    /** @return numeric-string|null */
    private static function number(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || self::isFormulaError($trimmed)) {
            return null;
        }

        return DecimalNormalizer::normalize($trimmed, allowLeadingDot: true);
    }

    /**
     * @param  list<string>  $cells
     * @return numeric-string|null
     */
    private static function lastNumber(array $cells): ?string
    {
        foreach (array_reverse($cells) as $cell) {
            $number = self::number($cell);
            if ($number !== null) {
                return $number;
            }
        }

        return null;
    }
}
