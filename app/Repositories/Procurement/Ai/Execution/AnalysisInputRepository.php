<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class AnalysisInputRepository
{
    public function textSource(int $representationId): ?LedgerRow
    {
        return LedgerRow::one("SELECT r.disk,r.storage_path,encode(r.content_hash,'hex') AS hash,r.size_bytes,
                v.id AS version_id,encode(v.content_hash,'hex') AS source_hash,b.evicted_at IS NOT NULL AS evicted
            FROM prc_document_representations r
            JOIN prc_document_versions v ON v.id=r.document_version_id
            LEFT JOIN prc_document_blobs b ON b.id=r.blob_id
            WHERE r.id=?", [$representationId]);
    }

    public function textCoverage(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT coverage_manifest::text AS coverage,coverage_manifest_schema_version AS version FROM prc_document_representations WHERE id=?',
            [$representationId],
        );
    }

    public function kind(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT kind FROM prc_document_representations WHERE id = ?',
            [$representationId],
        );
    }

    public function spreadsheetMetadata(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT r.meta::text AS meta, encode(r.content_hash, \'hex\') AS hash, v.filename
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             WHERE r.id = ?',
            [$representationId],
        );
    }

    /** @return array<array-key, mixed> */
    public function extractionMetadata(int $representationId): array
    {
        $representation = $this->spreadsheetMetadata($representationId);
        $raw = $representation?->nullableString('meta');
        $meta = $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($meta)) {
            return [];
        }
        // Старую подготовку нельзя считать доказательством покрытия новой версии представления.
        if (isset($meta['position_manifest']) && PositionManifest::fromMeta($meta, $representation->string('hash')) === null) {
            if (is_array($meta['position_manifest']) && ($meta['position_manifest']['algorithm_version'] ?? null) === PositionManifest::ALGORITHM) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            unset($meta['position_manifest']);
        }

        return $meta;
    }

    public function routingMetrics(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT r.kind, r.page_count, r.token_estimate, r.size_bytes, r.meta::text AS meta,
                    r.coverage_manifest::text AS coverage_manifest, v.filename
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             WHERE r.id = ?',
            [$representationId],
        );
    }

    public function nativeMetadata(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT r.kind, r.meta::text AS meta, v.filename
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             WHERE r.id = ?',
            [$representationId],
        );
    }

    public function screeningForPassport(string $runId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT screening_result::text AS screening_result, analysis_track FROM prc_analysis_runs WHERE id = ?',
            [$runId],
        );
    }

    public function analysisTrack(string $runId): ?string
    {
        return LedgerRow::one('SELECT analysis_track FROM prc_analysis_runs WHERE id = ?', [$runId])?->nullableString('analysis_track');
    }

    public function publicationCoverage(int $representationId): ?LedgerRow
    {
        return LedgerRow::one('SELECT coverage_manifest,coverage_manifest_schema_version FROM prc_document_representations WHERE id=?', [$representationId]);
    }

    public function hasWindows(string $runId): bool
    {
        return LedgerRow::one('SELECT 1 AS ok FROM prc_analysis_windows WHERE run_id = ? LIMIT 1', [$runId]) !== null;
    }

    public function sourceBlob(int $documentVersionId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT v.filename, b.disk, b.object_key, b.size_bytes, encode(b.content_hash, 'hex') AS blob_hash
             FROM prc_document_versions v
             JOIN prc_document_blobs b ON b.id = v.blob_id
             WHERE v.id = ? AND b.deletion_marked_at IS NULL",
            [$documentVersionId],
        );
    }

    public function pdfSource(int $documentVersionId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT v.filename, b.disk, b.object_key, encode(b.content_hash, 'hex') AS blob_hash
             FROM prc_document_versions v
             JOIN prc_document_blobs b ON b.id = v.blob_id
             WHERE v.id = ? AND b.deletion_marked_at IS NULL",
            [$documentVersionId],
        );
    }

    public static function preparedReference(int $documentVersionId, ?int $representationId = null): ?LedgerRow
    {
        if ($representationId !== null) {
            $kindStructuredXml = RepresentationKind::StructuredXml->value;
            $kindTextGrid = RepresentationKind::TextGrid->value;
            $kindText = RepresentationKind::Text->value;

            return LedgerRow::one(
                "SELECT r.kind, b.disk, b.object_key AS storage_path, b.size_bytes, encode(b.content_hash, 'hex') AS hash
                 FROM prc_document_representations r JOIN prc_document_blobs b ON b.id = r.blob_id
                 WHERE r.document_version_id = ? AND r.id = ? AND b.deletion_marked_at IS NULL
                   AND r.content_hash = b.content_hash AND r.size_bytes = b.size_bytes
                   AND r.kind IN ('{$kindText}', '{$kindTextGrid}', '{$kindStructuredXml}')",
                [$documentVersionId, $representationId],
            );
        }

        $kindTextGrid = RepresentationKind::TextGrid->value;
        $kindText = RepresentationKind::Text->value;
        $kindStructuredXml = RepresentationKind::StructuredXml->value;

        return LedgerRow::one(
            "SELECT kind, disk, storage_path FROM prc_document_representations
             WHERE document_version_id = ? AND kind IN ('{$kindText}', '{$kindTextGrid}', '{$kindStructuredXml}') AND storage_path IS NOT NULL
             ORDER BY CASE kind WHEN '{$kindText}' THEN 0 WHEN '{$kindTextGrid}' THEN 1 ELSE 2 END, id DESC LIMIT 1",
            [$documentVersionId],
        );
    }

    public function screeningMetrics(int $representationId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT kind, page_count, token_estimate, size_bytes, coverage_manifest_schema_version, coverage_manifest::text AS coverage_manifest, meta::text AS meta FROM prc_document_representations WHERE id = ?',
            [$representationId],
        );
    }

    public function hasActiveRequest(string $id): bool
    {
        return LedgerRow::one(
            'SELECT 1 AS ok FROM prc_analysis_llm_requests WHERE work_id=? AND recovery_active LIMIT 1',
            [$id],
        ) !== null;
    }

    public function preview(int $id): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT r.kind, r.mime, r.size_bytes, r.page_count, r.meta::text AS meta,
                    r.coverage_manifest::text AS coverage, v.filename, b.size_bytes AS file_size_bytes
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             JOIN prc_document_blobs b ON b.id = v.blob_id
             WHERE r.id = ?',
            [$id],
        );
    }

    public function screeningMetadata(string $runId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT screening_result->>'document_type' AS doc_type,
                    complexity_tier,
                    screening_result->>'complexity_tier' AS result_tier
             FROM prc_analysis_runs
             WHERE id = ?",
            [$runId],
        );
    }
}
