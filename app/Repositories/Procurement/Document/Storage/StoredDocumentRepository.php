<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class StoredDocumentRepository
{
    public function lockDocument(int $documentId): void
    {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$documentId]);
    }

    public function lockVersion(int $versionId): void
    {
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$versionId]);
    }

    public function version(int $id): DocumentVersion
    {
        return DocumentVersion::query()->findOrFail($id);
    }

    public function representation(int $id): DocumentRepresentation
    {
        return DocumentRepresentation::query()->findOrFail($id);
    }

    public function lockParent(int $parentId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id, procurement_id, platform_id, current_version_id, removed_at FROM prc_documents WHERE id=? FOR UPDATE',
            [$parentId],
        );
    }

    public function ownsVersion(int $parentId, int $versionId): bool
    {
        return DB::table('prc_document_versions')->where('id', $versionId)->where('document_id', $parentId)->exists();
    }

    public function hasEntry(int $parentVersionId, string $entryPath): bool
    {
        return LedgerRow::one(
            'SELECT id FROM prc_document_versions WHERE parent_version_id=? AND normalized_entry_path=?',
            [$parentVersionId, $entryPath],
        ) !== null;
    }

    public function reservation(int $parentVersionId, string $entryPath): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT reserved_bytes FROM prc_archive_entry_reservations WHERE parent_version_id=? AND is_directory=false AND member_key=?',
            [$parentVersionId, $entryPath],
        );
    }

    public function attachChildLocked(Document $parent, LedgerRow $parentRow, int $parentVersionId, string $entryPath, ?string $extension): Document
    {
        $childDepth = $parent->archive_depth + 1;
        $child = Document::query()->firstOrCreate([
            'procurement_id' => $parentRow->nullableInt('procurement_id'),
            'external_id' => $parentVersionId.':'.$entryPath,
        ], [
            'platform_id' => $parentRow->int('platform_id'),
            'parent_document_id' => $parent->id,
            'archive_depth' => $childDepth,
            'title' => basename($entryPath),
            'extension' => $extension,
            'status' => DocumentStatus::Downloaded,
        ]);
        // Parent lock serializes the identity even for NULL procurement_id; child+version commit together.
        $childRow = LedgerRow::one('SELECT id, parent_document_id, removed_at FROM prc_documents WHERE id=? FOR UPDATE', [$child->id])
            ?? throw new \LogicException('Missing archive child document.');
        if ($childRow->nullableInt('parent_document_id') === null) {
            DB::update(
                'UPDATE prc_documents SET parent_document_id=?, archive_depth=? WHERE id=?',
                [$parent->id, $childDepth, $child->id],
            );
        }
        $membershipRows = LedgerRow::all(
            'SELECT procurement_id, removed_at FROM prc_procurement_documents WHERE document_id = ? ORDER BY procurement_id FOR SHARE',
            [$parent->id],
        );
        $activeProcurementIds = [];
        foreach ($membershipRows as $membership) {
            if ($membership->nullableString('removed_at') === null) {
                $activeProcurementIds[] = $membership->int('procurement_id');
            }
        }
        if ($membershipRows === [] && $parentRow->nullableInt('procurement_id') !== null) {
            $activeProcurementIds[] = $parentRow->int('procurement_id');
        }
        if ($childRow->nullableString('removed_at') === null) {
            foreach ($activeProcurementIds as $procurementId) {
                DB::insert(
                    'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
                     VALUES (?, ?, clock_timestamp(), NULL)
                     ON CONFLICT (procurement_id, document_id)
                     DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
                     WHERE prc_procurement_documents.removed_at IS NOT NULL',
                    [$procurementId, $child->id],
                );
            }
        }

        return $child;
    }

    public function lockExpansionParent(int $id): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id, procurement_id, current_version_id FROM prc_documents WHERE id=? FOR UPDATE',
            [$id],
        );
    }

    public function restoreChildren(int $parentId, int $parentVersionId, LedgerRow $parentRow): void
    {
        $membershipRows = LedgerRow::all(
            'SELECT procurement_id, removed_at FROM prc_procurement_documents WHERE document_id = ? ORDER BY procurement_id FOR SHARE',
            [$parentId],
        );
        $activeProcurementIds = [];
        foreach ($membershipRows as $membership) {
            if ($membership->nullableString('removed_at') === null) {
                $activeProcurementIds[] = $membership->int('procurement_id');
            }
        }
        if ($membershipRows === [] && $parentRow->nullableInt('procurement_id') !== null) {
            $activeProcurementIds[] = $parentRow->int('procurement_id');
        }

        $children = LedgerRow::all(
            'SELECT d.id, d.removed_at
             FROM prc_documents d
             JOIN prc_document_versions v ON v.id = d.current_version_id
             WHERE d.parent_document_id = ? AND v.parent_version_id = ?
             ORDER BY d.id
             FOR NO KEY UPDATE OF d',
            [$parentId, $parentVersionId],
        );
        foreach ($children as $child) {
            $childId = $child->int('id');
            if ($child->nullableString('removed_at') !== null) {
                DB::update('UPDATE prc_documents SET removed_at = NULL, updated_at = clock_timestamp() WHERE id = ?', [$childId]);
            }
            foreach ($activeProcurementIds as $procurementId) {
                DB::insert(
                    'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
                     VALUES (?, ?, clock_timestamp(), NULL)
                     ON CONFLICT (procurement_id, document_id)
                     DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
                     WHERE prc_procurement_documents.removed_at IS NOT NULL',
                    [$procurementId, $childId],
                );
            }
        }
    }
}
