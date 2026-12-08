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
use RuntimeException;
use XMLReader;
use ZipArchive;

/** Rejects unsafe XML in office ZIP containers inside a bounded subprocess before readers open them. */
final class XlsxResourceGuard
{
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

                    $tools->run(
                        command: [
                            PHP_BINARY,
                            '-d', 'allow_url_fopen=0',
                            '-d', 'memory_limit=256M',
                            '-r', $script,
                            '--',
                            base_path('vendor/autoload.php'),
                            $source,
                            $checkXmlEntities ? '1' : '0',
                            (string) $maxEntries,
                            (string) $maxDecoded,
                            (string) $maxRatio,
                            (string) $maxCells,
                            $outputJson,
                        ],
                        directory: $directory,
                        execution: null,
                        deadline: $deadline,
                        tmpBytes: max(4_194_304, $maxDecoded + 2_097_152),
                        inputPath: $source,
                        maxOutputBytes: 1_048_576,
                        reportStderr: true,
                        roDirs: [base_path('app'), base_path('vendor')],
                    );

                    if (! is_file($outputJson) || is_link($outputJson)) {
                        return false;
                    }

                    $decoded = json_decode((string) file_get_contents($outputJson), true);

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

                $tools->run(
                    command: [
                        PHP_BINARY,
                        '-d', 'allow_url_fopen=0',
                        '-d', 'memory_limit=256M',
                        '-r', $script,
                        '--',
                        base_path('vendor/autoload.php'),
                        $source,
                        (string) $maxEntries,
                        (string) $maxDecoded,
                        (string) $maxRatio,
                        $outputJson,
                    ],
                    directory: $directory,
                    execution: null,
                    deadline: $deadline,
                    tmpBytes: 33_554_432,
                    inputPath: $source,
                    maxOutputBytes: 1_048_576,
                    reportStderr: true,
                    roDirs: [base_path('app'), base_path('vendor')],
                );

                if (! is_file($outputJson) || is_link($outputJson)) {
                    throw new RuntimeException('Не удалось проверить XML-записи офисного документа.');
                }

                $decoded = json_decode((string) file_get_contents($outputJson), true);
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

            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) === 1
                && ! $this->countWorksheetCells($zip, $name, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                return false;
            }

            if ($name === 'content.xml'
                && ! $this->countOdsCells($zip, $name, $cells, $maxCells, $maxDecoded, $checkXmlEntities)) {
                return false;
            }

            return true;
        });

        return $ok && ($decoded === 0 || ($compressed > 0 && $decoded / $compressed <= $maxRatio));
    }

    /**
     * @param  callable(array<string, int|string>): bool  $visitor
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

                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c' && ++$cells > $maxCells) {
                    return false;
                }
            }

            return true;
        });
    }

    private function countOdsCells(ZipArchive $zip, string $name, int &$cells, int $maxCells, int $maxDecoded, bool $checkXmlEntities): bool
    {
        return $this->withSanitizedXmlReader($zip, $name, $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$cells, $maxCells): bool {
            $rowRepeat = 1;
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
                    $attr = $reader->getAttribute('table:number-rows-repeated')
                        ?? $reader->getAttributeNs('number-rows-repeated', $tableNs);
                    $rowRepeat = $reader->isEmptyElement ? 1 : max(1, (int) ($attr ?? 1));

                    continue;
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
    private function withSanitizedXmlReader(ZipArchive $zip, string $name, int $maxDecoded, bool $checkXmlEntities, Closure $consumer): bool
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
    private function scanEntryStream(ZipArchive $zip, string $name, int $maxBytes, bool $checkProhibitedXml, ?Closure $onChunk = null): bool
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

    private function resolveSafeLocalPath(string $path): ?string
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
