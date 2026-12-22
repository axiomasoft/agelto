<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Telemetry\LogChannel;
use App\Repositories\Procurement\Process\Projection\ProjectionCheckpointRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRetentionRepository;
use App\Services\Procurement\Process\Projection\ProjectionRegistry;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Pre-DROP хук для месячных партиций `prc_process_transitions` (ADR 0012, S13 §3, M3.2):
 * 1) запрещает снятие партиций моложе TTL (минимум 90 дней в PostgreSQL);
 * 2) запрещает снятие, пока `partition.upper_bound > min(checkpoint.covered_until)` по всем проекторам;
 * 3) экспортирует партицию в холодный архив S3 (`COPY`-совместимый CSV + zstd + JSON manifest),
 *    выполняет readback-проверку количества строк и SHA-256;
 * 4) при любом сбое архивации или несовпадении контрольных сумм блокирует DROP;
 * 5) полностью идемпотентен при повторном вызове.
 */
final readonly class TransitionsPartitionPreDropHook implements PartitionPreDropHook
{
    public const int MIN_TTL_DAYS = 90;

    public const int DEFAULT_TTL_DAYS = 90;

    public function __construct(
        private ProjectionRegistry $registry,
        private ProjectionCheckpointRepository $checkpoints,
        private TransitionRetentionRepository $transitions,
    ) {}

    public function verifyAndPrepareBeforeDetach(
        string $parentTable,
        string $partitionName,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): PreDropVerdict {
        $ttlDays = $this->resolveMinTtlDays($parentTable);
        $cutoff = Carbon::now('UTC')->toDateTimeImmutable()->modify("-{$ttlDays} days");

        if ($to > $cutoff) {
            return PreDropVerdict::block('partition_younger_than_ttl');
        }

        $projectorKeys = array_keys($this->registry->all());
        $minCoveredUntil = $this->checkpoints->minCoveredUntil($projectorKeys);
        $toIso = $to->setTimezone(new DateTimeZone('UTC'))->format(DateTimeImmutable::ATOM);

        if ($minCoveredUntil === null || $this->checkpoints->compareTimestamps($minCoveredUntil, $toIso) < 0) {
            LogChannel::Storage->warning('Снятие партиции transitions заблокировано: checkpoint не покрывает верхнюю границу партиции.', [
                'parent_table' => $parentTable,
                'partition' => $partitionName,
                'partition_to' => $toIso,
                'min_checkpoint_covered_until' => $minCoveredUntil,
            ]);

            return PreDropVerdict::block('checkpoint_not_covered');
        }

        if (! $this->transitions->partitionExists($partitionName)) {
            return PreDropVerdict::allow('partition_already_dropped');
        }

        $expectedRowCount = $this->transitions->partitionRowCount($partitionName);
        $diskName = $this->resolveArchiveDisk();
        $prefix = $this->resolveArchivePrefix();
        $archiveKey = $this->archiveKey($prefix, $partitionName);
        $manifestKey = $this->manifestKey($prefix, $partitionName);

        try {
            $disk = Storage::disk($diskName);

            if ($disk->exists($manifestKey) && $disk->exists($archiveKey)) {
                $existingVerdict = $this->verifyUploadedArchive($disk, $archiveKey, $manifestKey, $expectedRowCount);
                if ($existingVerdict === 'ok') {
                    if ($expectedRowCount > 0) {
                        $this->transitions->markHistoryArchived($projectorKeys);
                    }

                    return PreDropVerdict::allow('cold_archive_already_verified');
                }
            }

            $archiveResult = $this->exportCompressAndUpload(
                disk: $disk,
                partitionName: $partitionName,
                archiveKey: $archiveKey,
                manifestKey: $manifestKey,
                from: $from,
                to: $to,
                expectedRowCount: $expectedRowCount,
                minCoveredUntil: $minCoveredUntil,
            );

            if ($archiveResult !== 'ok') {
                return PreDropVerdict::block($archiveResult);
            }

            $readbackVerdict = $this->verifyUploadedArchive($disk, $archiveKey, $manifestKey, $expectedRowCount);
            if ($readbackVerdict !== 'ok') {
                LogChannel::Storage->error('Проверка холодного архива партиции transitions не прошла.', [
                    'parent_table' => $parentTable,
                    'partition' => $partitionName,
                    'disk' => $diskName,
                    'archive_key' => $archiveKey,
                    'reason' => $readbackVerdict,
                ]);

                return PreDropVerdict::block($readbackVerdict);
            }
        } catch (Throwable $failure) {
            LogChannel::Storage->error('Ошибка холодного архива партиции transitions: DROP заблокирован.', [
                'parent_table' => $parentTable,
                'partition' => $partitionName,
                'disk' => $diskName,
                'archive_key' => $archiveKey,
                'error' => $failure->getMessage(),
            ]);

            return PreDropVerdict::block('cold_archive_upload_failed');
        }

        if ($expectedRowCount > 0) {
            $this->transitions->markHistoryArchived($projectorKeys);
        }

        return PreDropVerdict::allow('cold_archive_verified');
    }

    /**
     * @param  Filesystem  $disk
     */
    private function exportCompressAndUpload(
        mixed $disk,
        string $partitionName,
        string $archiveKey,
        string $manifestKey,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        int $expectedRowCount,
        string $minCoveredUntil,
    ): string {
        $rawPath = tempnam(sys_get_temp_dir(), 'prc_tr_raw_');
        $zstPath = tempnam(sys_get_temp_dir(), 'prc_tr_zst_');
        if ($rawPath === false || $zstPath === false) {
            if ($rawPath !== false) {
                @unlink($rawPath);
            }
            if ($zstPath !== false) {
                @unlink($zstPath);
            }

            throw new RuntimeException('Unable to allocate temporary files for cold archive export.');
        }

        try {
            $export = $this->transitions->exportPartitionToCsvFile($partitionName, $rawPath);
            if ($export['row_count'] !== $expectedRowCount) {
                return 'cold_archive_row_count_mismatch';
            }

            $compressed = $this->compressWithZstd($rawPath, $zstPath);
            $archiveSha256 = hash_file('sha256', $zstPath);
            if ($archiveSha256 === false) {
                throw new RuntimeException('Failed to hash compressed archive file.');
            }

            $manifest = [
                'format' => 'prc-transitions-cold-archive/v1',
                'compression' => 'zstd',
                'partition' => $partitionName,
                'from' => $from->setTimezone(new DateTimeZone('UTC'))->format(DateTimeImmutable::ATOM),
                'to' => $to->setTimezone(new DateTimeZone('UTC'))->format(DateTimeImmutable::ATOM),
                'min_checkpoint_covered_until' => $minCoveredUntil,
                'row_count' => $export['row_count'],
                'raw_bytes' => $export['raw_bytes'],
                'raw_sha256' => $export['raw_sha256'],
                'archive_bytes' => $compressed,
                'archive_sha256' => $archiveSha256,
                'min_audit_retention_days' => Config::integer('partitioning.cold_archive.transitions.min_audit_retention_days', 365),
                'archived_at' => Carbon::now('UTC')->toIso8601String(),
            ];

            $stream = fopen($zstPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Failed to open compressed archive for upload.');
            }
            try {
                $uploaded = $disk->put($archiveKey, $stream);
            } finally {
                fclose($stream);
            }
            if (! $uploaded) {
                return 'cold_archive_upload_failed';
            }

            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            if (! $disk->put($manifestKey, $manifestJson)) {
                return 'cold_archive_upload_failed';
            }

            return 'ok';
        } finally {
            @unlink($rawPath);
            @unlink($zstPath);
        }
    }

    /**
     * @param  Filesystem  $disk
     */
    private function verifyUploadedArchive(mixed $disk, string $archiveKey, string $manifestKey, int $expectedRowCount): string
    {
        $manifestRaw = $disk->get($manifestKey);
        if (! is_string($manifestRaw) || $manifestRaw === '') {
            return 'cold_archive_manifest_invalid';
        }
        $manifest = json_decode($manifestRaw, true);
        if (! is_array($manifest)) {
            return 'cold_archive_manifest_invalid';
        }
        if (($manifest['row_count'] ?? null) !== $expectedRowCount) {
            return 'cold_archive_row_count_mismatch';
        }
        $expectedArchiveSha = $manifest['archive_sha256'] ?? null;
        $expectedRawSha = $manifest['raw_sha256'] ?? null;
        if (! is_string($expectedArchiveSha) || ! is_string($expectedRawSha)) {
            return 'cold_archive_manifest_invalid';
        }

        $archiveBytes = $disk->get($archiveKey);
        if (! is_string($archiveBytes)) {
            return 'cold_archive_readback_failed';
        }
        if (! hash_equals($expectedArchiveSha, hash('sha256', $archiveBytes))) {
            return 'cold_archive_sha256_mismatch';
        }

        $rawBytes = $this->decompressWithZstd($archiveBytes);
        if (! hash_equals($expectedRawSha, hash('sha256', $rawBytes))) {
            return 'cold_archive_sha256_mismatch';
        }

        $csvRows = self::countCsvDataRows($rawBytes);
        if ($csvRows !== $expectedRowCount) {
            return 'cold_archive_row_count_mismatch';
        }

        return 'ok';
    }

    private function compressWithZstd(string $sourcePath, string $targetPath): int
    {
        if (function_exists('zstd_compress')) {
            $raw = file_get_contents($sourcePath);
            if (! is_string($raw)) {
                throw new RuntimeException('Failed to read raw CSV file for zstd compression.');
            }
            $compressed = zstd_compress($raw, 3);
            if (! is_string($compressed)) {
                throw new RuntimeException('zstd_compress failed.');
            }
            $written = file_put_contents($targetPath, $compressed);
            if ($written === false || $written !== strlen($compressed)) {
                throw new RuntimeException('Failed to write zstd archive file.');
            }

            return $written;
        }

        $command = sprintf(
            'zstd -q -f -o %s %s',
            escapeshellarg($targetPath),
            escapeshellarg($sourcePath),
        );
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        if ($exitCode !== 0 || ! is_file($targetPath)) {
            throw new RuntimeException('zstd CLI compression failed with exit code '.$exitCode);
        }

        $size = filesize($targetPath);
        if ($size === false) {
            throw new RuntimeException('Cannot determine size of compressed archive.');
        }

        return $size;
    }

    private function decompressWithZstd(string $archiveBytes): string
    {
        if (function_exists('zstd_uncompress')) {
            $raw = zstd_uncompress($archiveBytes);
            if (! is_string($raw)) {
                throw new RuntimeException('zstd_uncompress failed.');
            }

            return $raw;
        }

        $tmpZst = tempnam(sys_get_temp_dir(), 'prc_tr_verify_zst_');
        $tmpRaw = tempnam(sys_get_temp_dir(), 'prc_tr_verify_raw_');
        if ($tmpZst === false || $tmpRaw === false) {
            if ($tmpZst !== false) {
                @unlink($tmpZst);
            }
            if ($tmpRaw !== false) {
                @unlink($tmpRaw);
            }
            throw new RuntimeException('Unable to allocate temporary files for zstd verification.');
        }

        try {
            file_put_contents($tmpZst, $archiveBytes);
            $command = sprintf(
                'zstd -d -q -f -o %s %s',
                escapeshellarg($tmpRaw),
                escapeshellarg($tmpZst),
            );
            $output = [];
            $exitCode = 0;
            exec($command, $output, $exitCode);
            if ($exitCode !== 0 || ! is_file($tmpRaw)) {
                throw new RuntimeException('zstd CLI decompression failed with exit code '.$exitCode);
            }
            $raw = file_get_contents($tmpRaw);
            if (! is_string($raw)) {
                throw new RuntimeException('Failed to read decompressed archive bytes.');
            }

            return $raw;
        } finally {
            @unlink($tmpZst);
            @unlink($tmpRaw);
        }
    }

    private static function countCsvDataRows(string $csvContent): int
    {
        if ($csvContent === '') {
            return 0;
        }
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Failed to open memory stream for CSV verification.');
        }
        try {
            fwrite($stream, $csvContent);
            rewind($stream);
            $totalRows = 0;
            while (fgetcsv($stream, 0, ',', '"', '') !== false) {
                $totalRows++;
            }

            return max(0, $totalRows - 1);
        } finally {
            fclose($stream);
        }
    }

    private function archiveKey(string $prefix, string $partitionName): string
    {
        $safeName = str_replace('.', '_', $partitionName);

        return trim($prefix, '/').'/'.$safeName.'.csv.zst';
    }

    private function manifestKey(string $prefix, string $partitionName): string
    {
        $safeName = str_replace('.', '_', $partitionName);

        return trim($prefix, '/').'/'.$safeName.'.manifest.json';
    }

    private function resolveArchiveDisk(): string
    {
        $disk = config('partitioning.cold_archive.transitions.disk', 's3');

        return is_string($disk) && $disk !== '' ? $disk : 's3';
    }

    private function resolveArchivePrefix(): string
    {
        $prefix = config('partitioning.cold_archive.transitions.prefix', 'archive/prc_process_transitions');

        return is_string($prefix) && $prefix !== '' ? $prefix : 'archive/prc_process_transitions';
    }

    private function resolveMinTtlDays(string $parentTable): int
    {
        $unqualified = str_contains($parentTable, '.')
            ? substr($parentTable, (int) strrpos($parentTable, '.') + 1)
            : $parentTable;

        $tables = config('partitioning.tables');
        $spec = is_array($tables) ? ($tables[$parentTable] ?? $tables[$unqualified] ?? null) : null;

        if (is_array($spec)) {
            if (is_int($spec['retention_days'] ?? null)) {
                return max(self::MIN_TTL_DAYS, $spec['retention_days']);
            }
            if (is_int($spec['retention_months'] ?? null)) {
                return max(self::MIN_TTL_DAYS, $spec['retention_months'] * 30);
            }
            if (is_int($spec['retention_hours'] ?? null)) {
                return max(self::MIN_TTL_DAYS, intdiv($spec['retention_hours'], 24));
            }
        }

        return self::DEFAULT_TTL_DAYS;
    }
}
