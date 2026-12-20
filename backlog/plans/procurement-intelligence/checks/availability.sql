WITH heads AS (
  SELECT d.procurement_id AS pid, v.id AS vid, v.published_analysis_run_id AS published,
         v.blob_id, d.parent_document_id
  FROM prc_documents d
  JOIN prc_document_versions v ON v.id = d.current_version_id AND v.document_id = d.id
  JOIN prc_procurements p ON p.id = d.procurement_id AND p.platform_id = d.platform_id
  JOIN prc_platforms pf ON pf.id = p.platform_id AND pf.is_public AND pf.code = 'eis'
  WHERE d.removed_at IS NULL AND d.deduplicated_by_document_id IS NULL
    AND NOT EXISTS (
      SELECT 1 FROM prc_procurement_documents pd
      WHERE pd.procurement_id = p.id AND pd.document_id = d.id AND pd.removed_at IS NOT NULL
    )
), screen AS (
  SELECT h.*, a.document_type
  FROM heads h JOIN prc_ai_analyses a ON a.document_version_id = h.vid
  WHERE a.step = 'screening' AND a.status = 'succeeded' AND a.superseded_at IS NULL
), tz AS (
  SELECT s.pid, s.vid, s.parent_document_id IS NOT NULL AS child,
    b.verified_at IS NOT NULL AND b.evicted_at IS NULL AND b.deletion_marked_at IS NULL AS original,
    EXISTS (
      SELECT 1 FROM prc_document_representations r JOIN prc_document_blobs rb ON rb.id = r.blob_id
      WHERE r.document_version_id = s.vid AND r.kind = 'text'
        AND rb.verified_at IS NOT NULL AND rb.evicted_at IS NULL AND rb.deletion_marked_at IS NULL
    ) AS has_text
  FROM screen s LEFT JOIN prc_document_blobs b ON b.id = s.blob_id
  WHERE s.document_type = 'tech_spec'
), sm AS (
  SELECT DISTINCT h.pid
  FROM heads h JOIN prc_estimates e ON e.document_version_id = h.vid AND e.procurement_id = h.pid
  WHERE e.duplicate_of_estimate_id IS NULL AND (
    e.analysis_run_id = h.published OR
    (e.analysis_run_id IS NULL AND h.published IS NULL AND EXISTS (
      SELECT 1 FROM prc_ai_analyses old WHERE old.id = e.analysis_id AND old.superseded_at IS NULL
    ))
  )
), packs AS (
  SELECT t.pid, bool_or(t.has_text AND t.original) AS pair_available,
    EXISTS (SELECT 1 FROM sm WHERE sm.pid = t.pid) AS has_estimate,
    EXISTS (SELECT 1 FROM screen s WHERE s.pid = t.pid AND s.document_type = 'contract_draft') AS has_draft
  FROM tz t GROUP BY t.pid
)
SELECT now() AS at_utc_offset, (SELECT count(*) FROM heads) AS heads,
  (SELECT count(*) FROM tz) AS tz_versions,
  (SELECT count(*) FROM tz WHERE child) AS tz_children,
  (SELECT count(*) FROM tz WHERE original AND has_text) AS both,
  (SELECT count(*) FROM tz WHERE NOT original AND has_text) AS text_only,
  (SELECT count(*) FROM tz WHERE original AND NOT has_text) AS original_only,
  (SELECT count(*) FROM tz WHERE NOT original AND NOT has_text) AS neither,
  count(*) AS tz_packs,
  count(*) FILTER (WHERE has_estimate) AS with_estimate,
  count(*) FILTER (WHERE has_estimate AND has_draft) AS triples,
  count(*) FILTER (WHERE has_estimate AND has_draft AND pair_available) AS pilot_candidates,
  count(*) FILTER (WHERE NOT has_estimate AND pair_available) AS no_estimate_candidates
FROM packs;
