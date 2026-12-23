<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Support\Config\TypedConfig;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Closure;
use DOMDocument;
use RuntimeException;
use XMLReader;
use ZipArchive;

/** Rejects unsafe XML in office ZIP containers inside a bounded subprocess before readers open them. */
final class XlsxResourceGuard
{
    private const int MAX_COLUMNS = 16_384;

    private const int MAX_SPACES_PER_ROW = 32_767;

    public function __construct(
        private readonly ?BoundedToolProcess $tools = null,
    ) {}

    public function accepts(string $path, string $extension, bool $checkXmlEntities = true): bool
    {
        $realPath = $this->resolveSafeLocalPath($path);
        if ($realPath === null) {
            return false;
        }

        if (! in_array($extension, ['xlsx', 'ods'], true)) {
            return true;
        }

        $maxEntries = TypedConfig::positiveInt('ai.prepare.xlsx_max_zip_entries', 10_000);
        $maxDecoded = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;
        $maxRatio = TypedConfig::positiveInt('ai.prepare.xlsx_max_compression_ratio', 100);
        $maxCells = TypedConfig::positiveInt('ai.prepare.xlsx_max_cells', 2_000_000);
        $tools = $this->tools();
        $deadline = Monotonic::seconds() + TypedConfig::positiveInt('ai.tools.default_timeout_seconds', 180);

        try {
            $source = $tools->inputPath($realPath);

            return $tools->inWorkspace(
                prefix: 'xlsx_guard_',
                operation: static function (string $directory) use ($tools, $source, $checkXmlEntities, $maxEntries, $maxDecoded, $maxRatio, $maxCells, $deadline): bool {
                    $outputJson = $directory.'/result.json';
                    $script = 'require $argv[1]; exit(\\App\\Services\\Procurement\\Prepare\\Tools\\XlsxResourceGuard::runAcceptsSubprocess($argv[2], $argv[3], $argv[4], $argv[5], $argv[6], $argv[7], $argv[8]));';

                    $runner = new IsolatedPhpRunner($tools);
                    $runner->run(
                        script: $script,
                        arguments: [
                            $source,
                            $checkXmlEntities ? '1' : '0',
                            (string) $maxEntries,
                            (string) $maxDecoded,
                            (string) $maxRatio,
                            (string) $maxCells,
                            $outputJson,
                        ],
                        directory: $directory,
                        deadline: $deadline,
                        tmpBytes: max(4_194_304, $maxDecoded + 2_097_152),
                        inputPath: $source,
                        maxOutputBytes: 1_048_576,
                        reportStderr: true,
                    );

                    $decoded = IsolatedPhpRunner::readJsonFile($outputJson);

                    return is_array($decoded) && ($decoded['accepted'] ?? false) === true;
                },
            );
        } catch (ToolCleanupUnconfirmed|ToolUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed) {
            return false;
        }
    }

    public function assertSafeXmlEntries(string $filePath): void
    {
        $realPath = $this->resolveSafeLocalPath($filePath);
        if ($realPath === null) {
            throw new RuntimeException('Файл офисного документа недоступен или указан через потоковую обёртку.');
        }

        $maxEntries = TypedConfig::positiveInt('ai.prepare.xlsx_max_zip_entries', 10_000);
        $maxDecoded = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;
        $maxRatio = TypedConfig::positiveInt('ai.prepare.xlsx_max_compression_ratio', 100);
        $tools = $this->tools();
        $deadline = Monotonic::seconds() + TypedConfig::positiveInt('ai.tools.default_timeout_seconds', 180);

        $source = $tools->inputPath($realPath);

        $result = $tools->inWorkspace(
            prefix: 'xlsx_xml_',
            operation: static function (string $directory) use ($tools, $source, $maxEntries, $maxDecoded, $maxRatio, $deadline): array {
                $outputJson = $directory.'/result.json';
                $script = 'require $argv[1]; exit(\\App\\Services\\Procurement\\Prepare\\Tools\\XlsxResourceGuard::runAssertSafeXmlSubprocess($argv[2], $argv[3], $argv[4], $argv[5], $argv[6]));';

                $runner = new IsolatedPhpRunner($tools);
                $runner->run(
                    script: $script,
                    arguments: [
                        $source,
                        (string) $maxEntries,
                        (string) $maxDecoded,
                        (string) $maxRatio,
                        $outputJson,
                    ],
                    directory: $directory,
                    deadline: $deadline,
                    tmpBytes: 33_554_432,
                    inputPath: $source,
                    maxOutputBytes: 1_048_576,
                    reportStderr: true,
                );

                $decoded = IsolatedPhpRunner::readJsonFile($outputJson);
                if (! is_array($decoded)) {
                    throw new RuntimeException('Не удалось декодировать результат проверки XML офисного документа.');
                }

                return $decoded;
            },
        );

        if (($result['ok'] ?? false) !== true) {
            $message = is_string($result['message'] ?? null) && $result['message'] !== ''
                ? $result['message']
                : 'Ошибка проверки XML-записей офисного документа.';

            throw new RuntimeException($message);
        }
    }

    /**
     * Streaming XML cell-count guard for already-isolated in-process readers (e.g. TextGridRenderer subprocess).
     */
    public function withinCellBudgetInProcess(
        string $path,
        string $extension,
        int $maxCells,
        bool $checkXmlEntities = false,
        int $maxDecodedBytes = 0,
    ): bool {
        $realPath = $this->resolveSafeLocalPath($path);
        if ($realPath === null) {
            return false;
        }

        if (! in_array($extension, ['xlsx', 'ods'], true)) {
            return true;
        }

        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $maxDecoded = $maxDecodedBytes > 0
            ? $maxDecodedBytes
            : (function_exists('app') && app()->bound('config')
                ? TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024
                : 128 * 1024 * 1024);
        $maxCells = max(1, $maxCells);
        $cells = 0;

        try {
            if ($extension === 'xlsx') {
                return $this->checkXlsxCellBudget($zip, $cells, $maxCells, $maxDecoded, $checkXmlEntities);
            }

            return $this->iterateZipEntries($zip, function (array $stat) use (
                $zip,
                $maxCells,
                $maxDecoded,
                $checkXmlEntities,
                &$cells,
            ): bool {
                $name = (string) $stat['name'];

                if ($name === 'content.xml'
                    && ! $this->countOdsCells($zip, $name, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                    return false;
                }

                return true;
            });
        } finally {
            $zip->close();
        }
    }

    /**
     * Reads workbook sheet names and visibility states from an `.xlsx` container without loading cells.
     *
     * @return list<array{name: string, state: string}>|null
     */
    public function listXlsxSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        return (new SpreadsheetSheetHeaderReader($this))->listXlsxSheetHeaders($path, $maxDecodedBytes, $checkXmlEntities);
    }

    /**
     * Reads table names and display flags from an `.ods` container without loading cells.
     *
     * @return list<array{name: string, state: string}>|null
     */
    public function listOdsSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        return (new SpreadsheetSheetHeaderReader($this))->listOdsSheetHeaders($path, $maxDecodedBytes, $checkXmlEntities);
    }

    /**
     * Reads workbook sheet names and visibility states from an `.xlsb` container (`xl/workbook.bin`) without loading cells.
     *
     * @return list<array{name: string, state: string}>|null
     */
    public function listXlsbSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        return (new SpreadsheetSheetHeaderReader($this))->listXlsbSheetHeaders($path, $maxDecodedBytes, $checkXmlEntities);
    }

    /** @internal */
    public function resolveMaxDecodedBytes(int $maxDecodedBytes = 0): int
    {
        if ($maxDecodedBytes > 0) {
            return $maxDecodedBytes;
        }

        return function_exists('app') && app()->bound('config')
            ? TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024
            : 128 * 1024 * 1024;
    }

    /**
     * Writes a copy of an `.xlsx` workbook with only the specified 0-based sheet indices visible and all others hidden.
     *
     * @param  list<int>  $eligibleIndices
     */
    public function filterXlsxSheetsForFallback(
        string $sourcePath,
        string $targetPath,
        array $eligibleIndices,
        int $maxDecodedBytes = 0,
    ): bool {
        if ($eligibleIndices === [] || str_contains($targetPath, '://')) {
            return false;
        }

        $realSource = $this->resolveSafeLocalPath($sourcePath);
        if ($realSource === null) {
            return false;
        }

        $zip = new ZipArchive;
        if (@$zip->open($realSource, ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $maxDecoded = $this->resolveMaxDecodedBytes($maxDecodedBytes);

        $workbookPath = null;
        $sanitizedPath = null;

        try {
            $workbook = $this->resolveWorkbookEntry($zip, $maxDecoded, checkXmlEntities: true);
            if (! $workbook['valid'] || $workbook['path'] === null) {
                return false;
            }

            $workbookPath = $workbook['path'];
            $sanitizedPath = $this->stageSanitizedXmlEntry($zip, $workbookPath, $maxDecoded, checkProhibitedXml: true);
            if ($sanitizedPath === null) {
                return false;
            }
        } finally {
            $zip->close();
        }

        $dom = new DOMDocument;
        $previousErrors = libxml_use_internal_errors(true);

        try {
            if (! $dom->load($sanitizedPath, LIBXML_NONET | LIBXML_COMPACT)) {
                return false;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
            @unlink($sanitizedPath);
        }

        $eligibleLookup = array_flip($eligibleIndices);
        $matched = 0;

        foreach ($dom->getElementsByTagNameNS('*', 'sheet') as $sheetNode) {
            if ($sheetNode->getAttribute('name') === '') {
                continue;
            }

            if (isset($eligibleLookup[$matched])) {
                $sheetNode->removeAttribute('state');
            } else {
                $sheetNode->setAttribute('state', 'hidden');
            }

            $matched++;
        }

        if ($matched === 0) {
            return false;
        }

        foreach ($dom->getElementsByTagNameNS('*', 'workbookView') as $viewNode) {
            if ($viewNode->hasAttribute('activeTab')) {
                $viewNode->setAttribute('activeTab', (string) $eligibleIndices[0]);
            }
        }

        $updatedXml = $dom->saveXML();
        if (! is_string($updatedXml) || $updatedXml === '' || ! @copy($realSource, $targetPath)) {
            return false;
        }

        $targetZip = new ZipArchive;
        if (@$targetZip->open($targetPath) !== true) {
            @unlink($targetPath);

            return false;
        }

        try {
            if (! $targetZip->addFromString($workbookPath, $updatedXml)) {
                @unlink($targetPath);

                return false;
            }
        } finally {
            $targetZip->close();
        }

        return true;
    }

    public static function runAcceptsSubprocess(
        string $realPath,
        string $checkXmlEntitiesRaw,
        string $maxEntriesRaw,
        string $maxDecodedRaw,
        string $maxRatioRaw,
        string $maxCellsRaw,
        string $outputJson,
    ): int {
        $guard = new self;
        $checkXmlEntities = $checkXmlEntitiesRaw === '1';
        $maxEntries = max(1, (int) $maxEntriesRaw);
        $maxDecoded = max(1, (int) $maxDecodedRaw);
        $maxRatio = max(1, (int) $maxRatioRaw);
        $maxCells = max(1, (int) $maxCellsRaw);

        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            file_put_contents($outputJson, json_encode(['accepted' => false], JSON_THROW_ON_ERROR));

            return 0;
        }

        try {
            $accepted = $guard->validateXlsxZip($zip, $checkXmlEntities, $maxEntries, $maxDecoded, $maxRatio, $maxCells);
            file_put_contents($outputJson, json_encode(['accepted' => $accepted], JSON_THROW_ON_ERROR));

            return 0;
        } finally {
            $zip->close();
        }
    }

    public static function runAssertSafeXmlSubprocess(
        string $realPath,
        string $maxEntriesRaw,
        string $maxDecodedRaw,
        string $maxRatioRaw,
        string $outputJson,
    ): int {
        $guard = new self;
        $maxEntries = max(1, (int) $maxEntriesRaw);
        $maxDecoded = max(1, (int) $maxDecodedRaw);
        $maxRatio = max(1, (int) $maxRatioRaw);

        try {
            $guard->assertSafeXmlEntriesInProcess($realPath, $maxEntries, $maxDecoded, $maxRatio);
            file_put_contents($outputJson, json_encode(['ok' => true], JSON_THROW_ON_ERROR));

            return 0;
        } catch (RuntimeException $exception) {
            file_put_contents($outputJson, json_encode([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        }
    }

    private function assertSafeXmlEntriesInProcess(string $realPath, int $maxEntries, int $maxDecoded, int $maxRatio): void
    {
        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Не удалось открыть ZIP-контейнер офисного документа.');
        }

        try {
            if ($zip->numFiles > $maxEntries) {
                throw new RuntimeException('Количество записей в ZIP-контейнере офисного документа превышает лимит.');
            }

            $decoded = 0;
            $compressed = 0;

            $this->iterateZipEntries($zip, function (array $stat) use ($zip, $maxDecoded, &$decoded, &$compressed): bool {
                $decoded += (int) $stat['size'];
                $compressed += (int) $stat['comp_size'];

                if ($decoded > $maxDecoded) {
                    throw new RuntimeException('Суммарный распакованный объём офисного документа превышает лимит размера.');
                }

                $name = (string) $stat['name'];
                if ($this->isXmlOrRels($name)
                    && ((int) $stat['size'] > $maxDecoded || $this->entryContainsProhibitedXml($zip, $name, $maxDecoded))) {
                    throw new RuntimeException("XML-запись {$name} недоступна, превышает лимит размера или содержит DOCTYPE/ENTITY.");
                }

                return true;
            }, throwOnStatFailure: true);

            if ($decoded > 0 && ($compressed <= 0 || $decoded / $compressed > $maxRatio)) {
                throw new RuntimeException('Коэффициент сжатия ZIP-контейнера офисного документа превышает допустимый лимит.');
            }
        } finally {
            $zip->close();
        }
    }

    private function validateXlsxZip(
        ZipArchive $zip,
        bool $checkXmlEntities,
        int $maxEntries,
        int $maxDecoded,
        int $maxRatio,
        int $maxCells,
    ): bool {
        if ($zip->numFiles > $maxEntries) {
            return false;
        }

        $decoded = 0;
        $compressed = 0;
        $cells = 0;

        $ok = $this->iterateZipEntries($zip, function (array $stat) use (
            $zip,
            $checkXmlEntities,
            $maxDecoded,
            $maxCells,
            &$decoded,
            &$compressed,
            &$cells,
        ): bool {
            $decoded += (int) $stat['size'];
            $compressed += (int) $stat['comp_size'];

            if ($decoded > $maxDecoded) {
                return false;
            }

            $name = (string) $stat['name'];
            if ($checkXmlEntities && $this->isXmlOrRels($name) && $this->entryContainsProhibitedXml($zip, $name, $maxDecoded)) {
                return false;
            }

            if ($name === 'content.xml'
                && ! $this->countOdsCells($zip, $name, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                return false;
            }

            return true;
        });

        if (! $ok || ($decoded > 0 && ($compressed <= 0 || $decoded / $compressed > $maxRatio))) {
            return false;
        }

        return $this->checkXlsxCellBudget($zip, $cells, $maxCells, $maxDecoded, $checkXmlEntities);
    }

    private function checkXlsxCellBudget(ZipArchive $zip, int &$cells, int $maxCells, int $maxDecoded, bool $checkXmlEntities): bool
    {
        $resolved = $this->resolveXlsxWorksheetEntries($zip, $maxDecoded, $checkXmlEntities);
        if (! $resolved['valid']) {
            return false;
        }

        if ($resolved['present']) {
            foreach ($resolved['entries'] as $entryName) {
                if (! $this->countWorksheetCells($zip, $entryName, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                    return false;
                }
            }

            return true;
        }

        return $this->iterateZipEntries($zip, function (array $stat) use (
            $zip,
            $maxCells,
            $maxDecoded,
            $checkXmlEntities,
            &$cells,
        ): bool {
            $name = (string) $stat['name'];
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) === 1
                && ! $this->countWorksheetCells($zip, $name, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                return false;
            }

            return true;
        });
    }

    /**
     * Resolves loadable worksheet ZIP entry paths from `workbook.xml` + `workbook.xml.rels`.
     *
     * @return array{present: bool, valid: bool, entries: list<string>}
     */
    private function resolveXlsxWorksheetEntries(ZipArchive $zip, int $maxDecoded, bool $checkXmlEntities): array
    {
        $workbook = $this->resolveWorkbookEntry($zip, $maxDecoded, $checkXmlEntities);
        if (! $workbook['valid']) {
            return ['present' => true, 'valid' => false, 'entries' => []];
        }

        if ($workbook['path'] === null) {
            return ['present' => false, 'valid' => true, 'entries' => []];
        }

        $workbookPath = $workbook['path'];

        /** @var list<string> $referencedRelIds */
        $referencedRelIds = [];
        $workbookOk = $this->withSanitizedXmlReader($zip, $workbookPath, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$referencedRelIds): bool {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return false;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'sheet') {
                    continue;
                }

                $rid = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                    ?? $reader->getAttributeNs('id', 'http://purl.oclc.org/ooxml/officeDocument/relationships')
                    ?? $reader->getAttribute('r:id')
                    ?? $reader->getAttribute('id');
                if (! is_string($rid) || $rid === '') {
                    return false;
                }

                $referencedRelIds[] = $rid;
            }

            return true;
        });

        if (! $workbookOk) {
            return ['present' => true, 'valid' => false, 'entries' => []];
        }

        $dir = dirname($workbookPath);
        $relsPath = ($dir === '.' ? '' : $dir.'/').'_rels/'.basename($workbookPath).'.rels';
        $actualRelsPath = $this->locateZipEntryCaseInsensitive($zip, $relsPath);
        if ($actualRelsPath === null) {
            if ($referencedRelIds !== []) {
                return ['present' => true, 'valid' => false, 'entries' => []];
            }

            return ['present' => false, 'valid' => true, 'entries' => []];
        }

        /** @var array<string, array{target: string, type: string, external: bool}> $relsById */
        $relsById = [];
        $relsOk = $this->withSanitizedXmlReader($zip, $actualRelsPath, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$relsById): bool {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return false;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship') {
                    continue;
                }

                $id = $reader->getAttribute('Id');
                $target = $reader->getAttribute('Target');
                $type = (string) ($reader->getAttribute('Type') ?? '');
                if (! is_string($id) || $id === '' || ! is_string($target) || $target === '') {
                    if (str_ends_with($type, '/worksheet') || str_ends_with($type, '/chartsheet')) {
                        return false;
                    }

                    continue;
                }

                $targetMode = strtolower((string) ($reader->getAttribute('TargetMode') ?? ''));
                $relsById[$id] = [
                    'target' => $target,
                    'type' => $type,
                    'external' => $targetMode === 'external' || ($targetMode !== '' && $targetMode !== 'internal'),
                ];
            }

            return true;
        });

        if (! $relsOk) {
            return ['present' => true, 'valid' => false, 'entries' => []];
        }

        $entries = [];
        $seen = [];
        $workbookBaseDir = $dir === '.' ? '' : $dir;

        foreach ($referencedRelIds as $rid) {
            if (! isset($relsById[$rid])) {
                return ['present' => true, 'valid' => false, 'entries' => []];
            }

            $rel = $relsById[$rid];
            if ($rel['type'] !== ''
                && ! str_ends_with($rel['type'], '/worksheet')
                && ! str_ends_with($rel['type'], '/chartsheet')) {
                return ['present' => true, 'valid' => false, 'entries' => []];
            }

            if (! $this->addWorksheetRelTarget($zip, $workbookBaseDir, $rel, $entries, $seen)) {
                return ['present' => true, 'valid' => false, 'entries' => []];
            }
        }

        foreach ($relsById as $rel) {
            if (str_ends_with($rel['type'], '/worksheet') || str_ends_with($rel['type'], '/chartsheet')) {
                if (! $this->addWorksheetRelTarget($zip, $workbookBaseDir, $rel, $entries, $seen, deduplicate: true)) {
                    return ['present' => true, 'valid' => false, 'entries' => []];
                }
            }
        }

        return ['present' => true, 'valid' => true, 'entries' => $entries];
    }

    /**
     * @param  array{target: string, type: string, external: bool}  $rel
     * @param  list<string>  $entries
     * @param  array<string, true>  $seen
     */
    private function addWorksheetRelTarget(
        ZipArchive $zip,
        string $workbookBaseDir,
        array $rel,
        array &$entries,
        array &$seen,
        bool $deduplicate = false,
    ): bool {
        if ($rel['external'] || $rel['target'] === '') {
            return false;
        }

        $resolved = $this->resolveZipRelativeTarget($workbookBaseDir, $rel['target']);
        if ($resolved === null) {
            return false;
        }

        $actual = $this->locateZipEntryCaseInsensitive($zip, $resolved);
        if ($actual === null) {
            return false;
        }

        if ($deduplicate && isset($seen[$actual])) {
            return true;
        }

        $seen[$actual] = true;
        $entries[] = $actual;

        return true;
    }

    /**
     * Resolves the workbook entry path from `_rels/.rels`, distinguishing invalid relationships from absent metadata.
     *
     * @internal
     *
     * @return array{present: bool, valid: bool, path: ?string}
     */
    public function resolveWorkbookEntry(
        ZipArchive $zip,
        int $maxDecoded,
        bool $checkXmlEntities,
        string $defaultPath = 'xl/workbook.xml',
    ): array {
        $relsRoot = $this->locateZipEntryCaseInsensitive($zip, '_rels/.rels');
        if ($relsRoot !== null) {
            $target = null;
            $ok = $this->withSanitizedXmlReader($zip, $relsRoot, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$target): bool {
                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::DOC_TYPE) {
                        return false;
                    }

                    if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship') {
                        continue;
                    }

                    $type = (string) ($reader->getAttribute('Type') ?? '');
                    if (! str_ends_with($type, '/officeDocument')) {
                        continue;
                    }

                    $targetMode = strtolower((string) ($reader->getAttribute('TargetMode') ?? ''));
                    if ($targetMode === 'external' || ($targetMode !== '' && $targetMode !== 'internal')) {
                        return false;
                    }

                    $candidate = $reader->getAttribute('Target');
                    if (! is_string($candidate) || $candidate === '') {
                        return false;
                    }

                    $target ??= $candidate;
                }

                return true;
            });

            if (! $ok) {
                return ['present' => true, 'valid' => false, 'path' => null];
            }

            if ($target !== null) {
                $resolved = $this->resolveZipRelativeTarget('', $target);
                if ($resolved === null) {
                    return ['present' => true, 'valid' => false, 'path' => null];
                }

                $actual = $this->locateZipEntryCaseInsensitive($zip, $resolved);
                if ($actual === null) {
                    return ['present' => true, 'valid' => false, 'path' => null];
                }

                return ['present' => true, 'valid' => true, 'path' => $actual];
            }
        }

        $defaultActual = $this->locateZipEntryCaseInsensitive($zip, $defaultPath);

        return $defaultActual !== null
            ? ['present' => true, 'valid' => true, 'path' => $defaultActual]
            : ['present' => false, 'valid' => true, 'path' => null];
    }

    private function resolveZipRelativeTarget(string $baseDir, string $target): ?string
    {
        $normalizedTarget = str_replace('\\', '/', trim($target));
        if ($normalizedTarget === '' || str_contains($normalizedTarget, '://') || str_contains($normalizedTarget, "\0")) {
            return null;
        }

        $rawPath = str_starts_with($normalizedTarget, '/')
            ? ltrim($normalizedTarget, '/')
            : ($baseDir !== '' ? $baseDir.'/'.$normalizedTarget : $normalizedTarget);

        $stack = [];
        foreach (explode('/', $rawPath) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($stack === []) {
                    return null;
                }

                array_pop($stack);

                continue;
            }

            $stack[] = $segment;
        }

        return $stack === [] ? null : implode('/', $stack);
    }

    private function locateZipEntryCaseInsensitive(ZipArchive $zip, string $path): ?string
    {
        $exact = $zip->locateName($path);
        if ($exact !== false) {
            $name = $zip->getNameIndex($exact);

            return is_string($name) ? $name : $path;
        }

        $nocase = $zip->locateName($path, ZipArchive::FL_NOCASE);
        if ($nocase !== false) {
            $name = $zip->getNameIndex($nocase);

            return is_string($name) ? $name : $path;
        }

        return null;
    }

    /**
     * @param  callable(array{name: string, index: int, crc: int, size: int, mtime: int, comp_size: int, comp_method: int, encryption_method: int}): bool  $visitor
     */
    private function iterateZipEntries(ZipArchive $zip, callable $visitor, bool $throwOnStatFailure = false): bool
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                if ($throwOnStatFailure) {
                    throw new RuntimeException('Не удалось прочитать метаданные ZIP-контейнера офисного документа.');
                }

                return false;
            }

            if (! $visitor($stat)) {
                return false;
            }
        }

        return true;
    }

    private function countWorksheetCells(ZipArchive $zip, string $name, int &$cells, int $maxCells, int $maxDecoded, bool $checkXmlEntities): bool
    {
        return $this->withSanitizedXmlReader($zip, $name, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$cells, $maxCells): bool {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return false;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'row' && ! self::validColumnSpans($reader->getAttribute('spans'))) {
                    return false;
                }
                if ($reader->localName === 'c' && ++$cells > $maxCells) {
                    return false;
                }
            }

            return true;
        });
    }

    private static function validColumnSpans(?string $spans): bool
    {
        if ($spans === null) {
            return true;
        }
        if (strlen($spans) > self::MAX_COLUMNS * 12) {
            return false;
        }
        $ranges = preg_split('/\s+/', trim($spans));
        if ($ranges === false || count($ranges) > self::MAX_COLUMNS) {
            return false;
        }
        foreach ($ranges as $range) {
            if (! preg_match('/^([1-9][0-9]{0,4}):([1-9][0-9]{0,4})$/D', $range, $match)
                || (int) $match[1] > (int) $match[2] || (int) $match[2] > self::MAX_COLUMNS) {
                return false;
            }
        }

        return true;
    }

    private function countOdsCells(ZipArchive $zip, string $name, int &$cells, int $maxCells, int $maxDecoded, bool $checkXmlEntities): bool
    {
        return $this->withSanitizedXmlReader($zip, $name, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$cells, $maxCells): bool {
            $rowRepeat = 1;
            $spaces = 0;
            $textNs = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
            $tableNs = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return false;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'table-row') {
                    $rowRepeat = 1;

                    continue;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if ($reader->localName === 'table-row') {
                    $spaces = 0;
                    $attr = $reader->getAttribute('table:number-rows-repeated')
                        ?? $reader->getAttributeNs('number-rows-repeated', $tableNs);
                    $rowRepeat = $reader->isEmptyElement ? 1 : max(1, (int) ($attr ?? 1));

                    continue;
                }

                if ($reader->localName === 's') {
                    $count = $reader->getAttribute('text:c') ?? $reader->getAttributeNs('c', $textNs) ?? '1';
                    if (! preg_match('/^[1-9][0-9]{0,4}$/D', $count) || (int) $count > self::MAX_SPACES_PER_ROW - $spaces) {
                        return false;
                    }
                    $spaces += (int) $count;
                }

                if ($reader->localName === 'table-cell' || $reader->localName === 'covered-table-cell') {
                    $attr = $reader->getAttribute('table:number-columns-repeated')
                        ?? $reader->getAttributeNs('number-columns-repeated', $tableNs);
                    $colRepeat = max(1, (int) ($attr ?? 1));

                    if ($rowRepeat > $maxCells || $colRepeat > $maxCells) {
                        return false;
                    }

                    $delta = $rowRepeat * $colRepeat;
                    if ($delta > $maxCells - $cells) {
                        return false;
                    }
                    $cells += $delta;
                }
            }

            return true;
        });
    }

    /** @param Closure(XMLReader): bool $consumer */
    /**
     * @internal
     *
     * @param  Closure(XMLReader): bool  $consumer
     */
    public function withSanitizedXmlReader(ZipArchive $zip, string $name, int $maxDecoded, bool $checkXmlEntities, Closure $consumer): bool
    {
        $sanitizedXml = $this->stageSanitizedXmlEntry($zip, $name, $maxDecoded, $checkXmlEntities);
        if ($sanitizedXml === null) {
            return false;
        }

        $reader = new XMLReader;
        if (! $reader->open($sanitizedXml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            @unlink($sanitizedXml);

            return false;
        }

        try {
            return $consumer($reader);
        } finally {
            $reader->close();
            @unlink($sanitizedXml);
        }
    }

    private function stageSanitizedXmlEntry(ZipArchive $zip, string $name, int $maxBytes, bool $checkProhibitedXml): ?string
    {
        $tempPath = PipelineTemporaryFile::create(prefix: 'xml_preflight_', extension: 'xml');
        $sink = @fopen($tempPath, 'wb');
        if (! is_resource($sink)) {
            @unlink($tempPath);

            return null;
        }

        $ok = false;

        try {
            $ok = $this->scanEntryStream(
                zip: $zip,
                name: $name,
                maxBytes: $maxBytes,
                checkProhibitedXml: $checkProhibitedXml,
                onChunk: static fn (string $chunk): bool => fwrite($sink, $chunk) === strlen($chunk),
            );
        } finally {
            fclose($sink);
            if (! $ok) {
                @unlink($tempPath);
            }
        }

        return $ok ? $tempPath : null;
    }

    private function isXmlOrRels(string $name): bool
    {
        return preg_match('/\.(?:xml|rels)$/i', $name) === 1;
    }

    private function entryContainsProhibitedXml(ZipArchive $zip, string $name, int $maxBytes): bool
    {
        return ! $this->scanEntryStream(zip: $zip, name: $name, maxBytes: $maxBytes, checkProhibitedXml: true);
    }

    /** @param (Closure(string): bool)|null $onChunk */
    /**
     * @internal
     *
     * @param  (Closure(string): bool)|null  $onChunk
     */
    public function scanEntryStream(ZipArchive $zip, string $name, int $maxBytes, bool $checkProhibitedXml, ?Closure $onChunk = null): bool
    {
        $stream = @$zip->getStream($name);
        if (! is_resource($stream)) {
            return false;
        }

        try {
            $read = 0;
            $tail = '';
            $firstChunk = true;

            while (($remaining = $maxBytes - $read) > 0 && ! feof($stream)) {
                $chunk = @fread($stream, min(65536, $remaining));
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    return feof($stream);
                }

                $read += strlen($chunk);
                if ($checkProhibitedXml) {
                    $window = $tail.$chunk;
                    $normalized = str_replace("\x00", '', $window);

                    if ($firstChunk && $this->hasProhibitedXmlEncoding($chunk)) {
                        return false;
                    }

                    $firstChunk = false;

                    if (str_contains($window, "\x1B") || stripos($normalized, '+ADw-') !== false
                        || stripos($normalized, '<!doctype') !== false || stripos($normalized, '<!entity') !== false) {
                        return false;
                    }

                    $tail = substr($window, -64);
                }

                if ($onChunk !== null && ! $onChunk($chunk)) {
                    return false;
                }
            }

            // A full final chunk may leave EOF unset even when the entry fits exactly.
            if ($read >= $maxBytes && ! feof($stream)) {
                return @fread($stream, 1) === '' && feof($stream);
            }

            return true;
        } finally {
            fclose($stream);
        }
    }

    /** @internal */
    public function resolveSafeLocalPath(string $path): ?string
    {
        if (str_contains($path, '://')) {
            return null;
        }

        $realPath = realpath($path);

        return $realPath !== false && is_file($realPath) ? $realPath : null;
    }

    private function hasProhibitedXmlEncoding(string $chunk): bool
    {
        $prologue = ltrim(str_replace("\x00", '', $chunk), "\xEF\xBB\xBF\xFF\xFE");

        if (! str_starts_with($prologue, '<?xml')) {
            return false;
        }

        if (preg_match('/\A<\?xml\b(.*?)\?>/si', $prologue, $declaration) !== 1) {
            return true;
        }

        if (preg_match('/\bencoding\s*=\s*(["\'])(.*?)\1/i', $declaration[1], $encoding) !== 1) {
            return false;
        }

        return ! in_array(strtoupper($encoding[2]), [
            'UTF-8', 'UTF-16', 'UTF-16LE', 'UTF-16BE', 'WINDOWS-1251', 'CP1251',
        ], true);
    }

    private function tools(): BoundedToolProcess
    {
        return $this->tools ?? new BoundedToolProcess;
    }
}
