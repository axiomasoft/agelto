<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;
use Closure;
use RuntimeException;
use ZipArchive;

final readonly class ZipArchiveAdapter implements ArchiveFormatAdapter
{
    public function __construct(
        private ?BoundedToolProcess $tools = null,
    ) {}

    public function format(): string
    {
        return 'zip';
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);

        $tools = $this->tools();
        $deadline = Monotonic::seconds() + $this->timeout($deadlineAt);

        try {
            $source = $tools->inputPath($archivePath);
        } catch (ToolFailed $exception) {
            throw new ArchiveUnsupportedException("не удалось открыть ZIP-архив: {$archivePath}", previous: $exception);
        }

        return $tools->inWorkspace(
            prefix: 'zip_list_',
            operation: function (string $directory) use ($tools, $source, $archivePath, $deadline, $deadlineAt, $maxEntries, $execution, $workspaceDirectory): array {
                $outputJson = $directory.'/entries.json';
                $script = 'require $argv[1]; exit(\\App\\Services\\Procurement\\Prepare\\Archive\\ZipArchiveAdapter::runListSubprocess($argv[2], $argv[3], $argv[4]));';

                try {
                    (new IsolatedPhpRunner($tools))->run(
                        script: $script,
                        arguments: [
                            $source,
                            $maxEntries === null ? '' : (string) $maxEntries,
                            $outputJson,
                        ],
                        directory: $directory,
                        deadline: $deadline,
                        execution: $execution,
                        tmpBytes: 33_554_432,
                        inputPath: $source,
                        maxOutputBytes: 1_048_576,
                        reportStderr: true,
                        activeDirectory: $workspaceDirectory,
                    );
                } catch (ToolCleanupUnconfirmed|ToolUnavailable|LeaseLost $exception) {
                    throw $exception;
                } catch (ToolFailed $exception) {
                    throw $this->mapSubprocessFailure($exception, $deadlineAt, "не удалось открыть ZIP-архив: {$archivePath}");
                }

                $decoded = $this->readSubprocessPayload($outputJson, "ZIP metadata неполна: {$archivePath}");
                if (($decoded['ok'] ?? false) !== true) {
                    throw $this->decodeSubprocessException($decoded);
                }

                $rawEntries = $decoded['entries'] ?? null;
                if (! is_array($rawEntries)) {
                    throw new ArchiveUnsupportedException('ZIP metadata неполна');
                }

                $entries = [];
                foreach ($rawEntries as $row) {
                    if (! is_array($row)) {
                        throw new ArchiveUnsupportedException('ZIP metadata неполна');
                    }

                    $path = is_string($row['path_b64'] ?? null) ? base64_decode($row['path_b64'], true) : false;
                    $rawPath = is_string($row['raw_path_b64'] ?? null) ? base64_decode($row['raw_path_b64'], true) : null;
                    if (! is_string($path) || $rawPath === false) {
                        throw new ArchiveUnsupportedException('ZIP metadata неполна');
                    }

                    $entries[] = new ArchiveEntry(
                        path: $path,
                        declaredSize: ArchiveAdapterSupport::nonNegativeInt($row['declaredSize'] ?? null, 'ZIP size'),
                        compressedSize: ArchiveAdapterSupport::nonNegativeInt($row['compressedSize'] ?? null, 'ZIP compressed size'),
                        isDirectory: (bool) ($row['isDirectory'] ?? false),
                        isEncrypted: (bool) ($row['isEncrypted'] ?? false),
                        type: is_string($row['type'] ?? null) ? $row['type'] : 'file',
                        rawPath: $rawPath,
                        entryIndex: is_int($row['entryIndex'] ?? null) ? $row['entryIndex'] : null,
                    );
                }

                return $entries;
            },
        );
    }

    public function extractEntry(
        string $archivePath,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        $this->extractViaSubprocess(
            archivePath: $archivePath,
            entry: $entry,
            targetPath: $targetPath,
            budget: $budget,
            totalBytes: $totalBytes,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
    }

    /**
     * Extracts requested entries on demand through bounded ZIP subprocesses.
     *
     * @param  list<ArchiveEntry>  $entries
     * @param  Closure(ArchiveEntry, Closure(string): void): void  $onEntry
     */
    public function extractEntries(
        string $archivePath,
        array $entries,
        Closure $onEntry,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        if ($entries === []) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry->isDirectory) {
                continue;
            }
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $onEntry($entry, function (string $targetPath) use ($archivePath, $entry, $budget, &$totalBytes, $deadlineAt, $workspaceDirectory, $execution): void {
                $this->extractViaSubprocess(
                    archivePath: $archivePath,
                    entry: $entry,
                    targetPath: $targetPath,
                    budget: $budget,
                    totalBytes: $totalBytes,
                    deadlineAt: $deadlineAt,
                    workspaceDirectory: $workspaceDirectory,
                    execution: $execution,
                );
            });
        }
    }

    public static function runListSubprocess(string $archivePath, string $maxEntriesRaw, string $outputJson): int
    {
        $maxEntries = $maxEntriesRaw !== '' && ctype_digit($maxEntriesRaw) ? (int) $maxEntriesRaw : null;

        try {
            $adapter = new self;
            $entries = $adapter->listEntriesInProcess($archivePath, $maxEntries);
            $encoded = array_map(static fn (ArchiveEntry $entry): array => [
                'path_b64' => base64_encode($entry->path),
                'declaredSize' => $entry->declaredSize,
                'compressedSize' => $entry->compressedSize,
                'isDirectory' => $entry->isDirectory,
                'isEncrypted' => $entry->isEncrypted,
                'type' => $entry->type,
                'raw_path_b64' => $entry->rawPath !== null ? base64_encode($entry->rawPath) : null,
                'entryIndex' => $entry->entryIndex,
            ], $entries);

            file_put_contents($outputJson, json_encode(['ok' => true, 'entries' => $encoded], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchiveValidationException $exception) {
            file_put_contents($outputJson, json_encode([
                'ok' => false,
                'error_type' => 'validation',
                'violation' => $exception->violation->value,
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchivePasswordProtectedException $exception) {
            file_put_contents($outputJson, json_encode([
                'ok' => false,
                'error_type' => 'password_protected',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchiveUnsupportedException $exception) {
            file_put_contents($outputJson, json_encode([
                'ok' => false,
                'error_type' => 'unsupported',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        }
    }

    public static function runExtractSubprocess(
        string $archivePath,
        string $entrySpecJson,
        string $stagedOutput,
        string $metaJson,
    ): int {
        try {
            $spec = json_decode((string) file_get_contents($entrySpecJson), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($spec)) {
                throw new ArchiveUnsupportedException('некорректная спецификация ZIP entry');
            }

            $entryPath = is_string($spec['path_b64'] ?? null) ? base64_decode($spec['path_b64'], true) : false;
            $rawPath = is_string($spec['raw_path_b64'] ?? null) ? base64_decode($spec['raw_path_b64'], true) : null;
            if (! is_string($entryPath) || $rawPath === false) {
                throw new ArchiveUnsupportedException('некорректный путь ZIP entry');
            }

            $entry = new ArchiveEntry(
                path: $entryPath,
                declaredSize: ArchiveAdapterSupport::nonNegativeInt($spec['declaredSize'] ?? null, 'ZIP size'),
                compressedSize: is_int($spec['compressedSize'] ?? null) ? $spec['compressedSize'] : null,
                isDirectory: (bool) ($spec['isDirectory'] ?? false),
                isEncrypted: (bool) ($spec['isEncrypted'] ?? false),
                type: is_string($spec['type'] ?? null) ? $spec['type'] : 'file',
                rawPath: $rawPath,
                entryIndex: is_int($spec['entryIndex'] ?? null) ? $spec['entryIndex'] : null,
            );

            $budget = new ArchiveBudget(
                maxDepth: max(1, is_int($spec['maxDepth'] ?? null) ? $spec['maxDepth'] : 1),
                maxEntries: max(1, is_int($spec['maxEntries'] ?? null) ? $spec['maxEntries'] : 1),
                maxEntryBytes: max(0, is_int($spec['maxEntryBytes'] ?? null) ? $spec['maxEntryBytes'] : 0),
                maxTotalBytes: max(0, is_int($spec['remainingBytes'] ?? null) ? $spec['remainingBytes'] : 0),
                maxCompressionRatio: max(1, is_int($spec['maxCompressionRatio'] ?? null) ? $spec['maxCompressionRatio'] : 1),
                maxPathLength: max(1, is_int($spec['maxPathLength'] ?? null) ? $spec['maxPathLength'] : 1),
            );

            $adapter = new self;
            $zip = $adapter->openArchive($archivePath);
            $extractedBytes = 0;

            try {
                $adapter->extractFromOpenArchive($zip, $entry, $stagedOutput, $budget, $extractedBytes, null);
            } finally {
                $zip->close();
            }

            file_put_contents($metaJson, json_encode(['ok' => true, 'bytes' => $extractedBytes], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchiveValidationException $exception) {
            file_put_contents($metaJson, json_encode([
                'ok' => false,
                'error_type' => 'validation',
                'violation' => $exception->violation->value,
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchivePasswordProtectedException $exception) {
            file_put_contents($metaJson, json_encode([
                'ok' => false,
                'error_type' => 'password_protected',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        } catch (ArchiveUnsupportedException $exception) {
            file_put_contents($metaJson, json_encode([
                'ok' => false,
                'error_type' => 'unsupported',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR));

            return 0;
        }
    }

    private function extractViaSubprocess(
        string $archivePath,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt,
        ?string $workspaceDirectory,
        ?ExecutionContext $execution,
    ): void {
        ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);

        if (file_exists($targetPath) || is_link($targetPath)) {
            throw new RuntimeException("не удалось создать временный файл entry: {$targetPath}");
        }

        $remainingBytes = max(0, $budget->maxTotalBytes - $totalBytes);
        $limit = min($entry->declaredSize, $budget->maxEntryBytes, $remainingBytes);
        $tools = $this->tools();
        $deadline = Monotonic::seconds() + $this->timeout($deadlineAt);

        try {
            $source = $tools->inputPath($archivePath);
        } catch (ToolFailed $exception) {
            throw new ArchiveUnsupportedException("не удалось открыть ZIP-архив: {$archivePath}", previous: $exception);
        }

        $extractedBytes = $tools->inWorkspace(
            prefix: 'zip_extract_',
            operation: function (string $directory) use ($tools, $source, $archivePath, $entry, $targetPath, $budget, $remainingBytes, $limit, $deadline, $deadlineAt, $workspaceDirectory, $execution): int {
                $specJson = $directory.'/spec.json';
                $stagedOutput = $directory.'/entry.bin';
                $metaJson = $directory.'/meta.json';

                file_put_contents($specJson, json_encode([
                    'path_b64' => base64_encode($entry->path),
                    'raw_path_b64' => $entry->rawPath !== null ? base64_encode($entry->rawPath) : null,
                    'declaredSize' => $entry->declaredSize,
                    'compressedSize' => $entry->compressedSize,
                    'isDirectory' => $entry->isDirectory,
                    'isEncrypted' => $entry->isEncrypted,
                    'type' => $entry->type,
                    'entryIndex' => $entry->entryIndex,
                    'maxDepth' => $budget->maxDepth,
                    'maxEntries' => $budget->maxEntries,
                    'maxEntryBytes' => $budget->maxEntryBytes,
                    'remainingBytes' => $remainingBytes,
                    'maxCompressionRatio' => $budget->maxCompressionRatio,
                    'maxPathLength' => $budget->maxPathLength,
                ], JSON_THROW_ON_ERROR));

                $script = 'require $argv[1]; exit(\\App\\Services\\Procurement\\Prepare\\Archive\\ZipArchiveAdapter::runExtractSubprocess($argv[2], $argv[3], $argv[4], $argv[5]));';

                try {
                    (new IsolatedPhpRunner($tools))->run(
                        script: $script,
                        arguments: [
                            $source,
                            $specJson,
                            $stagedOutput,
                            $metaJson,
                        ],
                        directory: $directory,
                        deadline: $deadline,
                        execution: $execution,
                        tmpBytes: max(4_194_304, $limit + 2_097_152),
                        inputPath: $source,
                        maxOutputBytes: 1_048_576,
                        reportStderr: true,
                        activeDirectory: $workspaceDirectory,
                    );
                } catch (ToolCleanupUnconfirmed|ToolUnavailable|LeaseLost $exception) {
                    throw $exception;
                } catch (ToolFailed $exception) {
                    throw $this->mapSubprocessFailure($exception, $deadlineAt, "не удалось открыть ZIP-архив: {$archivePath}");
                }

                $meta = $this->readSubprocessPayload($metaJson, "не удалось открыть ZIP entry: {$entry->path}");
                if (($meta['ok'] ?? false) !== true) {
                    throw $this->decodeSubprocessException($meta);
                }

                $extracted = $meta['bytes'] ?? null;
                if (! is_int($extracted) || $extracted < 0 || ! is_file($stagedOutput)) {
                    throw new ArchiveUnsupportedException("не удалось открыть ZIP entry: {$entry->path}");
                }

                $tools->copyOutput($stagedOutput, $targetPath);

                return $extracted;
            },
        );

        $totalBytes += $extractedBytes;
    }

    /** @return list<ArchiveEntry> */
    private function listEntriesInProcess(string $archivePath, ?int $maxEntries = null): array
    {
        $zip = $this->openArchive($archivePath);

        try {
            if ($maxEntries !== null && $zip->numFiles > $maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
            }

            $centralEntries = $this->readCentralDirectoryEntries($archivePath, $zip->numFiles);
            $rawItems = [];
            $legacyRawNames = [];
            $dosCreator = false;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index, ZipArchive::FL_ENC_RAW);
                if ($stat === false) {
                    throw new ArchiveUnsupportedException('ZIP metadata неполна');
                }

                $opsys = 0;
                $attributes = 0;
                $hasExternalAttrs = $zip->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_ENC_RAW);

                $rawName = ArchiveAdapterSupport::requiredString($stat['name'], 'ZIP name');
                $cd = $centralEntries[$index] ?? null;
                $creatorOs = $cd !== null ? $cd['creator_os'] : ($hasExternalAttrs ? $opsys : null);
                $utf8Bit11 = $cd !== null
                    ? $cd['utf8_flag']
                    : (static function () use ($zip, $index, $rawName): bool {
                        $defaultName = $zip->getNameIndex($index);

                        return is_string($defaultName) && $defaultName === $rawName && mb_check_encoding($rawName, 'UTF-8');
                    })();
                $unicodePath = $cd !== null && $cd['raw_name'] === $rawName ? $cd['unicode_path'] : null;

                $authoritativeUtf8 = ($utf8Bit11 && mb_check_encoding($rawName, 'UTF-8')) || $unicodePath !== null;
                if (! $authoritativeUtf8 && preg_match('/[\x80-\xFF]/', $rawName) === 1) {
                    $legacyRawNames[] = $rawName;
                    if ($creatorOs === ZipArchive::OPSYS_DOS) {
                        $dosCreator = true;
                    }
                }

                $rawItems[] = [
                    'index' => $index,
                    'stat' => $stat,
                    'opsys' => $opsys,
                    'attributes' => $attributes,
                    'hasExternalAttrs' => $hasExternalAttrs,
                    'rawName' => $rawName,
                    'utf8Bit11' => $utf8Bit11,
                    'unicodePath' => $unicodePath,
                ];
            }

            $preferredEncoding = $legacyRawNames !== []
                ? ArchiveAdapterSupport::voteLegacyEncoding($legacyRawNames, $dosCreator)
                : 'Windows-1251';

            $entries = [];
            foreach ($rawItems as $item) {
                $rawName = $item['rawName'];
                $name = $this->resolveEntryName(
                    rawName: $rawName,
                    utf8Bit11: $item['utf8Bit11'],
                    unicodePath: $item['unicodePath'],
                    preferredEncoding: $preferredEncoding,
                );
                $stat = $item['stat'];
                $opsys = $item['opsys'];
                $attributes = $item['attributes'];
                $hasExternalAttrs = $item['hasExternalAttrs'];

                // Interpret Unix st_mode bits strictly when opsys is OPSYS_UNIX; Windows/DOS external
                // attributes store MS-DOS flags (and arbitrary upper bits) that are not Unix file modes.
                $unixMode = ($hasExternalAttrs && $opsys === ZipArchive::OPSYS_UNIX && is_int($attributes))
                    ? (($attributes >> 16) & 0170000)
                    : 0;
                $dosDirectory = $hasExternalAttrs
                    && in_array($opsys, [ZipArchive::OPSYS_DOS, ZipArchive::OPSYS_WINDOWS_NTFS], true)
                    && is_int($attributes)
                    && (($attributes & 0x10) === 0x10);
                $isDirectory = str_ends_with($name, '/') || str_ends_with($name, '\\') || $unixMode === 0040000 || $dosDirectory;
                $type = match ($unixMode) {
                    0, 0100000, 0040000 => $isDirectory ? 'directory' : 'file',
                    0120000 => 'symlink',
                    default => 'special',
                };

                $entries[] = new ArchiveEntry(
                    path: $name,
                    declaredSize: ArchiveAdapterSupport::nonNegativeInt($stat['size'], 'ZIP size'),
                    compressedSize: ArchiveAdapterSupport::nonNegativeInt($stat['comp_size'], 'ZIP compressed size'),
                    isDirectory: $isDirectory,
                    isEncrypted: $stat['encryption_method'] !== ZipArchive::EM_NONE,
                    type: $type,
                    rawPath: $rawName,
                    entryIndex: $item['index'],
                );
            }

            return $entries;
        } finally {
            $zip->close();
        }
    }

    private function extractFromOpenArchive(
        ZipArchive $zip,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt,
    ): void {
        $index = $entry->entryIndex ?? $this->findEntryIndex($zip, $entry->path);
        $input = $index !== null
            ? $zip->getStreamIndex($index)
            : $zip->getStream($entry->rawPath ?? $entry->path);

        if ($input === false) {
            throw new ArchiveUnsupportedException("не удалось открыть ZIP entry: {$entry->path}");
        }

        try {
            ArchiveAdapterSupport::copyBounded($input, $targetPath, $entry, $budget, $totalBytes, $deadlineAt);
        } finally {
            fclose($input);
        }
    }

    private function openArchive(string $archivePath): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new ArchiveUnsupportedException("не удалось открыть ZIP-архив: {$archivePath}");
        }

        return $zip;
    }

    private function findEntryIndex(ZipArchive $zip, string $entryPath): ?int
    {
        $normalizedTarget = rtrim(str_replace('\\', '/', $entryPath), '/');

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, ZipArchive::FL_ENC_RAW);
            if (! is_array($stat) || $stat['name'] === '') {
                continue;
            }

            $rawName = $stat['name'];
            $defaultName = $zip->getNameIndex($index);
            $utf8Flag = is_string($defaultName) && $defaultName === $rawName && mb_check_encoding($rawName, 'UTF-8');
            $decoded = ArchiveAdapterSupport::decodeEntryName($rawName, $utf8Flag);
            if ($decoded === $entryPath || rtrim(str_replace('\\', '/', $decoded), '/') === $normalizedTarget) {
                return $index;
            }
        }

        return null;
    }

    private function resolveEntryName(string $rawName, bool $utf8Bit11, ?string $unicodePath, string $preferredEncoding): string
    {
        if ($utf8Bit11 && mb_check_encoding($rawName, 'UTF-8')) {
            return $rawName;
        }
        if ($unicodePath !== null && mb_check_encoding($unicodePath, 'UTF-8')) {
            return $unicodePath;
        }

        return ArchiveAdapterSupport::decodeEntryName($rawName, false, $preferredEncoding);
    }

    /**
     * Reads ZIP Central Directory headers for bit-11 UTF-8 flag, Info-ZIP 0x7075 Unicode Path,
     * and creator OS without allocating extra memory beyond the bounded entry count.
     *
     * @return list<array{creator_os: int, utf8_flag: bool, raw_name: string, unicode_path: ?string}>
     */
    private function readCentralDirectoryEntries(string $archivePath, int $expectedEntries): array
    {
        if ($expectedEntries <= 0) {
            return [];
        }
        $fileSize = @filesize($archivePath);
        if (! is_int($fileSize) || $fileSize < 22) {
            return [];
        }
        $fh = @fopen($archivePath, 'rb');
        if (! is_resource($fh)) {
            return [];
        }

        try {
            $tailLen = min($fileSize, 65535 + 22);
            if (fseek($fh, $fileSize - $tailLen, SEEK_SET) !== 0) {
                return [];
            }
            $tail = fread($fh, $tailLen);
            if (! is_string($tail)) {
                return [];
            }

            $eocdPos = $this->findEocdOffset($tail);
            if ($eocdPos === null) {
                return [];
            }
            $eocd = unpack('Vsig/vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset/vcomment_len', substr($tail, $eocdPos, 22));
            if (! is_array($eocd)) {
                return [];
            }

            $cdOffset = $this->unpackInt($eocd, 'cd_offset');
            $cdSize = $this->unpackInt($eocd, 'cd_size');
            if ($cdOffset === 0xFFFFFFFF || $cdSize === 0xFFFFFFFF) {
                $zip64 = $this->readZip64CentralDirectory($fh, $fileSize - $tailLen + $eocdPos);
                if ($zip64 === null) {
                    return [];
                }
                [$cdOffset, $cdSize] = $zip64;
            }

            if ($cdOffset < 0 || $cdSize <= 0 || $cdOffset + $cdSize > $fileSize || $cdSize > 32 * 1024 * 1024) {
                return [];
            }
            if (fseek($fh, $cdOffset, SEEK_SET) !== 0) {
                return [];
            }
            $cdData = fread($fh, $cdSize);
            if (! is_string($cdData) || strlen($cdData) !== $cdSize) {
                return [];
            }

            $entries = [];
            $offset = 0;
            $len = strlen($cdData);
            while ($offset + 46 <= $len && count($entries) < $expectedEntries) {
                if (substr($cdData, $offset, 4) !== "PK\x01\x02") {
                    return [];
                }
                $hdr = unpack('vver_made/vver_need/vflags/vcomp/vmtime/vmdate/Vcrc/Vcomp_size/Vuncomp_size/vname_len/vextra_len/vcomment_len', substr($cdData, $offset + 4, 30));
                if (! is_array($hdr)) {
                    return [];
                }
                $nameLen = $this->unpackInt($hdr, 'name_len');
                $extraLen = $this->unpackInt($hdr, 'extra_len');
                $commentLen = $this->unpackInt($hdr, 'comment_len');
                $entryEnd = $offset + 46 + $nameLen + $extraLen + $commentLen;
                if ($entryEnd > $len) {
                    return [];
                }

                $rawName = substr($cdData, $offset + 46, $nameLen);
                $extra = substr($cdData, $offset + 46 + $nameLen, $extraLen);
                $entries[] = [
                    'creator_os' => ($this->unpackInt($hdr, 'ver_made') >> 8) & 0xFF,
                    'utf8_flag' => ($this->unpackInt($hdr, 'flags') & 0x0800) !== 0,
                    'raw_name' => $rawName,
                    'unicode_path' => $this->extractInfoZipUnicodePath($extra, $rawName),
                ];
                $offset = $entryEnd;
            }

            return count($entries) === $expectedEntries ? $entries : [];
        } finally {
            fclose($fh);
        }
    }

    private function findEocdOffset(string $tail): ?int
    {
        $len = strlen($tail);
        $searchFrom = $len - 22;
        while ($searchFrom >= 0) {
            $pos = strrpos(substr($tail, 0, $searchFrom + 4), "PK\x05\x06");
            if ($pos === false) {
                return null;
            }
            if ($pos + 22 <= $len) {
                $commentLen = unpack('vlen', substr($tail, $pos + 20, 2));
                if (is_array($commentLen) && $pos + 22 + $this->unpackInt($commentLen, 'len') === $len) {
                    return $pos;
                }
            }
            $searchFrom = $pos - 1;
        }

        return null;
    }

    /**
     * @param  resource  $fh
     * @return array{int, int}|null
     */
    private function readZip64CentralDirectory(mixed $fh, int $eocdFilePos): ?array
    {
        if ($eocdFilePos < 20 || fseek($fh, $eocdFilePos - 20, SEEK_SET) !== 0) {
            return null;
        }
        $loc = fread($fh, 20);
        if (! is_string($loc) || strlen($loc) !== 20 || substr($loc, 0, 4) !== "PK\x06\x07") {
            return null;
        }
        $locData = unpack('Vdisk/Poffset/Vtotal_disks', substr($loc, 4, 16));
        if (! is_array($locData) || fseek($fh, $this->unpackInt($locData, 'offset'), SEEK_SET) !== 0) {
            return null;
        }
        $eocd64 = fread($fh, 56);
        if (! is_string($eocd64) || strlen($eocd64) !== 56 || substr($eocd64, 0, 4) !== "PK\x06\x06") {
            return null;
        }
        $data = unpack('Pcd_size/Pcd_offset', substr($eocd64, 40, 16));

        return is_array($data) ? [$this->unpackInt($data, 'cd_offset'), $this->unpackInt($data, 'cd_size')] : null;
    }

    private function extractInfoZipUnicodePath(string $extra, string $rawName): ?string
    {
        $offset = 0;
        $len = strlen($extra);
        while ($offset + 4 <= $len) {
            $hdr = unpack('vtag/vsize', substr($extra, $offset, 4));
            if (! is_array($hdr)) {
                return null;
            }
            $tag = $this->unpackInt($hdr, 'tag');
            $size = $this->unpackInt($hdr, 'size');
            $dataStart = $offset + 4;
            if ($dataStart + $size > $len) {
                return null;
            }
            if ($tag === 0x7075 && $size >= 5) {
                $version = ord($extra[$dataStart]);
                $crc = unpack('Vcrc', substr($extra, $dataStart + 1, 4));
                $unicodeName = substr($extra, $dataStart + 5, $size - 5);
                if ($version === 1
                    && is_array($crc)
                    && $this->unpackInt($crc, 'crc') === crc32($rawName)
                    && $unicodeName !== ''
                    && mb_check_encoding($unicodeName, 'UTF-8')) {
                    return $unicodeName;
                }
            }
            $offset = $dataStart + $size;
        }

        return null;
    }

    /** @param array<int|string, mixed> $data */
    private function unpackInt(array $data, string $key): int
    {
        $value = $data[$key] ?? 0;

        return is_int($value) || is_float($value) || is_string($value) ? (int) $value : 0;
    }

    private function tools(): BoundedToolProcess
    {
        return $this->tools ?? new BoundedToolProcess;
    }

    private function timeout(?float $deadlineAt): int
    {
        $configured = TypedConfig::nonNegativeInt(
            'ai.prepare.archive.timeout_seconds',
            TypedConfig::nonNegativeInt('ai.tools.default_timeout_seconds', 180),
        );

        if ($deadlineAt === null) {
            return $configured;
        }

        $persistence = TypedConfig::nonNegativeInt('documents.format_tools.persistence_seconds', 120);
        $remaining = (int) floor($deadlineAt - microtime(true) - $persistence);
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: $remaining, requiredSeconds: 1);
        }

        return min($configured, $remaining);
    }

    /** @return array<string, mixed> */
    private function readSubprocessPayload(string $path, string $fallbackError): array
    {
        if (! is_file($path) || is_link($path)) {
            throw new ArchiveUnsupportedException($fallbackError);
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ArchiveUnsupportedException($fallbackError, previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new ArchiveUnsupportedException($fallbackError);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @param array<string, mixed> $payload */
    private function decodeSubprocessException(array $payload): \Throwable
    {
        $message = is_string($payload['message'] ?? null) && $payload['message'] !== ''
            ? $payload['message']
            : 'ошибка обработки ZIP-архива';

        $errorType = $payload['error_type'] ?? null;
        if ($errorType === 'password_protected') {
            return new ArchivePasswordProtectedException($message);
        }

        if ($errorType === 'validation') {
            $violationRaw = $payload['violation'] ?? null;
            $violation = is_string($violationRaw)
                ? (ArchiveViolation::tryFrom($violationRaw) ?? ArchiveViolation::ResourceLimit)
                : ArchiveViolation::ResourceLimit;

            return new ArchiveValidationException($message, $violation);
        }

        return new ArchiveUnsupportedException($message);
    }

    private function mapSubprocessFailure(ToolFailed $exception, ?float $deadlineAt, string $fallbackMessage): \Throwable
    {
        if ($exception->reason === 'page_timeout') {
            $persistence = TypedConfig::nonNegativeInt('documents.format_tools.persistence_seconds', 120);
            if ($deadlineAt !== null && $deadlineAt - microtime(true) - $persistence < 1) {
                return OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: 0, requiredSeconds: 1);
            }

            return new ArchiveValidationException('превышено время работы распаковщика', ArchiveViolation::ResourceLimit, previous: $exception);
        }

        if (in_array($exception->reason, ['tool_output_limit', 'tool_stderr_limit', 'tmp_limit'], true)) {
            return new ArchiveValidationException('вывод распаковщика превысил бюджет', ArchiveViolation::ResourceLimit, previous: $exception);
        }

        return new ArchiveUnsupportedException($fallbackMessage, previous: $exception);
    }
}
