<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final readonly class ArchiveWorkspaceHelper
{
    public static function copyToLocal(
        Filesystem $disk,
        string $storagePath,
        string $localPath,
        ?ArchiveBudget $budget = null,
        ?float $deadlineAt = null,
    ): void {
        self::assertWithinCopyDeadline(budget: $budget, deadlineAt: $deadlineAt);
        $maxBytes = $budget->maxTotalBytes ?? config()->integer('documents.download.max_bytes');
        if ($maxBytes < 0) {
            throw new \InvalidArgumentException('Лимит размера оригинала должен быть неотрицательным.');
        }
        $reader = ($disk instanceof AwsS3V3Adapter && ($disk->getConfig()['stream_reads'] ?? false) !== true)
            ? Storage::build([...$disk->getConfig(), 'stream_reads' => true])
            : $disk;
        $stream = $reader->readStream($storagePath);

        if (! is_resource($stream)) {
            $subject = $budget === null ? 'Оригинал' : 'Оригинал архива';
            throw new RuntimeException("{$subject} недоступен на диске: {$storagePath}");
        }

        $target = fopen($localPath, 'wb');

        if (! is_resource($target)) {
            fclose($stream);
            throw new RuntimeException("Не удалось открыть временный файл архива: {$localPath}");
        }

        try {
            $written = 0;

            while (! feof($stream)) {
                self::assertWithinCopyDeadline(budget: $budget, deadlineAt: $deadlineAt);
                $chunk = fread($stream, max(1, min(65536, $maxBytes - $written + 1)));

                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new RuntimeException("Ошибка чтения потока: {$storagePath}");
                }

                $written += strlen($chunk);

                if ($written > $maxBytes) {
                    throw $budget === null
                        ? new RuntimeException('превышен допустимый размер оригинала')
                        : new ArchiveValidationException('превышен суммарный размер архива');
                }

                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Не удалось записать временный файл архива: {$localPath}");
                }
            }
        } finally {
            fclose($target);
            fclose($stream);
        }
    }

    private static function assertWithinCopyDeadline(?ArchiveBudget $budget, ?float $deadlineAt): void
    {
        if ($budget !== null) {
            self::assertWithinDeadline($deadlineAt);

            return;
        }

        if ($deadlineAt !== null && microtime(true) >= $deadlineAt) {
            throw OperationBudgetExceeded::forOperation(operation: 'копирования оригинала', availableSeconds: 0, requiredSeconds: 1);
        }
    }

    public static function boundedTimeout(int $configured, ?float $deadlineAt): int
    {
        if ($deadlineAt === null) {
            return $configured;
        }

        $remaining = (int) floor($deadlineAt - microtime(true) - self::persistenceReserveSeconds());

        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: $remaining, requiredSeconds: 1);
        }

        return min($configured, $remaining);
    }

    public static function assertWithinDeadline(?float $deadlineAt): void
    {
        if ($deadlineAt !== null && microtime(true) >= $deadlineAt - self::persistenceReserveSeconds()) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: 0, requiredSeconds: 1);
        }
    }

    /**
     * @return array{int, int, int}
     */
    public static function lineageUsage(DocumentVersion $version): array
    {
        $depth = 0;
        $rootVersionId = $version->id;
        $parentId = $version->parent_version_id;
        $visitedAncestors = [$version->id => true];

        while ($parentId !== null) {
            if (isset($visitedAncestors[$parentId])) {
                break;
            }

            $visitedAncestors[$parentId] = true;
            $depth++;
            $rootVersionId = $parentId;
            $parent = DocumentVersion::query()->find($parentId);
            $parentId = $parent?->parent_version_id;
        }

        if ($depth === 0) {
            return [0, 0, 0];
        }

        $count = 0;
        $bytes = 0;
        $frontier = [$rootVersionId];
        $visited = [$rootVersionId => true];

        while ($frontier !== []) {
            $children = DocumentVersion::query()
                ->whereIn('parent_version_id', $frontier)
                ->get(['id', 'size_bytes']);
            $frontier = [];

            foreach ($children as $child) {
                if (isset($visited[$child->id])) {
                    continue;
                }

                $visited[$child->id] = true;
                $count++;
                $bytes += (int) $child->size_bytes;

                if ($child->id !== $version->id) {
                    $frontier[] = $child->id;
                }
            }
        }

        return [$depth, $count, $bytes];
    }

    public static function rootVersionId(DocumentVersion $version): int
    {
        $currentId = $version->id;
        $parentId = $version->parent_version_id;
        $visited = [$currentId => true];

        while ($parentId !== null) {
            if (isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $currentId = $parentId;
            $parent = DocumentVersion::query()->find($parentId, ['id', 'parent_version_id']);
            $parentId = $parent?->parent_version_id;
        }

        return $currentId;
    }

    /**
     * Counts all committed descendant versions and reserved archive members (entries and bytes)
     * under a root archive version, deduplicated by (parent_version_id, is_directory, member_key).
     *
     * @return array{0: int, 1: int}
     */
    public static function treeUsage(int $rootVersionId): array
    {
        $row = LedgerRow::one(
            <<<'SQL'
            WITH RECURSIVE descendants AS (
                SELECT id, parent_version_id, normalized_entry_path, size_bytes
                FROM prc_document_versions
                WHERE parent_version_id = ?
                UNION
                SELECT v.id, v.parent_version_id, v.normalized_entry_path, v.size_bytes
                FROM prc_document_versions v
                JOIN descendants d ON v.parent_version_id = d.id
            ),
            combined AS (
                SELECT parent_version_id, normalized_entry_path AS member_key, size_bytes::bigint AS bytes
                FROM descendants
                UNION ALL
                SELECT r.parent_version_id, r.member_key, r.reserved_bytes::bigint AS bytes
                FROM prc_archive_entry_reservations r
                WHERE r.root_version_id = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM descendants d
                      WHERE d.parent_version_id = r.parent_version_id
                        AND r.is_directory = false
                        AND d.normalized_entry_path = r.member_key
                  )
            )
            SELECT COUNT(*)::bigint AS cnt, COALESCE(SUM(bytes), 0)::bigint AS bytes
            FROM combined
            SQL,
            [$rootVersionId, $rootVersionId],
        );

        return [$row?->int('cnt') ?? 0, $row?->int('bytes') ?? 0];
    }

    /**
     * Reserves shared entry and byte allowance under the root archive lock BEFORE extracting/uploading.
     * Keyed by stable (parent_version_id, is_directory, member_key) so retries reuse existing charges.
     *
     * @param  list<array{isDirectory: bool, memberKey: string, reservedBytes: int}>  $members
     */
    public static function reserveRootMembersLocked(
        int $rootVersionId,
        int $parentVersionId,
        ArchiveBudget $rootBudget,
        array $members,
    ): void {
        if ($members === []) {
            return;
        }
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$rootVersionId]);

        $committed = [];
        foreach (LedgerRow::all('SELECT normalized_entry_path FROM prc_document_versions WHERE parent_version_id=?', [$parentVersionId]) as $row) {
            $path = $row->nullableString('normalized_entry_path');
            if ($path !== null) {
                $committed[$path] = true;
            }
        }

        $existing = [0 => [], 1 => []];
        foreach (LedgerRow::all('SELECT is_directory, member_key, reserved_bytes FROM prc_archive_entry_reservations WHERE parent_version_id=?', [$parentVersionId]) as $row) {
            $existing[$row->bool('is_directory') ? 1 : 0][$row->string('member_key')] = $row->int('reserved_bytes');
        }

        [$usedEntries, $usedBytes] = self::treeUsage($rootVersionId);

        foreach ($members as $member) {
            $isDirectory = $member['isDirectory'];
            $dirFlag = $isDirectory ? 1 : 0;
            $key = $member['memberKey'];
            $bytes = max(0, $member['reservedBytes']);

            if (! $isDirectory && isset($committed[$key])) {
                continue;
            }

            if (isset($existing[$dirFlag][$key])) {
                $previousBytes = $existing[$dirFlag][$key];
                $deltaBytes = max(0, $bytes - $previousBytes);
                if ($usedBytes + $deltaBytes > $rootBudget->maxTotalBytes) {
                    throw new ArchiveValidationException('превышен суммарный размер архива');
                }
                if ($deltaBytes > 0) {
                    DB::update(
                        'UPDATE prc_archive_entry_reservations SET reserved_bytes=? WHERE parent_version_id=? AND is_directory=? AND member_key=?',
                        [$bytes, $parentVersionId, $isDirectory, $key],
                    );
                    $existing[$dirFlag][$key] = $bytes;
                    $usedBytes += $deltaBytes;
                }

                continue;
            }

            if ($usedEntries + 1 > $rootBudget->maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива');
            }
            if ($usedBytes + $bytes > $rootBudget->maxTotalBytes) {
                throw new ArchiveValidationException('превышен суммарный размер архива');
            }

            DB::insert(
                'INSERT INTO prc_archive_entry_reservations(root_version_id, parent_version_id, is_directory, member_key, reserved_bytes) VALUES (?, ?, ?, ?, ?)',
                [$rootVersionId, $parentVersionId, $isDirectory, $key, $bytes],
            );
            $existing[$dirFlag][$key] = $bytes;
            $usedEntries++;
            $usedBytes += $bytes;
        }
    }

    private static function persistenceReserveSeconds(): int
    {
        $reserve = config('documents.format_tools.persistence_seconds', 120);

        return is_int($reserve) && $reserve >= 0 ? $reserve : 120;
    }
}
