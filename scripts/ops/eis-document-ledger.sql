-- psql -X -q --csv -v ON_ERROR_STOP=1 -f scripts/ops/eis-document-ledger.sql >ledger.csv
-- Keep the output private. Archive member paths may contain personal data.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
-- Full reconciliation on a restored catalog with potentially stale statistics.
SET LOCAL enable_nestloop = off;
WITH stages AS (
    SELECT coalesce(w.document_id,v.document_id) AS document_id, w.id, w.stage, w.state,
        w.reason_code, w.last_error_code, w.due_at, w.execution_attempts, w.updated_at
    FROM prc_process_work w
    LEFT JOIN prc_analysis_windows aw ON aw.id=w.analysis_window_id
    LEFT JOIN prc_analysis_runs ar ON ar.id=coalesce(aw.run_id,w.analysis_run_id)
    LEFT JOIN prc_document_versions v ON v.id=coalesce(w.document_version_id,ar.document_version_id)
    JOIN prc_documents d ON d.id=coalesce(w.document_id,v.document_id)
    WHERE w.stage IN ('download','prepare','screening','extraction','publication')
      AND (w.document_id IS NOT NULL OR v.id=d.current_version_id)
      AND (ar.id IS NULL OR ar.id=v.current_analysis_run_id)
), work AS (
    SELECT DISTINCT ON (document_id) * FROM stages ORDER BY document_id,
        updated_at DESC, id DESC
), positions AS (
    SELECT estimate_id, count(*) AS stored FROM prc_estimate_items GROUP BY estimate_id
), estimates AS (
    SELECT e.document_version_id, e.analysis_run_id, array_agg(e.id ORDER BY e.id) AS ids,
        array_agg(e.duplicate_of_estimate_id) FILTER (WHERE e.duplicate_of_estimate_id IS NOT NULL) AS duplicate_of,
        bool_and(coalesce(e.validation_status='valid' AND e.verified_at IS NOT NULL
            AND e.duplicate_of_estimate_id IS NULL AND e.rows_expected>0
            AND e.rows_expected=e.rows_extracted AND e.rows_extracted=i.stored,false)) AS reviewed
    FROM prc_estimates e LEFT JOIN positions i ON i.estimate_id=e.id GROUP BY 1,2
), inventory AS (
    SELECT v.parent_version_id, count(*) AS members, array_agg(v.document_id ORDER BY v.document_id) AS children
    FROM prc_document_versions v JOIN prc_documents d ON d.current_version_id=v.id AND d.id=v.document_id
    WHERE v.parent_version_id IS NOT NULL AND d.removed_at IS NULL GROUP BY 1
), ledger AS (
    SELECT lots.candidates AS card_lots, coalesce(pd.procurement_id,d.procurement_id) AS procurement, p.current_revision_id AS card_revision,
        d.first_seen_revision_id AS observed_revision, d.id AS document, d.status, d.removed_at, pd.removed_at AS link_removed,
        encode(sha256(convert_to(d.access_descriptor->>'url','UTF8')),'hex') AS url_sha256,
        v.id AS version, v.revision_no, encode(v.content_hash,'hex') AS sha256, v.size_bytes,
        v.parent_version_id, encode(parent.content_hash,'hex') AS parent_sha256, v.normalized_entry_path,
        d.deduplicated_by_document_id AS canonical_document, canonical.current_version_id AS canonical_version,
        cv.published_analysis_run_id AS canonical_publication, b.evicted_at, a.id AS analysis, a.screening_disposition,
        v.published_analysis_run_id AS publication, e.ids AS estimates, e.duplicate_of, r.id AS representation,
        r.meta->'position_manifest'->>'algorithm_version' AS algorithm,
        r.meta->'position_manifest'->>'confidence' AS confidence,
        ir.payload->>'exact' AS ir_exact, inv.members, manifest.payload->>'skipped' AS skipped, manifest.payload->'exclusions' AS exclusions,
        d.attempts, d.next_retry_at, d.unprocessable_reason, w.id AS work, w.stage, w.state,
        w.reason_code, w.last_error_code, w.due_at, w.execution_attempts,
        CASE
        WHEN pd.document_id IS NULL THEN 'missing_membership'
        WHEN d.removed_at IS NOT NULL OR pd.removed_at IS NOT NULL THEN 'removed'
        WHEN d.failed_permanently OR d.status='unprocessable' THEN 'repair_required'
        WHEN d.status='deduplicated_sibling' THEN 'check_canonical_or_volume'
        WHEN v.id IS NULL THEN 'download_pending'
        WHEN b.id IS NULL OR b.content_hash<>v.content_hash OR b.size_bytes<>v.size_bytes OR b.deletion_marked_at IS NOT NULL THEN 'verify_blob'
        WHEN d.status='expanded' THEN CASE WHEN inv.members IS NULL THEN 'empty_archive'
            WHEN manifest.payload->'complete' IS DISTINCT FROM 'true'::jsonb OR manifest.payload->'children' IS DISTINCT FROM to_jsonb(inv.children)
              OR manifest.payload->>'skipped' IS DISTINCT FROM '0' THEN 'verify_inventory' ELSE 'verify_descendants' END
        WHEN d.status<>'prepared' THEN 'prepare_pending'
        WHEN r.id IS NULL OR r.coverage_manifest->>'complete' IS DISTINCT FROM 'true'
            OR r.coverage_manifest->'missing' IS DISTINCT FROM '[]'::jsonb THEN 'verify_representation'
        WHEN a.screening_disposition IS NULL THEN 'screening_pending'
        WHEN a.screening_disposition IN ('ignore','retain') THEN 'check_negative'
        WHEN a.screening_disposition<>'extract' THEN 'review'
        WHEN a.publication_status<>'published' OR v.published_analysis_run_id IS DISTINCT FROM a.id OR e.ids IS NULL THEN 'extraction_pending'
        WHEN NOT e.reviewed OR r.meta->'position_manifest'->>'confidence' IS DISTINCT FROM 'exact'
          OR res.coverage_verified IS NOT TRUE OR res.source_blob_sha256 IS DISTINCT FROM v.content_hash
          OR res.recipe_hash IS DISTINCT FROM a.recipe_hash THEN 'verify_publication'
        ELSE 'check_anchors_and_ir' END AS next_action
    FROM prc_documents d
    LEFT JOIN prc_procurement_documents pd ON pd.document_id=d.id
    LEFT JOIN prc_procurements p ON p.id=coalesce(pd.procurement_id,d.procurement_id)
    LEFT JOIN (SELECT procurement_id,array_agg(id ORDER BY id) AS candidates FROM prc_lots GROUP BY procurement_id) lots
        ON lots.procurement_id=p.id
    LEFT JOIN prc_document_versions v ON v.id=d.current_version_id AND v.document_id=d.id
    LEFT JOIN prc_document_versions parent ON parent.id=v.parent_version_id
    LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
    LEFT JOIN prc_documents canonical ON canonical.id=d.deduplicated_by_document_id
    LEFT JOIN prc_document_versions cv ON cv.id=canonical.current_version_id
    LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id AND a.document_version_id=v.id
    LEFT JOIN prc_document_representations r ON r.id=a.representation_id AND r.document_version_id=v.id
    LEFT JOIN prc_analysis_document_results res ON res.analysis_run_id=a.id
    LEFT JOIN estimates e ON e.document_version_id=v.id AND e.analysis_run_id=a.id
    LEFT JOIN inventory inv ON inv.parent_version_id=v.id
    LEFT JOIN prc_document_version_runtime_states manifest ON manifest.document_version_id=v.id AND manifest.namespace='archive_inventory'
    LEFT JOIN prc_document_version_runtime_states ir ON ir.document_version_id=v.id AND ir.namespace='document_ir_receipt'
    LEFT JOIN work w ON w.document_id=d.id
)
SELECT * FROM ledger ORDER BY procurement,document;
COMMIT;
