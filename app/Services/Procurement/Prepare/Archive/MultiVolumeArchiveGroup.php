<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Enums\Procurement\Document\ArchiveViolation;

/**
 * Pure value object and parser for multi-volume archive groups:
 * - RAR `*.part1.rar`, `*.part2.rar`, ... (parent = part1)
 * - RAR legacy `*.rar` + `*.r00`, `*.r01`, ... (parent = `.rar`)
 * - ZIP split `*.zip` + `*.z01`, `*.z02`, ... (parent = `.zip`)
 *
 * Zero database or filesystem side-effects; header inspectors operate solely on caller-provided local paths.
 */
final readonly class MultiVolumeArchiveGroup
{
    public const string SCHEME_RAR_PART = 'rar_part';

    public const string SCHEME_RAR_R = 'rar_r';

    public const string SCHEME_ZIP_SPLIT = 'zip_split';

    public const string MANIFEST_NAMESPACE = 'multivolume_archive_manifest';

    public const string WAIT_NAMESPACE = 'multivolume_archive_wait';

    public const string COMPANION_NAMESPACE = 'multivolume_archive_companion';

    public const int MANIFEST_SCHEMA_VERSION = 1;

    public const int DEFAULT_WAIT_TIMEOUT_SECONDS = 86_400;

    public const int WAIT_POLL_INTERVAL_SECONDS = 3_600;

    private const string RAR4_SIGNATURE = "Rar!\x1a\x07\x00";

    private const string RAR5_SIGNATURE = "Rar!\x1a\x07\x01\x00";

    private const int MAX_INSPECT_BLOCKS = 65_536;

    private const int MAX_RAR5_HEADER_BYTES = 2_097_152;

    public function __construct(
        public string $scheme,
        public string $groupKey,
        public string $format,
        public string $stem,
        public int $volumeIndex,
        public bool $isPrimary,
        public bool $explicitMultiVolume,
        public string $filename,
    ) {}

    public static function parse(string $filename): ?self
    {
        $base = self::extractBasename($filename);
        if ($base === null) {
            return null;
        }

        // *.partN.rar (e.g. archive.part1.rar, archive.part01.rar, archive.part002.rar)
        if (preg_match('/^(.+)\.part(\d+)\.rar$/i', $base, $m) === 1) {
            $stem = strtolower($m[1]);
            $index = (int) ltrim($m[2], '0');
            if ($index < 1) {
                return null;
            }

            return new self(
                scheme: self::SCHEME_RAR_PART,
                groupKey: self::SCHEME_RAR_PART.':'.$stem,
                format: 'rar',
                stem: $stem,
                volumeIndex: $index,
                isPrimary: $index === 1,
                explicitMultiVolume: true,
                filename: $base,
            );
        }

        // *.rNN (e.g. archive.r00 -> volumeIndex 2, archive.r01 -> volumeIndex 3)
        if (preg_match('/^(.+)\.r(\d{2,})$/i', $base, $m) === 1) {
            $stem = strtolower($m[1]);
            $num = (int) $m[2];

            return new self(
                scheme: self::SCHEME_RAR_R,
                groupKey: self::SCHEME_RAR_R.':'.$stem,
                format: 'rar',
                stem: $stem,
                volumeIndex: $num + 2,
                isPrimary: false,
                explicitMultiVolume: true,
                filename: $base,
            );
        }

        // *.zNN (e.g. archive.z01 -> volumeIndex 1, archive.z02 -> volumeIndex 2)
        if (preg_match('/^(.+)\.z(\d{2,})$/i', $base, $m) === 1) {
            $stem = strtolower($m[1]);
            $num = (int) $m[2];
            if ($num < 1) {
                return null;
            }

            return new self(
                scheme: self::SCHEME_ZIP_SPLIT,
                groupKey: self::SCHEME_ZIP_SPLIT.':'.$stem,
                format: 'zip',
                stem: $stem,
                volumeIndex: $num,
                isPrimary: false,
                explicitMultiVolume: true,
                filename: $base,
            );
        }

        // *.rar (may be single-volume or primary of a legacy *.rar + *.r00 group)
        if (preg_match('/^(.+)\.rar$/i', $base, $m) === 1) {
            $stem = strtolower($m[1]);

            return new self(
                scheme: self::SCHEME_RAR_R,
                groupKey: self::SCHEME_RAR_R.':'.$stem,
                format: 'rar',
                stem: $stem,
                volumeIndex: 1,
                isPrimary: true,
                explicitMultiVolume: false,
                filename: $base,
            );
        }

        // *.zip (may be single-volume or primary of a split *.zip + *.z01 group)
        if (preg_match('/^(.+)\.zip$/i', $base, $m) === 1) {
            $stem = strtolower($m[1]);

            return new self(
                scheme: self::SCHEME_ZIP_SPLIT,
                groupKey: self::SCHEME_ZIP_SPLIT.':'.$stem,
                format: 'zip',
                stem: $stem,
                volumeIndex: 0,
                isPrimary: true,
                explicitMultiVolume: false,
                filename: $base,
            );
        }

        return null;
    }

    public static function sanitizeVolumeFilename(string $filename): string
    {
        $base = self::extractBasename($filename);
        if ($base === null) {
            throw new ArchiveValidationException('недопустимое имя тома многотомного архива', ArchiveViolation::UnsafePath);
        }

        return $base;
    }

    private static function extractBasename(string $filename): ?string
    {
        $trimmed = trim($filename);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }
        $normalized = str_replace('\\', '/', $trimmed);
        $base = basename($normalized);
        if ($base === '' || $base === '.' || $base === '..' || str_contains($base, '/') || preg_match('/[\x00-\x1F\x7F]/', $base) === 1) {
            return null;
        }

        return $base;
    }

    /**
     * Checks completeness of discovered sibling volumes for a given group.
     *
     * @param  list<array{document_id: int, version_id: int|null, filename: string, volume_index: int, is_primary: bool, size_bytes: int|null, ready: bool, blob_id?: string|null, storage_domain_id?: string|null, disk?: string|null, object_key?: string|null, content_hash?: string|null, mime?: string|null, head_generation?: int}>  $siblings
     * @return array{status: 'complete'|'incomplete', missing_reason: string|null, primary: array{document_id: int, version_id: int|null, filename: string, volume_index: int, is_primary: bool, size_bytes: int|null, ready: bool, blob_id?: string|null, storage_domain_id?: string|null, disk?: string|null, object_key?: string|null, content_hash?: string|null, mime?: string|null, head_generation?: int}|null, ordered: list<array{document_id: int, version_id: int|null, filename: string, volume_index: int, is_primary: bool, size_bytes: int|null, ready: bool, blob_id?: string|null, storage_domain_id?: string|null, disk?: string|null, object_key?: string|null, content_hash?: string|null, mime?: string|null, head_generation?: int}>, total_bytes: int}
     */
    public static function evaluateCompleteness(
        string $scheme,
        array $siblings,
        ?int $expectedTotalVolumes = null,
    ): array {
        $primary = null;
        $byIndex = [];
        $unready = [];
        $totalBytes = 0;

        foreach ($siblings as $sibling) {
            if (! $sibling['ready'] || $sibling['version_id'] === null || $sibling['size_bytes'] === null) {
                $unready[] = $sibling['filename'];

                continue;
            }
            if ($sibling['is_primary']) {
                if ($primary !== null) {
                    return [
                        'status' => 'incomplete',
                        'missing_reason' => 'duplicate_primary_volume',
                        'primary' => null,
                        'ordered' => [],
                        'total_bytes' => 0,
                    ];
                }
                $primary = $sibling;
            } else {
                $idx = $sibling['volume_index'];
                if (isset($byIndex[$idx])) {
                    return [
                        'status' => 'incomplete',
                        'missing_reason' => 'duplicate_companion_volume_index',
                        'primary' => $primary,
                        'ordered' => [],
                        'total_bytes' => 0,
                    ];
                }
                $byIndex[$idx] = $sibling;
            }
            $totalBytes += $sibling['size_bytes'];
        }

        if ($primary === null) {
            return [
                'status' => 'incomplete',
                'missing_reason' => 'missing_primary_volume',
                'primary' => null,
                'ordered' => [],
                'total_bytes' => 0,
            ];
        }

        if ($unready !== []) {
            return [
                'status' => 'incomplete',
                'missing_reason' => 'volumes_not_downloaded',
                'primary' => $primary,
                'ordered' => [],
                'total_bytes' => 0,
            ];
        }

        if ($byIndex === []) {
            return [
                'status' => 'incomplete',
                'missing_reason' => 'missing_companion_volumes',
                'primary' => $primary,
                'ordered' => [],
                'total_bytes' => 0,
            ];
        }

        ksort($byIndex, SORT_NUMERIC);
        $orderedCompanions = array_values($byIndex);

        if ($scheme === self::SCHEME_ZIP_SPLIT) {
            // Expect .z01 .. .zNN contiguous starting at 1, plus primary .zip
            $expectedIndex = 1;
            foreach ($orderedCompanions as $companion) {
                if ($companion['volume_index'] !== $expectedIndex) {
                    return [
                        'status' => 'incomplete',
                        'missing_reason' => 'missing_zip_volume_z'.str_pad((string) $expectedIndex, 2, '0', STR_PAD_LEFT),
                        'primary' => $primary,
                        'ordered' => [],
                        'total_bytes' => 0,
                    ];
                }
                $expectedIndex++;
            }
            $ordered = [...$orderedCompanions, $primary];
        } else {
            // Expect primary (index 1) + companions contiguous starting at 2
            $expectedIndex = 2;
            foreach ($orderedCompanions as $companion) {
                if ($companion['volume_index'] !== $expectedIndex) {
                    return [
                        'status' => 'incomplete',
                        'missing_reason' => "missing_rar_volume_{$expectedIndex}",
                        'primary' => $primary,
                        'ordered' => [],
                        'total_bytes' => 0,
                    ];
                }
                $expectedIndex++;
            }
            $ordered = [$primary, ...$orderedCompanions];
        }

        if ($expectedTotalVolumes !== null && count($ordered) < $expectedTotalVolumes) {
            return [
                'status' => 'incomplete',
                'missing_reason' => "expected_{$expectedTotalVolumes}_volumes_got_".count($ordered),
                'primary' => $primary,
                'ordered' => [],
                'total_bytes' => 0,
            ];
        }

        return [
            'status' => 'complete',
            'missing_reason' => null,
            'primary' => $primary,
            'ordered' => $ordered,
            'total_bytes' => $totalBytes,
        ];
    }

    /**
     * Reads ZIP EOCD / ZIP64 EOCD disk count. Returns 1 for single-volume ZIP, >1 for split ZIP.
     */
    public static function inspectZipSplitDiskCount(string $path): int
    {
        $size = @filesize($path);
        if (! is_int($size) || $size < 22) {
            return 1;
        }
        $fh = @fopen($path, 'rb');
        if (! is_resource($fh)) {
            return 1;
        }
        try {
            $tailLen = min($size, 65_535 + 22);
            if (fseek($fh, $size - $tailLen, SEEK_SET) !== 0) {
                return 1;
            }
            $tail = fread($fh, $tailLen);
            if (! is_string($tail) || strlen($tail) < 22) {
                return 1;
            }
            $searchFrom = strlen($tail) - 22;
            $eocdPos = null;
            while ($searchFrom >= 0) {
                $pos = strrpos(substr($tail, 0, $searchFrom + 4), "PK\x05\x06");
                if ($pos === false) {
                    break;
                }
                if ($pos + 22 <= strlen($tail)) {
                    $clen = unpack('vlen', substr($tail, $pos + 20, 2));
                    if (is_array($clen) && $pos + 22 + self::unpackedInt($clen, 'len') === strlen($tail)) {
                        $eocdPos = $pos;

                        break;
                    }
                }
                $searchFrom = $pos - 1;
            }
            if ($eocdPos === null) {
                return 1;
            }
            $eocd = unpack('Vsig/vdisk/vcd_disk', substr($tail, $eocdPos, 8));
            if (! is_array($eocd)) {
                return 1;
            }
            $diskNo = self::unpackedInt($eocd, 'disk');
            if ($diskNo === 0xFFFF) {
                $eocdFilePos = $size - $tailLen + $eocdPos;
                if ($eocdFilePos >= 20 && fseek($fh, $eocdFilePos - 20, SEEK_SET) === 0) {
                    $loc = fread($fh, 20);
                    if (is_string($loc) && strlen($loc) === 20 && substr($loc, 0, 4) === "PK\x06\x07") {
                        $locData = unpack('Vdisk/Poffset/Vtotal_disks', substr($loc, 4, 16));
                        if (is_array($locData)) {
                            $totalDisks = self::unpackedInt($locData, 'total_disks');
                            if ($totalDisks > 1) {
                                return $totalDisks;
                            }
                        }
                    }
                }
            }

            return $diskNo + 1;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Pre-flight RAR4/RAR5 volume header inspection.
     *
     * @return array{isVolume: bool, hasNextVolume: bool}
     */
    public static function inspectRarVolumeHeader(string $path): array
    {
        $fileSize = @filesize($path);
        if (! is_int($fileSize) || $fileSize < 7) {
            throw new ArchiveUnsupportedException('файл не является валидным RAR4/RAR5 томом');
        }
        $handle = @fopen($path, 'rb');
        if (! is_resource($handle)) {
            throw new ArchiveUnsupportedException('не удалось открыть RAR-том для чтения');
        }

        try {
            $magic = fread($handle, 8);
            if (! is_string($magic)) {
                throw new ArchiveUnsupportedException('не удалось прочитать сигнатуру RAR-тома');
            }
            if (str_starts_with($magic, self::RAR5_SIGNATURE)) {
                return self::inspectRar5Volume($handle, $fileSize);
            }
            if (str_starts_with($magic, self::RAR4_SIGNATURE)) {
                return self::inspectRar4Volume($handle, $fileSize);
            }

            throw new ArchiveUnsupportedException('файл не является валидным RAR4/RAR5 томом');
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array{isVolume: bool, hasNextVolume: bool}
     */
    private static function inspectRar4Volume($handle, int $fileSize): array
    {
        $offset = strlen(self::RAR4_SIGNATURE);
        $isVolume = false;
        $hasNextVolume = false;
        $blockCount = 0;

        while ($offset < $fileSize) {
            if (++$blockCount > self::MAX_INSPECT_BLOCKS) {
                throw new ArchiveValidationException('превышен лимит числа блоков RAR4-тома', ArchiveViolation::ResourceLimit);
            }
            if ($fileSize - $offset < 7 || fseek($handle, $offset) !== 0) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-том');
            }
            $base = fread($handle, 7);
            if (! is_string($base) || strlen($base) !== 7) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-том');
            }
            $fields = unpack('vcrc/Ctype/vflags/vsize', $base);
            if (! is_array($fields)) {
                throw new ArchiveUnsupportedException('повреждённый заголовок RAR4-тома');
            }
            $type = self::unpackedInt($fields, 'type');
            $flags = self::unpackedInt($fields, 'flags');
            $headSize = self::unpackedInt($fields, 'size');
            if ($headSize < 7 || $offset + $headSize > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый заголовок RAR4-тома');
            }

            $addSize = 0;
            if ($type === 0x73) {
                if (($flags & 0x0080) !== 0) {
                    throw new ArchivePasswordProtectedException('RAR-архив защищён паролем (зашифрованные заголовки)');
                }
                if (($flags & 0x0001) !== 0) {
                    $isVolume = true;
                }
            } elseif ($type === 0x74) {
                if (($flags & 0x0004) !== 0) {
                    throw new ArchivePasswordProtectedException('RAR-архив содержит зашифрованную запись');
                }
                if (($flags & (0x0001 | 0x0002)) !== 0) {
                    $isVolume = true;
                }
                if ($headSize < 32) {
                    throw new ArchiveUnsupportedException('повреждённый файловый заголовок RAR4-тома');
                }
                $addSize = self::readUint32Le($handle, $offset + 7);
                if (($flags & 0x0100) !== 0) {
                    if ($headSize < 40) {
                        throw new ArchiveUnsupportedException('повреждённый 64-битный файловый заголовок RAR4-тома');
                    }
                    $highPack = self::readUint32Le($handle, $offset + 32);
                    if ($highPack > (PHP_INT_MAX >> 32)) {
                        throw new ArchiveValidationException('превышен допустимый размер записи RAR4-тома', ArchiveViolation::ResourceLimit);
                    }
                    $addSize += ($highPack << 32);
                }
            } elseif ($type === 0x7B) {
                if (($flags & 0x0001) !== 0) {
                    $hasNextVolume = true;
                    $isVolume = true;
                }

                break;
            } elseif (($flags & 0x8000) !== 0) {
                if ($headSize < 11) {
                    throw new ArchiveUnsupportedException('повреждённый расширенный блок RAR4-тома');
                }
                $addSize = self::readUint32Le($handle, $offset + 7);
            }

            $nextOffset = $offset + $headSize + $addSize;
            if ($nextOffset <= $offset || $nextOffset > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-том');
            }
            $offset = $nextOffset;
        }

        return ['isVolume' => $isVolume, 'hasNextVolume' => $hasNextVolume];
    }

    /**
     * @param  resource  $handle
     * @return array{isVolume: bool, hasNextVolume: bool}
     */
    private static function inspectRar5Volume($handle, int $fileSize): array
    {
        $offset = strlen(self::RAR5_SIGNATURE);
        $isVolume = false;
        $hasNextVolume = false;
        $blockCount = 0;

        while ($offset < $fileSize) {
            if (++$blockCount > self::MAX_INSPECT_BLOCKS) {
                throw new ArchiveValidationException('превышен лимит числа блоков RAR5-тома', ArchiveViolation::ResourceLimit);
            }
            if ($fileSize - $offset < 5 || fseek($handle, $offset + 4) !== 0) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-том');
            }
            $prefix = fread($handle, min(10, $fileSize - $offset - 4));
            if (! is_string($prefix) || $prefix === '') {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-том');
            }
            $pos = 0;
            $headSize = self::readVint($prefix, $pos);
            if ($headSize < 2 || $headSize > self::MAX_RAR5_HEADER_BYTES) {
                throw new ArchiveUnsupportedException('повреждённый заголовок RAR5-тома');
            }
            $bodyStart = $offset + 4 + $pos;
            $bodyEnd = $bodyStart + $headSize;
            if ($bodyEnd > $fileSize || fseek($handle, $bodyStart) !== 0) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-том');
            }
            $body = fread($handle, $headSize);
            if (! is_string($body) || strlen($body) !== $headSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-том');
            }
            $cursor = 0;
            $headType = self::readVint($body, $cursor);
            $headFlags = self::readVint($body, $cursor);
            $extraSize = ($headFlags & 0x0001) !== 0 ? self::readVint($body, $cursor) : 0;
            $dataSize = ($headFlags & 0x0002) !== 0 ? self::readVint($body, $cursor) : 0;
            if ($extraSize > $headSize - $cursor) {
                throw new ArchiveUnsupportedException('повреждённая extra-область RAR5-тома');
            }
            if ($headType === 4) {
                throw new ArchivePasswordProtectedException('RAR5-архив защищён паролем (зашифрованные заголовки)');
            }
            if ($headType === 1) {
                $archiveFlags = self::readVint($body, $cursor);
                if (($archiveFlags & 0x0001) !== 0) {
                    $isVolume = true;
                }
            } elseif ($headType === 2) {
                if (($headFlags & (0x0008 | 0x0010)) !== 0) {
                    $isVolume = true;
                }
                self::readVint($body, $cursor); // fileFlags
                if ($extraSize > 0) {
                    self::assertRar5ExtraNotEncrypted(substr($body, $headSize - $extraSize, $extraSize));
                }
            } elseif ($headType === 5) {
                $endFlags = $cursor < $headSize ? self::readVint($body, $cursor) : 0;
                if (($endFlags & 0x0001) !== 0) {
                    $hasNextVolume = true;
                    $isVolume = true;
                }

                break;
            }

            $nextOffset = $bodyEnd + $dataSize;
            if ($nextOffset <= $offset || $nextOffset > $fileSize) {
                throw new ArchiveUnsupportedException('повреждённый или усечённый RAR5-том');
            }
            $offset = $nextOffset;
        }

        return ['isVolume' => $isVolume, 'hasNextVolume' => $hasNextVolume];
    }

    private static function assertRar5ExtraNotEncrypted(string $extra): void
    {
        $length = strlen($extra);
        $cursor = 0;
        while ($cursor < $length) {
            $fieldSize = self::readVint($extra, $cursor);
            if ($fieldSize <= 0 || $cursor + $fieldSize > $length) {
                throw new ArchiveUnsupportedException('повреждённая extra-запись RAR5-тома');
            }
            $recordEnd = $cursor + $fieldSize;
            $recordType = self::readVint($extra, $cursor);
            if ($recordType === 0x01) {
                throw new ArchivePasswordProtectedException('RAR5-архив содержит зашифрованную запись');
            }
            $cursor = $recordEnd;
        }
    }

    private static function readVint(string $buffer, int &$cursor): int
    {
        $length = strlen($buffer);
        $value = 0;
        $shift = 0;
        for ($i = 0; $i < 9; $i++) {
            if ($cursor >= $length) {
                throw new ArchiveUnsupportedException('усечённое vint-поле RAR5-тома');
            }
            $byte = ord($buffer[$cursor++]);
            $value |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $value;
            }
            $shift += 7;
        }

        throw new ArchiveUnsupportedException('некорректное vint-поле RAR5-тома');
    }

    /** @param resource $handle */
    private static function readUint32Le($handle, int $offset): int
    {
        if (fseek($handle, $offset) !== 0) {
            throw new ArchiveUnsupportedException('ошибка позиционирования при чтении RAR4-тома');
        }
        $bytes = fread($handle, 4);
        if (! is_string($bytes) || strlen($bytes) !== 4) {
            throw new ArchiveUnsupportedException('повреждённый или усечённый RAR4-том');
        }
        $unpacked = unpack('Vval', $bytes);
        if (! is_array($unpacked) || ! is_int($unpacked['val'] ?? null)) {
            throw new ArchiveUnsupportedException('повреждённый заголовок RAR4-тома');
        }

        return $unpacked['val'];
    }

    /** @param array<int|string, mixed> $fields */
    private static function unpackedInt(array $fields, string $key): int
    {
        $value = $fields[$key] ?? null;
        if (! is_int($value) || $value < 0) {
            throw new ArchiveUnsupportedException('повреждённое числовое поле заголовка архива');
        }

        return $value;
    }

    /**
     * Builds the immutable version manifest stored in `prc_document_version_runtime_states`.
     *
     * @param  list<array{document_id: int, version_id: int, volume_index: int, is_primary: bool, filename: string, blob_id: string, storage_domain_id: string, disk: string, object_key: string, content_hash: string, size_bytes: int}>  $volumes
     * @return array<string, mixed>
     */
    public function buildManifestPayload(int $parentDocumentId, int $parentVersionId, array $volumes): array
    {
        $totalBytes = 0;
        $normalized = [];
        foreach ($volumes as $volume) {
            $totalBytes += $volume['size_bytes'];
            $normalized[] = [
                'document_id' => $volume['document_id'],
                'version_id' => $volume['version_id'],
                'volume_index' => $volume['volume_index'],
                'is_primary' => $volume['is_primary'],
                'filename' => self::sanitizeVolumeFilename($volume['filename']),
                'blob_id' => $volume['blob_id'],
                'storage_domain_id' => $volume['storage_domain_id'],
                'disk' => $volume['disk'],
                'object_key' => $volume['object_key'],
                'content_hash' => $volume['content_hash'],
                'size_bytes' => $volume['size_bytes'],
            ];
        }

        return [
            'schema_version' => self::MANIFEST_SCHEMA_VERSION,
            'group_key' => $this->groupKey,
            'scheme' => $this->scheme,
            'format' => $this->format,
            'parent_document_id' => $parentDocumentId,
            'parent_version_id' => $parentVersionId,
            'total_bytes' => $totalBytes,
            'volumes' => $normalized,
        ];
    }

    /**
     * Validates a decoded manifest array. Returns null if malformed.
     *
     * @param  array<string, mixed>  $payload
     * @return array{schema_version: int, group_key: string, scheme: string, format: string, parent_document_id: int, parent_version_id: int, total_bytes: int, volumes: list<array{document_id: int, version_id: int, volume_index: int, is_primary: bool, filename: string, blob_id: string, storage_domain_id: string, disk: string, object_key: string, content_hash: string, size_bytes: int}>}|null
     */
    public static function validateManifestPayload(array $payload): ?array
    {
        if (($payload['schema_version'] ?? null) !== self::MANIFEST_SCHEMA_VERSION
            || ! is_string($payload['group_key'] ?? null)
            || ! is_string($payload['scheme'] ?? null)
            || ! in_array($payload['format'] ?? null, ['rar', 'zip'], true)
            || ! is_int($payload['parent_document_id'] ?? null)
            || ! is_int($payload['parent_version_id'] ?? null)
            || ! is_int($payload['total_bytes'] ?? null)
            || $payload['total_bytes'] < 0
            || ! is_array($payload['volumes'] ?? null)
            || count($payload['volumes']) < 2) {
            return null;
        }

        $volumes = [];
        $sumBytes = 0;
        foreach ($payload['volumes'] as $row) {
            if (! is_array($row)
                || ! is_int($row['document_id'] ?? null)
                || ! is_int($row['version_id'] ?? null)
                || ! is_int($row['volume_index'] ?? null)
                || ! is_bool($row['is_primary'] ?? null)
                || ! is_string($row['filename'] ?? null)
                || ! is_string($row['blob_id'] ?? null)
                || ! is_string($row['storage_domain_id'] ?? null)
                || ! is_string($row['disk'] ?? null)
                || ! is_string($row['object_key'] ?? null)
                || ! is_string($row['content_hash'] ?? null)
                || ! is_int($row['size_bytes'] ?? null)
                || $row['size_bytes'] < 0) {
                return null;
            }
            try {
                $sanitized = self::sanitizeVolumeFilename($row['filename']);
            } catch (ArchiveValidationException) {
                return null;
            }
            $sumBytes += $row['size_bytes'];
            $volumes[] = [
                'document_id' => $row['document_id'],
                'version_id' => $row['version_id'],
                'volume_index' => $row['volume_index'],
                'is_primary' => $row['is_primary'],
                'filename' => $sanitized,
                'blob_id' => $row['blob_id'],
                'storage_domain_id' => $row['storage_domain_id'],
                'disk' => $row['disk'],
                'object_key' => $row['object_key'],
                'content_hash' => $row['content_hash'],
                'size_bytes' => $row['size_bytes'],
            ];
        }

        if ($sumBytes !== $payload['total_bytes']) {
            return null;
        }

        return [
            'schema_version' => self::MANIFEST_SCHEMA_VERSION,
            'group_key' => $payload['group_key'],
            'scheme' => $payload['scheme'],
            'format' => $payload['format'],
            'parent_document_id' => $payload['parent_document_id'],
            'parent_version_id' => $payload['parent_version_id'],
            'total_bytes' => $payload['total_bytes'],
            'volumes' => $volumes,
        ];
    }
}
