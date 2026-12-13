<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Dedup;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Database\PostgresBulkInserter;
use Illuminate\Support\Facades\DB;

final readonly class EstimateSiblingRepository
{
    private const int FINGERPRINT_BATCH_SIZE = 64;

    private const int UPDATE_BATCH_SIZE = 500;

    private static function activePrimaryEstimateSqlFilter(): string
    {
        return "NOT EXISTS (
                    SELECT 1 FROM prc_procurement_documents pd
                    WHERE pd.procurement_id = e.procurement_id
                      AND pd.document_id = d.id
                      AND pd.removed_at IS NOT NULL
                )
                AND (
                    (
                        e.analysis_run_id IS NOT NULL
                        AND v.published_analysis_run_id = e.analysis_run_id
                        AND EXISTS (
                            SELECT 1 FROM prc_analysis_runs ar
                            WHERE ar.id = e.analysis_run_id
                              AND ar.publication_status = 'published'
                        )
                    )
                    OR (
                        e.analysis_run_id IS NULL
                        AND e.analysis_id IS NOT NULL
                        AND v.published_analysis_run_id IS NULL
                        AND EXISTS (
                            SELECT 1 FROM prc_ai_analyses a
                            WHERE a.id = e.analysis_id
                              AND a.superseded_at IS NULL
                        )
                    )
                )";
    }

    /** @param  array<int, int|null>  $changes  ID заблокированной сметы → новый канон или NULL. */
    public function updateDuplicates(array $changes): int
    {
        $updated = 0;
        foreach (array_chunk($changes, self::UPDATE_BATCH_SIZE, preserve_keys: true) as $batch) {
            $updated += DB::update(
                'UPDATE prc_estimates e
                 SET duplicate_of_estimate_id = links.canonical_id, updated_at = clock_timestamp()
                 FROM unnest(?::bigint[], ?::bigint[]) AS links(id, canonical_id)
                 WHERE e.id = links.id AND e.duplicate_of_estimate_id IS DISTINCT FROM links.canonical_id',
                [PostgresBulkInserter::pgIntArray(array_keys($batch)), PostgresBulkInserter::pgIntArray(array_values($batch))],
            );
        }

        return $updated;
    }

    /**
     * Два независимых предела на одну смету. UNION ALL не перемножает разделы и позиции.
     *
     * @param  list<int>  $estimateIds
     * @return \Generator<int, LedgerRow>
     */
    public function fingerprintRows(array $estimateIds): \Generator
    {
        foreach (array_chunk($estimateIds, self::FINGERPRINT_BATCH_SIZE) as $batch) {
            yield from LedgerRow::cursor(
                'SELECT e.id AS estimate_id, part.title, part.code, part.name
                 FROM unnest(?::bigint[]) AS e(id)
                 CROSS JOIN LATERAL (
                     (SELECT title, NULL::text AS code, NULL::text AS name
                      FROM prc_estimate_sections WHERE estimate_id = e.id ORDER BY position, id LIMIT 50)
                     UNION ALL
                     (SELECT NULL::text, code, name
                      FROM prc_estimate_items WHERE estimate_id = e.id ORDER BY row_index LIMIT 50)
                 ) AS part',
                [PostgresBulkInserter::pgIntArray($batch)],
            );
        }
    }

    /** @return list<LedgerRow> */
    public function lockEstimateCandidates(int $procurementId): array
    {
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['agelto.procurement_estimate_dedup:'.$procurementId]);

        $primaryFilter = self::activePrimaryEstimateSqlFilter();

        return LedgerRow::all(
            "SELECT e.id, e.estimate_number,
                    e.total_amount::text AS total_amount, e.currency,
                    e.duplicate_of_estimate_id,
                    d.id AS document_id, d.title AS document_title, d.extension AS document_extension,
                    (SELECT r.meta::text FROM prc_document_representations r
                     WHERE r.document_version_id = e.document_version_id AND r.range_key = 'complete'
                     ORDER BY CASE r.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, r.id DESC LIMIT 1) AS repr_meta,
                    COALESCE(e.rows_extracted, (SELECT count(*) FROM prc_estimate_items i WHERE i.estimate_id = e.id)) AS item_count
             FROM prc_estimates e
             JOIN prc_document_versions v ON v.id = e.document_version_id
             JOIN prc_documents d ON d.id = v.document_id
             WHERE e.procurement_id = ?
               AND d.removed_at IS NULL
               AND d.current_version_id = v.id
               AND {$primaryFilter}
             ORDER BY e.id ASC
             FOR UPDATE OF e",
            [$procurementId],
        );
    }

    /** @return list<LedgerRow> */
    public function canonicalTotals(int $procurementId): array
    {
        $primaryFilter = self::activePrimaryEstimateSqlFilter();

        return LedgerRow::all(
            "SELECT e.total_amount::text AS total_amount, e.currency
             FROM prc_estimates e
             JOIN prc_document_versions v ON v.id = e.document_version_id
             JOIN prc_documents d ON d.id = v.document_id
             WHERE e.procurement_id = ?
               AND e.duplicate_of_estimate_id IS NULL
               AND e.total_amount IS NOT NULL
               AND d.removed_at IS NULL
               AND d.current_version_id = v.id
               AND {$primaryFilter}",
            [$procurementId],
        );
    }
}
