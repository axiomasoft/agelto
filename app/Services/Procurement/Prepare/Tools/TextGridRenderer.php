<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Gold\WorksheetCellReader;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxObservations;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;
use Illuminate\Database\QueryException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Ods as OdsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Компактная текстовая сетка таблицы — третий кандидат входа в LLM наряду с PDF и
 * OCR-текстом. Формат ФИКСИРУЕТСЯ здесь и не меняется без пересмотра решения (бенчмарк сравнивает
 * представления, а не варианты одного представления):
 *
 * - строка = `<row_index>\t<ячейка>\t<ячейка>…`, где `row_index` — 1-based номер строки ЛИСТА
 *   (тот же якорь, что в контракте извлечения, `docs/dev/ai/estimate-extraction.md`);
 * - лист начинается строкой `## SHEET: <имя листа>`;
 * - горизонтально/вертикально объединённая ячейка ПОВТОРЯЕТСЯ во всех ячейках диапазона merge
 *   (модель не видит merge, а пустоты ломают выравнивание шапки);
 * - полностью пустые строки и колонки ОПУСКАЮТСЯ, но `row_index` при этом НЕ пересчитывается —
 *   якорь обязан совпадать с реальным номером строки листа, иначе сравнение с gold несопоставимо;
 * - числа сохраняются без форматирования, у формул читается кэш книги без выполнения выражений.
 *
 * Нормализация заголовков/словари синонимов сюда НЕ переносятся — рендер отдаёт всё, что есть на
 * листе, дело промта/извлечения решать, где заголовок.
 *
 * Size-gate — ТОТ ЖЕ, что у PDF-ветки `SpreadsheetStrategy` (`ai.prepare.xlsx_max_mb`/
 * `xlsx_max_rows`): превышение лимита ИНСТРУМЕНТА возвращает `false`, а не бросает —
 * у текстовой сетки нет второго инструмента-фолбэка, документ при этом НЕ приговаривается
 * (решение принимает вызывающая стратегия).
 *
 * `setReadDataOnly(true)` здесь НЕ используется: PhpSpreadsheet Xlsx-ридер при `readDataOnly=true` полностью
 * пропускает парсинг `<mergeCells>` (`Reader/Xlsx.php:1101`), а горизонтальный merge — явное
 * обязательное поведение представления. Size-gate это не
 * ослабляет: он считается ДО загрузки (`filesize` + `listWorksheetInfo`), а не за счёт
 * пропуска стилей при самой загрузке.
 *
 * Обход листа — РАЗРЕЖЕННЫЙ: `Worksheet::getCell` СОЗДАЁТ отсутствующую ячейку
 * (`Worksheet.php:1185-1202`), поэтому плотный проход `1..highestColumn × 1..highestRow`
 * материализует пустой used-range целиком — на легаси `.xls` с раздутыми границами это разрыв
 * 84× (2 487 503 создаваемых объекта против 29 464 реально существующих) и детерминированный OOM. Вместо этого: (1) карта
 * значений строится ТОЛЬКО по существующим координатам (`getCellCollection->getCoordinates`);
 * (2) merge накладывается ПОСЛЕ сбора — якорь переписывает значением все координаты диапазона,
 * а ПУСТОЙ якорь удаляет их из карты (сохраняет сегодняшнее поведение: непустая неякорная ячейка
 * внутри merge рендерится пустой); (3) непустые колонки/строки выводятся из этой же карты.
 * Возвращаться к `cellExists`-скану по прямоугольнику ЗАПРЕЩЕНО — он снимает создание ячеек, но
 * оставляет квадратичное число итераций впустую. Бюджет ячеек (`ai.prepare.xlsx_max_cells`)
 * считается ДО сбора карты по сумме существующих координат и площади merge-диапазонов —
 * превышение возвращает `false` тем же контрактом «лимит инструмента», что и `xlsx_max_mb`/
 * `xlsx_max_rows`.
 */
final readonly class TextGridRenderer
{
    private const int DEFAULT_MAX_OUTPUT_BYTES = PreparedArtifactPublisher::DEFAULT_ARTIFACT_MAX_BYTES;

    private const int JSON_ENVELOPE_HEADROOM_BYTES = 4 * 1024 * 1024;

    private const int MANIFEST_PREVIEW_SHEETS = 3;

    private const int MANIFEST_HEAD_ROWS = 30;

    private const int MANIFEST_TAIL_ROWS = 25;

    public function __construct(
        private XlsxResourceGuard $xlsxResourceGuard,
        private ?BoundedToolProcess $tools = null,
        private ?SpreadsheetSheetFilter $sheetFilter = null,
        private ?PreparePolicy $policy = null,
        private ?DocKitRunner $docKit = null,
    ) {}

    /**
     * Single-pass Rust `excel-prepare` attempt when feature-flagged and binary-available.
     * Returns `'fallback'` cleanly so callers may fall back to PHP `PhpSpreadsheet`/LibreOffice
     * while `'reject'` enforces fail-closed security/corrupt rejection and `'limit'` signals
     * bounded capacity or service-only exhaustion.
     *
     * @return array{
     *     status: 'ok',
     *     rendered: array{
     *         text: string,
     *         sheets: int,
     *         rows: int,
     *         hidden_structured_sheets: list<string>,
     *         workbook_manifest: array<string, mixed>, position_manifest: array<string, mixed>
     *     }
     * }|array{
     *     status: 'reject'|'limit',
     *     message: string,
     *     all_non_empty_sheets_service: bool
     * }|array{
     *     status: 'fallback'
     * }
     */
    public function tryRustExcelPrepare(
        string $localPath,
        string $extension,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
        ?SpreadsheetSheetFilter $sheetFilter = null,
    ): array {
        if (! $this->isRustExcelPrepareEnabled()
            || ! in_array($extension, ['xls', 'xlsx', 'xlsm', 'ods', 'xlsb'], true)
            || str_contains($localPath, '://')) {
            return ['status' => 'fallback'];
        }

        $realPath = realpath($localPath);
        if ($realPath === false || ! is_file($realPath)) {
            return ['status' => 'fallback'];
        }

        $maxMb = TypedConfig::positiveFloat('ai.prepare.xlsx_max_mb', 25.0);
        $fileSize = @filesize($realPath);
        if (! is_int($fileSize) || $fileSize > $maxMb * 1024 * 1024) {
            return ['status' => 'fallback'];
        }

        $timeout = TypedConfig::positiveInt('ai.prepare.xlsx_convert_timeout_seconds', 120);
        $remaining = $deadlineAt === null ? $timeout : (int) floor($deadlineAt - microtime(true));
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation('чтения книги', $remaining, 1);
        }

        $docKit = $this->docKit ?? new DocKitRunner(tools: $this->tools);
        if (! $docKit->isAvailable()) {
            return ['status' => 'fallback'];
        }

        $maxRows = TypedConfig::positiveInt('ai.prepare.xlsx_max_rows', 20_000);
        $maxCells = TypedConfig::positiveInt('ai.prepare.xlsx_max_cells', 2_000_000);
        $maxZipEntries = TypedConfig::positiveInt('ai.prepare.xlsx_max_zip_entries', 10_000);
        $maxDecodedBytes = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;
        $maxRatio = TypedConfig::positiveInt('ai.prepare.xlsx_max_compression_ratio', 100);
        $artifactMaxBytes = max(1, $this->resolveArtifactMaxBytes());
        $filterRules = ($sheetFilter ?? $this->sheetFilter ?? new SpreadsheetSheetFilter)->exportRules();

        $result = $docKit->excelPrepare(
            filePath: $realPath,
            extension: $extension,
            filterRules: $filterRules,
            maxRows: $maxRows,
            maxCells: $maxCells,
            maxZipEntries: $maxZipEntries,
            maxDecodedBytes: $maxDecodedBytes,
            maxCompressionRatio: $maxRatio,
            maxTextBytes: $artifactMaxBytes,
            checkXmlEntities: true,
            includeRawCells: false,
            timeoutSeconds: (float) min($timeout, $remaining),
            execution: $execution,
        );

        if ($result === DocKitFailure::Timeout) {
            throw OperationBudgetExceeded::forOperation('чтения книги', 0, 1);
        }
        if ($result instanceof DocKitFailure) {
            return ['status' => 'fallback'];
        }

        if (($result['ok'] ?? false) === true) {
            $normalized = self::normalizeDecodedPayload($result, $artifactMaxBytes);
            if ($extension === 'xlsx' && $normalized !== null) {
                $execution?->tick();
                RawSpreadsheetNumericReader::supplementManifest($realPath, $normalized['workbook_manifest']);
                XlsxCellIndex::attach($realPath, $normalized['workbook_manifest']);
                $execution?->tick();
            }

            return $normalized !== null
                ? ['status' => 'ok', 'rendered' => $normalized]
                : ['status' => 'fallback'];
        }

        $kind = is_string($result['kind'] ?? null) ? $result['kind'] : 'corrupt';
        $message = is_string($result['message'] ?? null) && $result['message'] !== ''
            ? $result['message']
            : 'Некорректный формат или структура таблицы.';
        $allService = ($result['all_non_empty_sheets_service'] ?? false) === true;

        return [
            'status' => $kind === 'limit' ? 'limit' : 'reject',
            'message' => $message,
            'all_non_empty_sheets_service' => $allService,
        ];
    }

    /**
     * @return array{
     *     text: string,
     *     sheets: int,
     *     rows: int,
     *     hidden_structured_sheets: list<string>,
     *     workbook_manifest: array<string, mixed>, position_manifest: array<string, mixed>
     * }|false
     */
    public function render(
        string $localPath,
        string $extension,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
        ?SpreadsheetSheetFilter $sheetFilter = null,
        bool $allowRust = true,
    ): array|false {
        if (str_contains($localPath, '://')) {
            return false;
        }

        if ($allowRust) {
            $rustOutcome = $this->tryRustExcelPrepare($localPath, $extension, $deadlineAt, $execution, $sheetFilter);
            if ($rustOutcome['status'] === 'ok') {
                return $rustOutcome['rendered'];
            }
            if ($rustOutcome['status'] === 'reject' || $rustOutcome['status'] === 'limit') {
                return false;
            }
        }

        if (! in_array($extension, ['xls', 'xlsx', 'ods'], true)) {
            return false;
        }

        $realPath = realpath($localPath);

        if ($realPath === false || ! is_file($realPath)) {
            return false;
        }

        $maxMb = TypedConfig::positiveFloat('ai.prepare.xlsx_max_mb', 25.0);
        $fileSize = @filesize($realPath);
        if (! is_int($fileSize) || $fileSize > $maxMb * 1024 * 1024
            || ! $this->xlsxResourceGuard->accepts(path: $realPath, extension: $extension)) {
            return false;
        }

        $maxRows = TypedConfig::positiveInt('ai.prepare.xlsx_max_rows', 20_000);
        $maxCells = TypedConfig::positiveInt('ai.prepare.xlsx_max_cells', 2_000_000);
        $maxDecodedBytes = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;
        $memoryLimit = $this->memoryLimitConfig(key: 'ai.prepare.xlsx_convert_memory_limit', default: '512M');
        $timeout = TypedConfig::positiveInt('ai.prepare.xlsx_convert_timeout_seconds', 120);
        $remaining = $deadlineAt === null ? $timeout : (int) floor($deadlineAt - microtime(true));
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation('чтения книги', $remaining, 1);
        }

        $filterRules = ($sheetFilter ?? $this->sheetFilter ?? new SpreadsheetSheetFilter)->exportRules();
        $artifactMaxBytes = max(1, $this->resolveArtifactMaxBytes());
        $maxJsonBytes = $artifactMaxBytes + self::JSON_ENVELOPE_HEADROOM_BYTES;

        try {
            $tools = $this->tools ?? new BoundedToolProcess;
            $source = $tools->inputPath($realPath);
            $deadline = Monotonic::seconds() + min($timeout, $remaining);
            $rawOutput = $tools->inWorkspace(prefix: 'text_grid_work_', operation: function (string $workDir) use ($tools, $source, $extension, $maxRows, $maxCells, $maxDecodedBytes, $memoryLimit, $deadline, $filterRules, $artifactMaxBytes, $maxJsonBytes, $execution): string|false {
                $outputPath = $workDir.'/output.json';
                $filterPath = $workDir.'/sheet_filter.json';
                $filterJson = json_encode($filterRules, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (@file_put_contents($filterPath, $filterJson) !== strlen($filterJson)) {
                    return false;
                }
                @chmod($filterPath, 0444);

                $script = 'require $argv[1]; exit(\App\Services\Procurement\Prepare\Tools\TextGridRenderer::runSubprocess($argv[2], $argv[3], (int) $argv[4], (int) $argv[5], $argv[6], $argv[7] ?? null, (int) ($argv[8] ?? 0), (int) ($argv[9] ?? 0), (int) ($argv[10] ?? 0)));';
                (new IsolatedPhpRunner($tools))->run(
                    script: $script,
                    arguments: [
                        $source,
                        $extension,
                        (string) $maxRows,
                        (string) $maxCells,
                        $outputPath,
                        $filterPath,
                        (string) $maxJsonBytes,
                        (string) $maxDecodedBytes,
                        (string) $artifactMaxBytes,
                    ],
                    directory: $workDir,
                    deadline: $deadline,
                    memoryLimit: $memoryLimit,
                    execution: $execution,
                    phpBinary: TypedConfig::nonEmptyString('ai.tools.php_bin', PHP_BINARY),
                    inputPath: $source,
                    maxOutputBytes: $maxJsonBytes,
                );
                if (is_link($outputPath) || ! is_file($outputPath)) {
                    return false;
                }

                return @file_get_contents(filename: $outputPath, length: $maxJsonBytes + 1);
            });
            if ($rawOutput === false || strlen($rawOutput) > $maxJsonBytes) {
                return false;
            }
        } catch (ToolCleanupUnconfirmed|ToolUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $failure) {
            if (in_array($failure->reason, ['page_timeout', 'cancelled'], true)) {
                throw OperationBudgetExceeded::forOperation('чтения книги', 0, 1);
            }

            return false;
        }

        $decoded = json_decode($rawOutput, true);
        if (! is_array($decoded)) {
            return false;
        }

        return self::normalizeDecodedPayload($decoded, $artifactMaxBytes) ?? false;
    }

    /**
     * @param  array<mixed, mixed>  $decoded
     * @return array{
     *     text: string,
     *     sheets: int,
     *     rows: int,
     *     hidden_structured_sheets: list<string>,
     *     workbook_manifest: array<string, mixed>, position_manifest: array<string, mixed>
     * }|null
     */
    private static function normalizeDecodedPayload(array $decoded, int $maxTextBytes): ?array
    {
        if (! isset($decoded['text'], $decoded['sheets'], $decoded['rows'])
            || ! is_string($decoded['text'])
            || ! is_int($decoded['sheets'])
            || ! is_int($decoded['rows'])
            || strlen($decoded['text']) > $maxTextBytes) {
            return null;
        }

        $hiddenStructured = [];
        if (is_array($decoded['hidden_structured_sheets'] ?? null)) {
            foreach ($decoded['hidden_structured_sheets'] as $sheetName) {
                if (is_string($sheetName)) {
                    $hiddenStructured[] = $sheetName;
                }
            }
        }

        $manifest = [];
        if (is_array($decoded['workbook_manifest'] ?? null)) {
            foreach ($decoded['workbook_manifest'] as $manifestKey => $manifestValue) {
                if (is_string($manifestKey)) {
                    $manifest[$manifestKey] = $manifestValue;
                }
            }
        }

        return [
            'text' => $decoded['text'],
            'sheets' => $decoded['sheets'],
            'rows' => $decoded['rows'],
            'hidden_structured_sheets' => $hiddenStructured,
            'workbook_manifest' => $manifest,
            'position_manifest' => PositionManifestBuilder::preparedGrid($decoded['text'], PositionManifest::fromMeta($decoded, hash('sha256', $decoded['text']))),
        ];
    }

    private function isRustExcelPrepareEnabled(): bool
    {
        return function_exists('config')
            && config('ai.prepare.rust_excel_prepare_enabled', false) === true;
    }

    /**
     * Reads worksheet names from a legacy `.xls` container inside a bounded subprocess without loading cells.
     *
     * @return list<string>|null
     */
    public function listXlsSheetNames(
        string $localPath,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
    ): ?array {
        $headers = $this->listXlsSheetHeaders($localPath, $deadlineAt, $execution);
        if ($headers === null) {
            return null;
        }

        return array_map(static fn (array $header): string => $header['name'], $headers);
    }

    /**
     * Reads worksheet names and visibility states from a legacy `.xls` container inside a bounded subprocess without loading cells.
     *
     * @return list<array{name: string, state: string}>|null
     */
    public function listXlsSheetHeaders(
        string $localPath,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
    ): ?array {
        if (str_contains($localPath, '://')) {
            return null;
        }

        $realPath = realpath($localPath);
        if ($realPath === false || ! is_file($realPath)) {
            return null;
        }

        $memoryLimit = $this->memoryLimitConfig(key: 'ai.prepare.xlsx_convert_memory_limit', default: '512M');
        $timeout = TypedConfig::positiveInt('ai.prepare.xlsx_convert_timeout_seconds', 120);
        $remaining = $deadlineAt === null ? $timeout : (int) floor($deadlineAt - microtime(true));
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation('чтения книги', $remaining, 1);
        }

        try {
            $tools = $this->tools ?? new BoundedToolProcess;
            $source = $tools->inputPath($realPath);
            $deadline = Monotonic::seconds() + min($timeout, $remaining);
            $rawOutput = $tools->inWorkspace(prefix: 'xls_sheets_', operation: function (string $workDir) use ($tools, $source, $memoryLimit, $deadline, $execution): string|false {
                $outputPath = $workDir.'/sheets.json';
                $script = 'require $argv[1]; exit(\App\Services\Procurement\Prepare\Tools\TextGridRenderer::runListXlsSheetsSubprocess($argv[2], $argv[3]));';
                (new IsolatedPhpRunner($tools))->run(
                    script: $script,
                    arguments: [$source, $outputPath],
                    directory: $workDir,
                    deadline: $deadline,
                    memoryLimit: $memoryLimit,
                    execution: $execution,
                    phpBinary: TypedConfig::nonEmptyString('ai.tools.php_bin', PHP_BINARY),
                    inputPath: $source,
                    maxOutputBytes: 1_048_576,
                );

                if (is_link($outputPath) || ! is_file($outputPath)) {
                    return false;
                }

                return @file_get_contents(filename: $outputPath, length: 1_048_577);
            });
        } catch (ToolCleanupUnconfirmed|ToolUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $failure) {
            if (in_array($failure->reason, ['page_timeout', 'cancelled'], true)) {
                throw OperationBudgetExceeded::forOperation('чтения книги', 0, 1);
            }

            return null;
        }

        if (! is_string($rawOutput)) {
            return null;
        }

        $decoded = json_decode($rawOutput, true);
        if (! is_array($decoded) || ! array_is_list($decoded) || ! str_starts_with(ltrim($rawOutput), '[')) {
            return null;
        }

        $headers = [];
        foreach ($decoded as $entry) {
            if (is_array($entry)
                && is_string($entry['name'] ?? null)
                && $entry['name'] !== ''
                && is_string($entry['state'] ?? null)
                && $entry['state'] !== '') {
                $headers[] = [
                    'name' => $entry['name'],
                    'state' => $entry['state'],
                ];
            } else {
                return null;
            }
        }

        return $headers;
    }

    public static function runListXlsSheetsSubprocess(string $localPath, string $outputPath): int
    {
        if (str_contains($localPath, '://')) {
            return 1;
        }

        $realPath = realpath($localPath);
        if ($realPath === false || ! is_file($realPath)) {
            return 1;
        }

        try {
            $info = (new XlsReader)->listWorksheetInfo($realPath);
        } catch (\Throwable) {
            return 1;
        }

        $headers = [];
        foreach ($info as $entry) {
            $name = $entry['worksheetName'];
            if ($name !== '') {
                $state = $entry['sheetState'];
                $headers[] = [
                    'name' => $name,
                    'state' => $state !== '' ? $state : Worksheet::SHEETSTATE_VISIBLE,
                ];
            }
        }

        $json = json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return @file_put_contents($outputPath, $json) === strlen($json) ? 0 : 1;
    }

    public static function runSubprocess(
        string $localPath,
        string $extension,
        int $maxRows,
        int $maxCells,
        string $outputPath,
        ?string $filterConfigPath = null,
        int $maxOutputBytes = 0,
        int $maxDecodedBytes = 0,
        int $maxTextBytes = 0,
    ): int {
        $sheetFilter = null;
        if (is_string($filterConfigPath) && $filterConfigPath !== '' && ! str_contains($filterConfigPath, '://') && is_file($filterConfigPath)) {
            $rawFilter = @file_get_contents($filterConfigPath);
            if (is_string($rawFilter)) {
                $decodedFilter = json_decode($rawFilter, true);
                if (is_array($decodedFilter)) {
                    $sheetFilter = SpreadsheetSheetFilter::fromRulesArray($decodedFilter);
                }
            }
        }

        $resolvedMaxTextBytes = match (true) {
            $maxTextBytes > 0 => $maxTextBytes,
            $maxOutputBytes > self::JSON_ENVELOPE_HEADROOM_BYTES => $maxOutputBytes - self::JSON_ENVELOPE_HEADROOM_BYTES,
            $maxOutputBytes > 0 => $maxOutputBytes,
            default => self::DEFAULT_MAX_OUTPUT_BYTES,
        };

        $renderer = new self(new XlsxResourceGuard, sheetFilter: $sheetFilter);
        $rendered = $renderer->renderInProcess(
            localPath: $localPath,
            extension: $extension,
            maxRows: $maxRows,
            maxCells: $maxCells,
            maxDecodedBytes: $maxDecodedBytes,
            maxTextBytes: $resolvedMaxTextBytes,
        );

        if ($rendered === false) {
            return 1;
        }

        $ceiling = $maxOutputBytes > 0
            ? $maxOutputBytes
            : self::DEFAULT_MAX_OUTPUT_BYTES + self::JSON_ENVELOPE_HEADROOM_BYTES;
        $json = json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > $ceiling) {
            return 1;
        }

        return @file_put_contents($outputPath, $json) === strlen($json) ? 0 : 1;
    }

    private function resolveArtifactMaxBytes(): int
    {
        try {
            return PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy ?? app(PreparePolicy::class));
        } catch (\Throwable) {
        }

        try {
            $settings = app(DocumentAcquisitionSettings::class);
            if ($settings->prepare_artifact_max_bytes > 0) {
                return $settings->prepare_artifact_max_bytes;
            }
        } catch (MissingSettings|QueryException) {
        }

        return self::DEFAULT_MAX_OUTPUT_BYTES;
    }

    /**
     * @return array{
     *     text: string,
     *     sheets: int,
     *     rows: int,
     *     hidden_structured_sheets: list<string>,
     *     workbook_manifest: array<string, mixed>, position_manifest: array<string, mixed>
     * }|false
     */
    private function renderInProcess(
        string $localPath,
        string $extension,
        int $maxRows,
        int $maxCells,
        int $maxDecodedBytes = 0,
        int $maxTextBytes = self::DEFAULT_MAX_OUTPUT_BYTES,
    ): array|false {
        if (str_contains($localPath, '://')) {
            return false;
        }

        $realPath = realpath($localPath);

        if ($realPath === false
            || ! is_file($realPath)
            || $this->countRows($realPath, $extension) > $maxRows
            || ! $this->xlsxResourceGuard->withinCellBudgetInProcess($realPath, $extension, $maxCells, maxDecodedBytes: $maxDecodedBytes)) {
            return false;
        }

        $reader = $this->createReader($extension, $maxRows, $maxCells);

        try {
            $spreadsheet = $reader->load($realPath);
        } catch (\Throwable) {
            return false;
        }

        try {
            $allSheets = array_values($spreadsheet->getAllSheets());

            if ($this->cellBudget($allSheets) > $maxCells) {
                return false;
            }

            $observations = $extension === 'xlsx' ? new XlsxObservations : null;
            $rawNumerics = in_array($extension, ['xlsx', 'ods'], true)
                ? RawSpreadsheetNumericReader::extract($realPath, $extension, $observations)
                : [];

            /** @var array<int, array{values: array<int, array<int, string>>, columns: list<int>}> $sheetCache */
            $sheetCache = [];
            $extractSheet = function (Worksheet $sheet) use (&$sheetCache, $rawNumerics): array {
                $key = spl_object_id($sheet);
                if (! isset($sheetCache[$key])) {
                    $values = $this->collectValues($sheet, $rawNumerics[$sheet->getTitle()] ?? []);
                    $this->applyMerges($sheet->getMergeCells(), $values);
                    ksort($values, SORT_NUMERIC);
                    $values = array_filter($values, static fn (array $rowValues): bool => $rowValues !== []);
                    $columns = $this->distinctColumns($values);
                    $sheetCache[$key] = ['values' => $values, 'columns' => $columns];
                }

                return $sheetCache[$key];
            };

            $filter = $this->sheetFilter ?? new SpreadsheetSheetFilter;
            $filtered = $filter->filter($allSheets, static fn (Worksheet $sheet): bool => $extractSheet($sheet)['values'] !== []);

            $lines = [DeterministicSpreadsheetEstimateParser::TEXT_GRID_ESCAPED_MARKER];
            $emittedBytes = strlen($lines[0]);
            $effectiveMaxTextBytes = max(1, $maxTextBytes);
            $remainingGridPositions = max(1, $maxCells);
            $totalRows = 0;
            $gridMerges = [];
            $visibleSheetsMeta = [];
            $previews = [];

            foreach ($filtered['sheets'] as $index => $sheet) {
                $cached = $extractSheet($sheet);
                $rowCount = count($cached['values']);
                $colCount = count($cached['columns']);

                if ($colCount > 0) {
                    if ($rowCount > intdiv($remainingGridPositions, $colCount)) {
                        return false;
                    }
                    $remainingGridPositions -= $rowCount * $colCount;
                }

                $renderedLines = $this->renderSheetFromCache(
                    $sheet,
                    $index + 1,
                    $cached['values'],
                    $cached['columns'],
                    $lines,
                    $totalRows,
                    $emittedBytes,
                    $effectiveMaxTextBytes,
                );
                if ($renderedLines === false) {
                    return false;
                }

                // Coordinates refer to the compact grid, not the original sparse columns.
                $offsets = array_flip($cached['columns']);
                $ranges = [];
                foreach ($sheet->getMergeCells() as $range) {
                    [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($range);
                    if (isset($cached['values'][$top][$left], $offsets[$left], $offsets[$right])) {
                        $ranges[] = [$top, $offsets[$left] + 1, $bottom, $offsets[$right] + 1];
                    }
                }
                $gridMerges[] = $ranges;
                $visibleSheetsMeta[] = [
                    'name' => $sheet->getTitle(),
                    'rows' => $rowCount,
                    'cols' => $colCount,
                    'sheet_state' => $sheet->getSheetState(),
                ];

                if ($index < self::MANIFEST_PREVIEW_SHEETS) {
                    $previews[] = [
                        'sheet' => $sheet->getTitle(),
                        'rows' => $rowCount,
                        'cols' => $colCount,
                        'head_rows' => array_slice($renderedLines, 0, self::MANIFEST_HEAD_ROWS),
                        'tail_rows' => $rowCount > self::MANIFEST_HEAD_ROWS
                            ? array_slice($renderedLines, max(self::MANIFEST_HEAD_ROWS, $rowCount - self::MANIFEST_TAIL_ROWS))
                            : [],
                    ];
                }
            }

            // Preserve filtered sheets outside the estimate grid. Never evaluate a formula for the inventory.
            $sourceSheets = [];
            $remaining = 524288;
            $remainingCells = 8192;
            foreach ($allSheets as $sheet) {
                // Reserve space for the tail, including hidden sheets, even if the first sheet has thousands of formulas.
                $later = count($allSheets) - count($sourceSheets) - 1;
                $reserveCells = min(256 * $later, intdiv($remainingCells * $later, $later + 1));
                $reserveBytes = min(16384 * $later, intdiv($remaining * $later, $later + 1));
                $gridIndex = array_search($sheet, $filtered['sheets'], true);
                $cached = $extractSheet($sheet);
                $inventory = [
                    'name' => $sheet->getTitle(), 'state' => $sheet->getSheetState(),
                    'grid' => $gridIndex === false ? null : $gridIndex + 1,
                    'row_count' => count($cached['values']),
                    'observations' => $observations?->sheet($sheet->getTitle()) ?? [],
                    'observations_incomplete' => $observations?->incomplete($sheet->getTitle()) ?? true,
                    'columns' => $cached['columns'], 'extra' => [], 'formulas' => [], 'truncated' => false,
                ];
                foreach ($sheet->getCellCollection()->getCoordinates() as $address) {
                    $cell = $sheet->getCell($address);
                    [$column, $row] = Coordinate::indexesFromString($address);
                    $observed = [];
                    if ($gridIndex === false && isset($cached['values'][$row][$column])) {
                        $observed['extra'] = $cached['values'][$row][$column];
                    }
                    if ($cell->isFormula() && is_string($formula = $cell->getValue())) {
                        $observed['formulas'] = $formula;
                    }
                    foreach ($observed as $key => $value) {
                        if ($remainingCells <= $reserveCells || strlen($value) + 32 > $remaining - $reserveBytes) {
                            $inventory['truncated'] = true;
                            break 2;
                        }
                        $remainingCells--;
                        $remaining -= strlen($value) + 32;
                        $inventory[$key][] = [$row, $column, $value];
                    }
                }
                $sourceSheets[] = $inventory;
            }

            $workbookManifest = [
                'sheet_catalog' => $observations?->catalog(),
                'source_sheets' => $sourceSheets,
                'visible_sheets' => $visibleSheetsMeta,
                'grid_merges' => $gridMerges,
                'hidden_structured_sheets' => $filtered['hidden_structured_sheets'],
                'filtered_service_sheets' => $filtered['filtered_service_sheets'],
                'has_smeta_ru_source_sheets' => $filtered['has_smeta_ru_source_sheets'],
                'preserved_smeta_ru_fallback' => $filtered['preserved_smeta_ru_fallback'],
                'previews' => $previews,
            ];

            if ($extension === 'xlsx') {
                XlsxCellIndex::attach($realPath, $workbookManifest);
            }
            if ($filtered['sheets'] === []) {
                $workbookManifest['empty_workbook'] = ! array_any($allSheets, static fn (Worksheet $sheet): bool => $extractSheet($sheet)['values'] !== []);
            }
            $text = implode("\n", $lines);

            return [
                'text' => $text,
                'sheets' => count($filtered['sheets']),
                'rows' => $totalRows,
                'hidden_structured_sheets' => $filtered['hidden_structured_sheets'],
                'workbook_manifest' => $workbookManifest,
                'position_manifest' => PositionManifestBuilder::preparedGrid($text),
            ];
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }
    }

    private function createReader(string $extension, int $maxRows, int $maxCells): XlsReader|XlsxReader|OdsReader
    {
        $reader = match ($extension) {
            'xls' => new XlsReader,
            'ods' => new OdsReader,
            default => new XlsxReader,
        };
        $reader->setReadEmptyCells(false);
        // Only BIFF8 .xls needs an IReadFilter: PhpSpreadsheet Xlsx ColumnAndRowAttributes
        // iterates every <col min..max="16384"> across every row when a custom IReadFilter
        // is installed, tripping visitedCells on valid Russian estimates with styled empty columns.
        // XLSX/ODS cell and row budgets are enforced beforehand via streaming XMLReader + listWorksheetInfo.
        if ($extension === 'xls') {
            $reader->setReadFilter(new class($maxRows, $maxCells) implements IReadFilter
            {
                private int $visitedCells = 0;

                public function __construct(
                    private readonly int $maxRows,
                    private readonly int $maxCells,
                ) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($row > $this->maxRows) {
                        throw new \OverflowException('Row limit exceeded.');
                    }

                    if (++$this->visitedCells > $this->maxCells) {
                        throw new \OverflowException('Cell budget exceeded.');
                    }

                    return true;
                }
            });
        }

        return $reader;
    }

    /**
     * @param  array<int, array<int, string>>  $values
     * @param  list<int>  $columns
     * @param  list<string>  $lines
     * @return list<string>|false
     */
    private function renderSheetFromCache(
        Worksheet $sheet,
        int $sheetNumber,
        array $values,
        array $columns,
        array &$lines,
        int &$totalRows,
        int &$emittedBytes,
        int $maxTextBytes,
    ): array|false {
        $headerLine = '## SHEET: '.$sheet->getTitle();
        $emittedBytes += 1 + strlen($headerLine);
        if ($emittedBytes > $maxTextBytes) {
            return false;
        }

        $lines[] = $headerLine;
        $sheetRowLines = [];

        foreach ($values as $row => $rowValues) {
            if ($rowValues === []) {
                continue;
            }

            $anchorLine = "[sheet:{$sheetNumber}:row:{$row}]";
            $rowPrefix = (string) $row;
            $projectedRowBytes = $emittedBytes + 1 + strlen($anchorLine) + 1 + strlen($rowPrefix);
            if ($projectedRowBytes > $maxTextBytes) {
                return false;
            }

            $cells = [];
            foreach ($columns as $column) {
                $escaped = DeterministicSpreadsheetEstimateParser::escapeTextGridCell($rowValues[$column] ?? '');
                $projectedRowBytes += 1 + strlen($escaped);
                if ($projectedRowBytes > $maxTextBytes) {
                    return false;
                }
                $cells[] = $escaped;
            }

            $rowLine = $rowPrefix."\t".implode("\t", $cells);
            $emittedBytes = $projectedRowBytes;
            $lines[] = $anchorLine;
            $lines[] = $rowLine;
            $sheetRowLines[] = $rowLine;
            $totalRows++;
        }

        return $sheetRowLines;
    }

    /**
     * @param  array<Worksheet>  $sheets
     */
    private function cellBudget(array $sheets): int
    {
        $total = 0;

        foreach ($sheets as $sheet) {
            $total += count($sheet->getCellCollection()->getCoordinates());
            $total += $this->mergeArea($sheet->getMergeCells());
        }

        return $total;
    }

    /**
     * @param  array<array-key, string>  $mergeRanges
     */
    private function mergeArea(array $mergeRanges): int
    {
        $area = 0;

        foreach ($mergeRanges as $range) {
            [[$startColumn, $startRow], [$endColumn, $endRow]] = Coordinate::rangeBoundaries($range);
            $area += ($endColumn - $startColumn + 1) * ($endRow - $startRow + 1);
        }

        return $area;
    }

    /**
     * @param  array<int, array<int, string>>  $sheetRawNumerics
     * @return array<int, array<int, string>> карта значений `[row][column] => value`, только
     *                                        существующие непустые ячейки
     */
    private function collectValues(Worksheet $sheet, array $sheetRawNumerics = []): array
    {
        $values = [];

        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            [$column, $row] = Coordinate::indexesFromString($coordinate);
            $cell = $sheet->getCell($coordinate);

            $isNumericCell = $cell->getDataType() === DataType::TYPE_NUMERIC
                || ($cell->isFormula() && is_numeric($cell->getOldCalculatedValue()));
            if ($isNumericCell
                && isset($sheetRawNumerics[$row][$column])
                && ! Date::isDateTime($cell, $cell->isFormula() ? $cell->getOldCalculatedValue() : null)) {
                $values[$row][$column] = $sheetRawNumerics[$row][$column];

                continue;
            }

            $rawValue = $cell->isFormula() ? ($cell->getOldCalculatedValue() ?? $cell->getValue()) : $cell->getValue();

            $value = WorksheetCellReader::stringify($rawValue);

            if ($value === '') {
                continue;
            }

            $values[$row][$column] = $value;
        }

        return $values;
    }

    /**
     * @param  array<array-key, string>  $mergeRanges
     * @param  array<int, array<int, string>>  $values
     */
    private function applyMerges(array $mergeRanges, array &$values): void
    {
        foreach ($mergeRanges as $range) {
            [[$startColumn, $startRow], [$endColumn, $endRow]] = Coordinate::rangeBoundaries($range);
            $anchor = $values[$startRow][$startColumn] ?? '';

            for ($row = $startRow; $row <= $endRow; $row++) {
                for ($column = $startColumn; $column <= $endColumn; $column++) {
                    if ($anchor === '') {
                        unset($values[$row][$column]);

                        continue;
                    }

                    $values[$row][$column] = $anchor;
                }
            }
        }
    }

    /**
     * @param  array<int, array<int, string>>  $values
     * @return list<int> отсортированные по возрастанию номера непустых колонок
     */
    private function distinctColumns(array $values): array
    {
        $columns = [];

        foreach ($values as $rowValues) {
            foreach (array_keys($rowValues) as $column) {
                $columns[$column] = true;
            }
        }

        ksort($columns, SORT_NUMERIC);

        return array_keys($columns);
    }

    private function countRows(string $path, string $extension): int
    {
        $reader = match ($extension) {
            'xls' => new XlsReader,
            'ods' => new OdsReader,
            default => new XlsxReader,
        };

        try {
            $info = $reader->listWorksheetInfo($path);
        } catch (\Throwable) {
            return PHP_INT_MAX;
        }

        return array_sum(array_column($info, 'totalRows'));
    }

    private function memoryLimitConfig(string $key, string $default): string
    {
        $value = config($key, $default);

        if (! is_string($value) || preg_match('/^[1-9][0-9]*[KMG]?$/iD', $value) !== 1 || ini_parse_quantity($value) < 1) {
            throw new \UnexpectedValueException("{$key} must be a positive PHP memory limit.");
        }

        return $value;
    }
}
