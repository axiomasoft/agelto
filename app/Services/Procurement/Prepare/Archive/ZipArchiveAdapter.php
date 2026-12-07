<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use Closure;
use ZipArchive;

final readonly class ZipArchiveAdapter implements ArchiveFormatAdapter
{
    public function format(): string
    {
        return 'zip';
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        $zip = $this->openArchive($archivePath);

        try {
            if ($maxEntries !== null && $zip->numFiles > $maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива');
            }

            $centralEntries = $this->readCentralDirectoryEntries($archivePath, $zip->numFiles);
            $rawItems = [];
            $legacyRawNames = [];
            $dosCreator = false;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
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
        $zip = $this->openArchive($archivePath);

        try {
            $this->extractFromOpenArchive($zip, $entry, $targetPath, $budget, $totalBytes, $deadlineAt);
        } finally {
            $zip->close();
        }
    }

    /**
     * Opens the ZIP central directory once for the entire entry-by-entry extraction loop.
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

        $zip = $this->openArchive($archivePath);

        try {
            foreach ($entries as $entry) {
                if ($entry->isDirectory) {
                    continue;
                }
                ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
                $onEntry($entry, function (string $targetPath) use ($zip, $entry, $budget, &$totalBytes, $deadlineAt): void {
                    $this->extractFromOpenArchive($zip, $entry, $targetPath, $budget, $totalBytes, $deadlineAt);
                });
            }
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
}
