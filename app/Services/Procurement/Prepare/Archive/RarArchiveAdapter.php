<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Config\TypedConfig;
use Closure;

final readonly class RarArchiveAdapter implements ArchiveFormatAdapter
{
    private const string RAR4_SIGNATURE = "Rar!\x1a\x07\x00";

    private const string RAR5_SIGNATURE = "Rar!\x1a\x07\x01\x00";

    private const int MAX_INSPECT_BLOCKS = 65536;

    private const int MAX_RAR5_HEADER_BYTES = 2_097_152;

    public function __construct(
        private BoundedToolProcess $tools,
    ) {}

    public function format(): string
    {
        return 'rar';
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        if ($this->useCustomLsar()) {
            return $this->listEntriesViaLsar($archivePath, $deadlineAt, $workspaceDirectory, $maxEntries, $execution);
        }

        $container = $this->inspectRarContainer($archivePath, $maxEntries);
        $entries = [];

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [$this->bsdtarBin(), '-tvf'],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            consumeOutput: function ($input) use ($deadlineAt, $maxEntries, &$entries): void {
                $entries = $this->readBsdtarListing($input, $deadlineAt, $maxEntries);
            },
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );

        if (! $container['isSolid'] && count($container['packedSizes']) === count($entries)) {
            $enriched = [];
            foreach ($entries as $index => $entry) {
                $packed = $container['packedSizes'][$index] ?? null;
                $enriched[] = new ArchiveEntry(
                    path: $entry->path,
                    declaredSize: $entry->declaredSize,
                    compressedSize: $entry->isDirectory ? 0 : $packed,
                    isDirectory: $entry->isDirectory,
                    isEncrypted: $entry->isEncrypted,
                    type: $entry->type,
                    compressionBlock: $entry->compressionBlock,
                    rawPath: $entry->rawPath,
                    entryIndex: $entry->entryIndex,
                );
            }

            return $enriched;
        }

        return $entries;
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
        $limit = min($entry->declaredSize, $budget->maxEntryBytes, $budget->maxTotalBytes - $totalBytes);
        if ($limit < 0) {
            throw new ArchiveValidationException('фактические байты записи архива превысили бюджет', ArchiveViolation::ResourceLimit);
        }

        if ($this->useCustomUnar()) {
            $this->extractEntryViaUnar($archivePath, $entry, $targetPath, $budget, $totalBytes, $limit, $deadlineAt, $workspaceDirectory, $execution);

            return;
        }

        $this->inspectRarContainer($archivePath, maxEntries: null);
        $member = $this->escapeBsdtarPattern($entry->rawPath ?? $entry->path);

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [$this->bsdtarBin(), '-xOf'],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            member: $member,
            consumeOutput: static function ($input) use ($targetPath, $entry, $budget, &$totalBytes, $deadlineAt): void {
                ArchiveAdapterSupport::copyBounded($input, $targetPath, $entry, $budget, $totalBytes, $deadlineAt);
            },
            maxOutputBytes: $limit,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
            separateMember: true,
        );
    }

    /**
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
        foreach ($entries as $entry) {
            if ($entry->isDirectory) {
                continue;
            }
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $onEntry($entry, function (string $targetPath) use ($archivePath, $entry, $budget, &$totalBytes, $deadlineAt, $workspaceDirectory, $execution): void {
                $this->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
            });
        }
    }

    /** @return list<ArchiveEntry> */
    private function listEntriesViaLsar(string $archivePath, ?float $deadlineAt, ?string $workspaceDirectory, ?int $maxEntries, ?ExecutionContext $execution): array
    {
        $output = ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [TypedConfig::nonEmptyString('ai.tools.lsar_bin'), '-json', '--'],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
        $decoded = json_decode($output, true);
        if (! is_array($decoded) || ! is_array($decoded['lsarContents'] ?? null)) {
            ArchiveAdapterSupport::rejectByOutput($output);
        }

        if ($maxEntries !== null && count($decoded['lsarContents']) > $maxEntries) {
            throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
        }

        $entries = [];
        foreach ($decoded['lsarContents'] as $entry) {
            if (! is_array($entry)) {
                throw new ArchiveUnsupportedException('RAR metadata содержит не объект записи');
            }

            $rawPath = ArchiveAdapterSupport::requiredString($entry['XADFileName'] ?? null, 'RAR filename');
            $path = ArchiveAdapterSupport::decodeEntryName($rawPath);

            $isDirectory = $this->rarBool($entry['XADIsDirectory'] ?? false) || str_ends_with($path, '/') || str_ends_with($path, '\\');
            $isLink = $this->rarBool($entry['XADIsLink'] ?? false) || $this->rarBool($entry['XADIsHardLink'] ?? false);
            $isSpecial = $this->rarBool($entry['XADIsFIFO'] ?? false)
                || $this->rarBool($entry['XADIsCharacterDevice'] ?? false)
                || $this->rarBool($entry['XADIsBlockDevice'] ?? false)
                || $this->rarBool($entry['XADIsResourceFork'] ?? false);
            $isEncrypted = $this->rarBool($entry['XADIsEncrypted'] ?? false);

            // Solid RAR members may omit XADCompressedSize; validator falls back to physical archive size.
            $compressedSize = array_key_exists('XADCompressedSize', $entry) && $entry['XADCompressedSize'] !== null
                ? ArchiveAdapterSupport::nonNegativeInt($entry['XADCompressedSize'], 'RAR compressed size')
                : ($isDirectory ? 0 : null);
            $entryIndex = is_int($entry['XADIndex'] ?? null) && $entry['XADIndex'] >= 0
                ? $entry['XADIndex']
                : null;

            $entries[] = new ArchiveEntry(
                path: $path,
                declaredSize: ArchiveAdapterSupport::nonNegativeInt($entry['XADFileSize'] ?? ($isDirectory ? 0 : null), 'RAR size'),
                compressedSize: $compressedSize,
                isDirectory: $isDirectory,
                isEncrypted: $isEncrypted,
                type: $isLink ? 'symlink' : ($isSpecial ? 'special' : ($isDirectory ? 'directory' : 'file')),
                rawPath: $rawPath,
                entryIndex: $entryIndex,
            );
        }

        return $entries;
    }

    private function extractEntryViaUnar(
        string $archivePath,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        int $limit,
        ?float $deadlineAt,
        ?string $workspaceDirectory,
        ?ExecutionContext $execution,
    ): void {
        $command = [TypedConfig::nonEmptyString('ai.tools.unar_bin'), '-o', '-', '-D', '-q'];
        if ($entry->entryIndex !== null) {
            $command[] = '-i';
            $member = (string) $entry->entryIndex;
        } else {
            $member = $entry->rawPath ?? $entry->path;
        }
        $command[] = '--';

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: $command,
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            member: $member,
            consumeOutput: static function ($input) use ($targetPath, $entry, $budget, &$totalBytes, $deadlineAt): void {
                ArchiveAdapterSupport::copyBounded($input, $targetPath, $entry, $budget, $totalBytes, $deadlineAt);
            },
            maxOutputBytes: $limit,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
    }

    /**
     * @param  resource  $input
     * @return list<ArchiveEntry>
     */
    private function readBsdtarListing($input, ?float $deadlineAt, ?int $maxEntries): array
    {
        $entries = [];

        while (($line = fgets($input)) !== false) {
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            if ($maxEntries !== null && count($entries) >= $maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
            }
            $entries[] = $this->parseBsdtarLine($line);
        }

        if (! feof($input)) {
            throw new ArchiveUnsupportedException('ошибка чтения списка записей RAR');
        }

        return $entries;
    }

    private function parseBsdtarLine(string $line): ArchiveEntry
    {
        $matched = preg_match(
            '/^(?<mode>[d\-lbcpsh?][rwxstST-]{9})[+@]?\s+\d+\s+\S+\s+\S+\s+(?<size>\d+|\d+,\s*\d+)\s+\S+\s+\S+\s+\S+ (?<name>.+)$/',
            $line,
            $matches,
        );
        if ($matched !== 1) {
            throw new ArchiveUnsupportedException('RAR listing содержит нераспознанную строку метаданных');
        }

        $modeChar = $matches['mode'][0];
        $escapedName = $matches['name'];
        $type = match ($modeChar) {
            'd' => 'directory',
            '-' => 'file',
            'l' => 'symlink',
            'h' => 'hardlink',
            default => 'special',
        };

        if ($type === 'symlink') {
            $escapedName = explode(' -> ', $escapedName, 2)[0];
        } elseif ($type === 'hardlink') {
            $escapedName = explode(' link to ', $escapedName, 2)[0];
        }

        $rawPath = $this->unescapeBsdtarName($escapedName);
        if ($rawPath === '') {
            throw new ArchiveUnsupportedException('RAR filename должен быть непустой строкой');
        }

        $path = ArchiveAdapterSupport::decodeEntryName($rawPath);
        $isDirectory = $type === 'directory' || ($type === 'file' && (str_ends_with($path, '/') || str_ends_with($path, '\\')));
        if ($isDirectory && $type === 'file') {
            $type = 'directory';
        }

        $rawSize = $matches['size'];
        if (str_contains($rawSize, ',')) {
            $declaredSize = 0;
        } else {
            $parsedSize = filter_var($rawSize, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (! is_int($parsedSize)) {
                throw new ArchiveValidationException('невалидный размер записи RAR', ArchiveViolation::CorruptMetadata);
            }
            $declaredSize = $parsedSize;
        }

        return new ArchiveEntry(
            path: $path,
            declaredSize: $declaredSize,
            compressedSize: $isDirectory ? 0 : null,
            isDirectory: $isDirectory,
            isEncrypted: false,
            type: $type,
            rawPath: $rawPath,
        );
    }

    private function unescapeBsdtarName(string $escaped): string
    {
        $length = strlen($escaped);
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $ch = $escaped[$i];
            if ($ch !== '\\' || $i + 1 >= $length) {
                $result .= $ch;

                continue;
            }

            $next = $escaped[$i + 1];
            if ($i + 3 < $length && ctype_digit($next) && $next <= '3'
                && $escaped[$i + 2] >= '0' && $escaped[$i + 2] <= '7'
                && $escaped[$i + 3] >= '0' && $escaped[$i + 3] <= '7') {
                $octal = substr($escaped, $i + 1, 3);
                $result .= chr(((int) octdec($octal)) & 0xFF);
                $i += 3;

                continue;
            }

            $decoded = match ($next) {
                '\\' => '\\',
                'a' => "\x07",
                'b' => "\x08",
                'f' => "\x0c",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'v' => "\x0b",
                default => null,
            };

            if ($decoded !== null) {
                $result .= $decoded;
                $i++;

                continue;
            }

            $result .= $ch;
        }

        return $result;
    }

    private function escapeBsdtarPattern(string $member): string
    {
        return strtr($member, [
            '\\' => '\\\\',
            '*' => '\\*',
            '?' => '\\?',
            '[' => '\\[',
            ']' => '\\]',
        ]);
    }

    /**
     * Pre-flight RAR4/RAR5 container inspection: validates signature, rejects encrypted
     * headers/entries and incomplete multi-volume parts deterministically before invoking bsdtar.
     *
     * @return array{isSolid: bool, packedSizes: list<int|null>}
     */
    private function inspectRarContainer(string $archivePath, ?int $maxEntries): array
    {
        $resolved = $this->tools->inputPath($archivePath);
        $fileSize = @filesize($resolved);
        if (! is_int($fileSize) || $fileSize < 7) {
            throw new ArchiveUnsupportedException('файл не является валидным RAR4/RAR5 архивом');
        }

        $handle = @fopen($resolved, 'rb');
        if (! is_resource($handle)) {
            throw new ArchiveUnsupportedException('не удалось открыть RAR-архив для чтения');
        }

        try {
            $magic = fread($handle, 8);
            if (! is_string($magic)) {
                throw new ArchiveUnsupportedException('не удалось прочитать сигнатуру RAR-архива');
            }

            if (str_starts_with($magic, self::RAR5_SIGNATURE)) {
                return $this->inspectRar5($handle, $fileSize, $maxEntries);
            }
            if (str_starts_with($magic, self::RAR4_SIGNATURE)) {
                return $this->inspectRar4($handle, $fileSize, $maxEntries);
            }

            throw new ArchiveUnsupportedException('файл не является валидным RAR4/RAR5 архивом');
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array{isSolid: bool, packedSizes: list<int|null>}
     */
    private function inspectRar4($handle, int $fileSize, ?int $maxEntries): array
    {
        $offset = strlen(self::RAR4_SIGNATURE);
        $isSolid = false;
        $packedSizes = [];
        $blockCount = 0;

        while ($offset < $fileSize) {
            if (++$blockCount > self::MAX_INSPECT_BLOCKS) {
                throw new ArchiveValidationException('превышен лимит числа блоков RAR4-архива', ArchiveViolation::ResourceLimit);
            }
            if ($fileSize - $offset < 7) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-архив');
            }
            if (fseek($handle, $offset) !== 0) {
                throw new ArchiveUnsupportedException('ошибка позиционирования при чтении RAR4-архива');
            }
            $base = fread($handle, 7);
            if (! is_string($base) || strlen($base) !== 7) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-архив');
            }

            $fields = unpack('vcrc/Ctype/vflags/vsize', $base);
            if (! is_array($fields)) {
                throw new ArchiveUnsupportedException('повреждённый заголовок RAR4-архива');
            }

            $type = $this->unpackedInt($fields, 'type');
            $flags = $this->unpackedInt($fields, 'flags');
            $headSize = $this->unpackedInt($fields, 'size');

            if ($headSize < 7 || $offset + $headSize > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый заголовок RAR4-архива');
            }

            $addSize = 0;
            if ($type === 0x73) {
                if (($flags & 0x0080) !== 0) {
                    throw new ArchivePasswordProtectedException('RAR-архив защищён паролем (зашифрованные заголовки)');
                }
                if (($flags & 0x0001) !== 0) {
                    throw new ArchiveUnsupportedException('многотомный RAR-архив не поддерживается в однотомном режиме');
                }
                if (($flags & 0x0008) !== 0) {
                    $isSolid = true;
                }
            } elseif ($type === 0x74) {
                if (($flags & 0x0004) !== 0) {
                    throw new ArchivePasswordProtectedException('RAR-архив содержит зашифрованную запись');
                }
                if (($flags & (0x0001 | 0x0002)) !== 0) {
                    throw new ArchiveUnsupportedException('неполный многотомный RAR-архив (часть файла находится в другом томе)');
                }
                if ($maxEntries !== null && count($packedSizes) >= $maxEntries) {
                    throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
                }
                if ($headSize < 32) {
                    throw new ArchiveUnsupportedException('повреждённый файловый заголовок RAR4-архива');
                }

                $addSize = $this->readUint32Le($handle, $offset + 7);
                if (($flags & 0x0100) !== 0) {
                    if ($headSize < 40) {
                        throw new ArchiveUnsupportedException('повреждённый 64-битный файловый заголовок RAR4-архива');
                    }
                    $highPack = $this->readUint32Le($handle, $offset + 32);
                    if ($highPack > (PHP_INT_MAX >> 32)) {
                        throw new ArchiveValidationException('превышен допустимый размер записи RAR4-архива', ArchiveViolation::ResourceLimit);
                    }
                    $addSize += ($highPack << 32);
                }

                $isDirectory = ($flags & 0x00E0) === 0x00E0;
                $packedSizes[] = $isDirectory ? 0 : ($isSolid ? null : $addSize);
            } elseif ($type === 0x7B) {
                if (($flags & 0x0001) !== 0) {
                    throw new ArchiveUnsupportedException('неполный многотомный RAR-архив (требуется следующий том)');
                }

                break;
            } elseif (($flags & 0x8000) !== 0) {
                if ($headSize < 11) {
                    throw new ArchiveUnsupportedException('повреждённый расширенный блок RAR4-архива');
                }
                $addSize = $this->readUint32Le($handle, $offset + 7);
            }

            $nextOffset = $offset + $headSize + $addSize;
            if ($nextOffset <= $offset || $nextOffset > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-архив');
            }
            $offset = $nextOffset;
        }

        return ['isSolid' => $isSolid, 'packedSizes' => $packedSizes];
    }

    /**
     * @param  resource  $handle
     * @return array{isSolid: bool, packedSizes: list<int|null>}
     */
    private function inspectRar5($handle, int $fileSize, ?int $maxEntries): array
    {
        $offset = strlen(self::RAR5_SIGNATURE);
        $isSolid = false;
        $packedSizes = [];
        $blockCount = 0;

        while ($offset < $fileSize) {
            if (++$blockCount > self::MAX_INSPECT_BLOCKS) {
                throw new ArchiveValidationException('превышен лимит числа блоков RAR5-архива', ArchiveViolation::ResourceLimit);
            }
            if ($fileSize - $offset < 5) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-архив');
            }
            if (fseek($handle, $offset + 4) !== 0) {
                throw new ArchiveUnsupportedException('ошибка позиционирования при чтении RAR5-архива');
            }

            $prefix = fread($handle, min(10, $fileSize - $offset - 4));
            if (! is_string($prefix) || $prefix === '') {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-архив');
            }

            $pos = 0;
            $headSize = $this->readVint($prefix, $pos);
            if ($headSize < 2 || $headSize > self::MAX_RAR5_HEADER_BYTES) {
                throw new ArchiveUnsupportedException('повреждённый заголовок RAR5-архива');
            }

            $bodyStart = $offset + 4 + $pos;
            $bodyEnd = $bodyStart + $headSize;
            if ($bodyEnd > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-архив');
            }

            if (fseek($handle, $bodyStart) !== 0) {
                throw new ArchiveUnsupportedException('ошибка чтения заголовка RAR5-архива');
            }
            $body = fread($handle, $headSize);
            if (! is_string($body) || strlen($body) !== $headSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-архив');
            }

            $cursor = 0;
            $headType = $this->readVint($body, $cursor);
            $headFlags = $this->readVint($body, $cursor);
            $extraSize = ($headFlags & 0x0001) !== 0 ? $this->readVint($body, $cursor) : 0;
            $dataSize = ($headFlags & 0x0002) !== 0 ? $this->readVint($body, $cursor) : 0;

            if ($extraSize > $headSize - $cursor) {
                throw new ArchiveUnsupportedException('повреждённая extra-область заголовка RAR5-архива');
            }

            if ($headType === 4) {
                throw new ArchivePasswordProtectedException('RAR5-архив защищён паролем (зашифрованные заголовки)');
            }
            if ($headType === 1) {
                $archiveFlags = $this->readVint($body, $cursor);
                if (($archiveFlags & 0x0001) !== 0) {
                    throw new ArchiveUnsupportedException('многотомный RAR5-архив не поддерживается в однотомном режиме');
                }
                if (($archiveFlags & 0x0004) !== 0) {
                    $isSolid = true;
                }
            } elseif ($headType === 2) {
                if (($headFlags & (0x0008 | 0x0010)) !== 0) {
                    throw new ArchiveUnsupportedException('неполный многотомный RAR5-архив (часть файла находится в другом томе)');
                }
                if ($maxEntries !== null && count($packedSizes) >= $maxEntries) {
                    throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
                }

                $fileFlags = $this->readVint($body, $cursor);
                $isDirectory = ($fileFlags & 0x0001) !== 0;

                if ($extraSize > 0) {
                    $this->assertRar5ExtraNotEncrypted(substr($body, $headSize - $extraSize, $extraSize));
                }

                $packedSizes[] = $isDirectory ? 0 : ($isSolid ? null : $dataSize);
            } elseif ($headType === 5) {
                $endFlags = $cursor < $headSize ? $this->readVint($body, $cursor) : 0;
                if (($endFlags & 0x0001) !== 0) {
                    throw new ArchiveUnsupportedException('неполный многотомный RAR5-архив (требуется следующий том)');
                }

                break;
            }

            $nextOffset = $bodyEnd + $dataSize;
            if ($nextOffset <= $offset || $nextOffset > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-архив');
            }
            $offset = $nextOffset;
        }

        return ['isSolid' => $isSolid, 'packedSizes' => $packedSizes];
    }

    private function assertRar5ExtraNotEncrypted(string $extra): void
    {
        $length = strlen($extra);
        $cursor = 0;

        while ($cursor < $length) {
            $fieldSize = $this->readVint($extra, $cursor);
            if ($fieldSize <= 0 || $cursor + $fieldSize > $length) {
                throw new ArchiveUnsupportedException('повреждённая extra-запись RAR5-архива');
            }
            $recordEnd = $cursor + $fieldSize;
            $recordType = $this->readVint($extra, $cursor);
            if ($recordType === 0x01) {
                throw new ArchivePasswordProtectedException('RAR5-архив содержит зашифрованную запись');
            }
            $cursor = $recordEnd;
        }
    }

    private function readVint(string $buffer, int &$cursor): int
    {
        $length = strlen($buffer);
        $value = 0;
        $shift = 0;

        for ($i = 0; $i < 9; $i++) {
            if ($cursor >= $length) {
                throw new ArchiveUnsupportedException('усечённое vint-поле в заголовке RAR5-архива');
            }
            $byte = ord($buffer[$cursor++]);
            $value |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $value;
            }
            $shift += 7;
        }

        throw new ArchiveUnsupportedException('некорректное vint-поле в заголовке RAR5-архива');
    }

    /** @param resource $handle */
    private function readUint32Le($handle, int $offset): int
    {
        if (fseek($handle, $offset) !== 0) {
            throw new ArchiveUnsupportedException('ошибка позиционирования при чтении RAR4-архива');
        }
        $bytes = fread($handle, 4);
        if (! is_string($bytes) || strlen($bytes) !== 4) {
            throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-архив');
        }
        $unpacked = unpack('Vval', $bytes);
        if (! is_array($unpacked)) {
            throw new ArchiveUnsupportedException('повреждённый заголовок RAR4-архива');
        }

        return $this->unpackedInt($unpacked, 'val');
    }

    /** @param array<int|string, mixed> $fields */
    private function unpackedInt(array $fields, string $key): int
    {
        $value = $fields[$key] ?? null;
        if (! is_int($value) || $value < 0) {
            throw new ArchiveUnsupportedException('повреждённое числовое поле заголовка RAR-архива');
        }

        return $value;
    }

    private function bsdtarBin(): string
    {
        return TypedConfig::nonEmptyString('ai.tools.bsdtar_bin', 'bsdtar');
    }

    private function useCustomLsar(): bool
    {
        $configured = config('ai.tools.lsar_bin');

        return is_string($configured) && $configured !== '' && basename($configured) !== 'lsar';
    }

    private function useCustomUnar(): bool
    {
        $configured = config('ai.tools.unar_bin');

        return is_string($configured) && $configured !== '' && basename($configured) !== 'unar';
    }

    private function rarBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        throw new ArchiveUnsupportedException('RAR metadata содержит невалидные флаги записи');
    }
}
