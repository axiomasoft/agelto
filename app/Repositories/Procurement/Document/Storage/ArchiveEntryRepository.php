<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

final readonly class ArchiveEntryRepository
{
    public static function parent(int $parentId): ?DocumentVersion
    {
        return DocumentVersion::query()->find($parentId);
    }

    /** @param array<int,int> $frontier
     * @return EloquentCollection<int,DocumentVersion> */
    public static function children(array $frontier): EloquentCollection
    {
        return DocumentVersion::query()
            ->whereIn('parent_version_id', $frontier)
            ->get(['id', 'size_bytes']);
    }

    public static function ancestor(int $parentId): ?DocumentVersion
    {
        return DocumentVersion::query()->find($parentId, ['id', 'parent_version_id']);
    }

    public static function treeUsage(int $rootVersionId): ?LedgerRow
    {
        return LedgerRow::one(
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
    }

    public static function lockRoot(int $rootVersionId): void
    {
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$rootVersionId]);
    }

    /** @return list<LedgerRow> */
    public static function committed(int $parentVersionId): array
    {
        return LedgerRow::all('SELECT normalized_entry_path FROM prc_document_versions WHERE parent_version_id=?', [$parentVersionId]);
    }

    /** @return list<LedgerRow> */
    public static function reserved(int $parentVersionId): array
    {
        return LedgerRow::all('SELECT is_directory, member_key, reserved_bytes FROM prc_archive_entry_reservations WHERE parent_version_id=?', [$parentVersionId]);
    }

    public static function increase(int $parentVersionId, bool $isDirectory, string $key, int $bytes): void
    {
        DB::update(
            'UPDATE prc_archive_entry_reservations SET reserved_bytes=? WHERE parent_version_id=? AND is_directory=? AND member_key=?',
            [$bytes, $parentVersionId, $isDirectory, $key],
        );
    }

    public static function reserve(int $rootVersionId, int $parentVersionId, bool $isDirectory, string $key, int $bytes): void
    {
        DB::insert(
            'INSERT INTO prc_archive_entry_reservations(root_version_id, parent_version_id, is_directory, member_key, reserved_bytes) VALUES (?, ?, ?, ?, ?)',
            [$rootVersionId, $parentVersionId, $isDirectory, $key, $bytes],
        );
    }

    /** @return list<LedgerRow> */
    public static function orderedChildren(int $parentId): array
    {
        return LedgerRow::all(
            'SELECT document_id, normalized_entry_path, child_ordinal, size_bytes
             FROM prc_document_versions
             WHERE parent_version_id = ?
             ORDER BY child_ordinal',
            [$parentId],
        );
    }
}
