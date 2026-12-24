<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Dedup;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class DocumentSiblingRepository
{
    /** @return list<LedgerRow> */
    public function procurementsWithSuppressions(?int $afterProcurementId = null, ?int $limit = null): array
    {
        $bindings = [DocumentStatus::DeduplicatedSibling->value];
        $cursorSql = '';
        if ($afterProcurementId !== null) {
            $cursorSql = ' AND procurement_id > ?';
            $bindings[] = $afterProcurementId;
        }
        $limitSql = '';
        if ($limit !== null) {
            $limitSql = ' LIMIT ?';
            $bindings[] = max(1, $limit);
        }

        return LedgerRow::all(
            "SELECT DISTINCT procurement_id
             FROM prc_documents
             WHERE procurement_id IS NOT NULL
               AND (status = ? OR deduplicated_by_document_id IS NOT NULL)
               {$cursorSql}
             ORDER BY procurement_id ASC{$limitSql}",
            $bindings,
        );
    }

    public function clearSuppression(int $docId): int
    {
        return DB::update(
            'UPDATE prc_documents SET deduplicated_by_document_id = NULL, deduplication_reason = NULL, updated_at = clock_timestamp() WHERE id = ?',
            [$docId],
        );
    }

    public function canonicalHead(int $procurementId, int $canonId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT d.current_version_id, d.status, d.removed_at,
                    EXISTS (
                        SELECT 1 FROM prc_procurement_documents pd
                        WHERE pd.procurement_id = ? AND pd.document_id = d.id AND pd.removed_at IS NOT NULL
                    ) AS link_removed
             FROM prc_documents d
             WHERE d.id = ?',
            [$procurementId, $canonId],
        );
    }

    public function canonicalRepresentation(int $boundCanonVersionId): ?LedgerRow
    {
        $kindStructuredXml = RepresentationKind::StructuredXml->value;
        $kindTextGrid = RepresentationKind::TextGrid->value;

        return LedgerRow::one(
            "SELECT r.kind, r.coverage_manifest::text AS coverage_manifest, r.meta::text AS meta_json
             FROM prc_document_representations r
             WHERE r.document_version_id = ? AND r.range_key = 'complete'
               AND r.kind IN ('{$kindStructuredXml}', '{$kindTextGrid}')
               AND r.coverage_manifest_schema_version = 1
             ORDER BY CASE r.kind WHEN '{$kindStructuredXml}' THEN 1 ELSE 2 END, r.id DESC
             LIMIT 1",
            [$boundCanonVersionId],
        );
    }

    public function restoreStatus(string $targetStatus, int $docId): int
    {
        return DB::update(
            'UPDATE prc_documents
             SET status = ?, deduplicated_by_document_id = NULL, deduplication_reason = NULL, updated_at = clock_timestamp()
             WHERE id = ?',
            [$targetStatus, $docId],
        );
    }

    /** @return list<LedgerRow> */
    public function lockPreparedCandidates(int $procurementId): array
    {
        return $this->preparedCandidates($procurementId, lock: true);
    }

    /** @return list<LedgerRow> */
    public function preparedCandidates(int $procurementId, bool $lock = false): array
    {
        $documentPrepared = DocumentStatus::Prepared->value;
        $kindTextGrid = RepresentationKind::TextGrid->value;
        $kindStructuredXml = RepresentationKind::StructuredXml->value;
        $kindText = RepresentationKind::Text->value;

        return LedgerRow::all(
            "SELECT d.id, d.parent_document_id, d.title, d.extension, d.current_version_id,
                    v.current_analysis_run_id, d.head_generation, d.deduplicated_by_document_id,
                    r.id AS repr_id, encode(r.content_hash, 'hex') AS repr_hash, r.blob_id,
                    r.kind AS repr_kind, r.disk AS repr_disk, r.storage_path AS repr_path,
                    r.size_bytes AS repr_size, r.coverage_manifest::text AS coverage_manifest,
                    r.meta::text AS repr_meta
             FROM prc_documents d
             JOIN prc_document_versions v ON v.id = d.current_version_id
             JOIN prc_document_representations r ON r.id = (
                 SELECT s.id FROM prc_document_representations s
                 WHERE s.document_version_id = v.id
                   AND s.range_key = 'complete'
                   AND s.kind IN ('{$kindStructuredXml}', '{$kindTextGrid}', '{$kindText}')
                   AND s.coverage_manifest_schema_version = 1
                 ORDER BY CASE s.kind WHEN '{$kindStructuredXml}' THEN 1 WHEN '{$kindTextGrid}' THEN 2 ELSE 3 END, s.id DESC
                 LIMIT 1
             )
             JOIN prc_document_blobs b ON b.id=r.blob_id AND b.deletion_marked_at IS NULL
               AND b.content_hash=r.content_hash AND b.size_bytes=r.size_bytes
               AND b.disk=r.disk AND b.object_key=r.storage_path
             WHERE d.procurement_id = ?
               AND d.removed_at IS NULL
               AND d.status = '{$documentPrepared}'
               AND NOT EXISTS (
                   SELECT 1 FROM prc_procurement_documents pd
                   WHERE pd.procurement_id = ? AND pd.document_id = d.id AND pd.removed_at IS NOT NULL
               )
             ORDER BY d.id ASC".($lock ? ' FOR UPDATE OF d,v FOR SHARE OF r,b' : ''),
            [$procurementId, $procurementId],
        );
    }

    /** @return list<LedgerRow> */
    public function lockSuppressedDocuments(int $procurementId): array
    {
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['agelto.procurement_prepared_dedup:'.$procurementId]);

        return LedgerRow::all(
            'SELECT d.id, d.status, d.current_version_id, d.deduplicated_by_document_id, d.deduplication_reason
             FROM prc_documents d
             WHERE d.procurement_id = ?
               AND (d.status = ? OR d.deduplicated_by_document_id IS NOT NULL)
             ORDER BY d.id ASC
             FOR UPDATE OF d',
            [$procurementId, DocumentStatus::DeduplicatedSibling->value],
        );
    }

    public function suppressPrepared(int $canonicalId, string $reason, int $docId, int $versionId): int
    {
        return DB::update(
            "UPDATE prc_documents
             SET status = '".DocumentStatus::DeduplicatedSibling->value."',
                 deduplicated_by_document_id = ?,
                 deduplication_reason = ?,
                 updated_at = clock_timestamp()
             WHERE id = ? AND status = '".DocumentStatus::Prepared->value."' AND current_version_id = ? AND deduplicated_by_document_id IS NULL",
            [$canonicalId, $reason, $docId, $versionId],
        );
    }
}
