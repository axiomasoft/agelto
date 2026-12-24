-- Historical extraction signals. No original text, money, URLs or person identifiers.
\set ON_ERROR_STOP on
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path = pg_catalog, public;

\if :{?signals}
\else
SELECT count(*) AS estimates, count(DISTINCT e.document_version_id) AS versions,
       count(DISTINCT v.content_hash) AS hashes,
       count(DISTINCT v.document_id) FILTER (WHERE d.parent_document_id IS NULL) AS roots,
       count(DISTINCT v.document_id) FILTER (WHERE d.parent_document_id IS NOT NULL) AS children,
       count(e.rows_expected) AS expected_known, count(e.verified_at) AS verified
FROM prc_estimates e
LEFT JOIN prc_document_versions v ON v.id = e.document_version_id
LEFT JOIN prc_documents d ON d.id = v.document_id;

-- Count physical orphans separately from signs of semantic ownership drift.
SELECT 'items' AS relation, count(*) AS rows, count(DISTINCT i.estimate_id) AS owners,
       count(*) FILTER (WHERE e.id IS NULL) AS orphans,
       count(*) FILTER (WHERE i.section_id IS NOT NULL AND s.estimate_id IS DISTINCT FROM e.id) AS bad_parent
FROM prc_estimate_items i
LEFT JOIN prc_estimates e ON e.id = i.estimate_id
LEFT JOIN prc_estimate_sections s ON s.id = i.section_id
UNION ALL
SELECT 'resources', count(*), count(DISTINCT r.item_id), count(*) FILTER (WHERE i.id IS NULL), NULL
FROM prc_estimate_resources r LEFT JOIN prc_estimate_items i ON i.id = r.item_id
UNION ALL
SELECT 'sections', count(*), count(DISTINCT s.estimate_id), count(*) FILTER (WHERE e.id IS NULL),
       count(*) FILTER (WHERE s.parent_id IS NOT NULL AND p.estimate_id IS DISTINCT FROM s.estimate_id)
FROM prc_estimate_sections s LEFT JOIN prc_estimates e ON e.id = s.estimate_id
LEFT JOIN prc_estimate_sections p ON p.id = s.parent_id
UNION ALL
SELECT 'totals', count(*), count(DISTINCT t.estimate_id), count(*) FILTER (WHERE e.id IS NULL),
       count(*) FILTER (WHERE t.parent_id IS NOT NULL AND p.estimate_id IS DISTINCT FROM t.estimate_id)
FROM prc_estimate_totals t LEFT JOIN prc_estimates e ON e.id = t.estimate_id
LEFT JOIN prc_estimate_totals p ON p.id = t.parent_id;

SELECT count(*) AS estimates,
       count(*) FILTER (WHERE e.rows_extracted IS DISTINCT FROM coalesce(i.n, 0)) AS wrong_item_count,
       count(*) FILTER (WHERE e.rows_expected <> e.rows_extracted) AS coverage_mismatch,
       count(*) FILTER (WHERE i.n IS NULL) AS empty_estimates,
       count(*) FILTER (WHERE i.positions > i.unique_positions) AS repeated_numbers,
       count(*) FILTER (WHERE i.in_section > i.unique_in_section) AS repeated_in_section,
       count(*) FILTER (WHERE i.n <> i.unique_rows) AS repeated_row_indices
FROM prc_estimates e LEFT JOIN (
    SELECT estimate_id, count(*) AS n, count(DISTINCT row_index) AS unique_rows,
           count(source_position_number) AS positions, count(DISTINCT source_position_number) AS unique_positions,
           count(source_position_number) FILTER (WHERE section_id IS NOT NULL) AS in_section,
           count(DISTINCT (section_id, source_position_number))
             FILTER (WHERE section_id IS NOT NULL AND source_position_number IS NOT NULL) AS unique_in_section
    FROM prc_estimate_items GROUP BY estimate_id
) i ON i.estimate_id = e.id;
\endif

WITH owners AS (
    SELECT item_id, count(*) AS n FROM prc_estimate_resources GROUP BY item_id
),
items AS (
    SELECT i.estimate_id, count(*) AS n, sum(coalesce(o.n, 0)) AS resources,
           array_agg(coalesce(o.n, 0) ORDER BY i.row_index, i.id) AS layout,
           bool_or(i.name ~* '^\s*(итого|всего)(\s|$)' AND o.n > 0) AS total_owns_resources
    FROM prc_estimate_items i LEFT JOIN owners o ON o.item_id = i.id GROUP BY i.estimate_id
),
totals AS (
    SELECT estimate_id, count(*) AS n, count(DISTINCT amount) AS distinct_amounts, max(amount) AS amount
    FROM prc_estimate_totals WHERE kind = 'grand_total' GROUP BY estimate_id
),
versions AS (
    SELECT v.document_id AS id, encode(v.content_hash, 'hex') AS sha256, count(*) AS estimates,
           sum(coalesce(i.n, 0)) AS item_count, sum(coalesce(i.resources, 0)) AS resource_count,
           jsonb_agg(coalesce(i.layout, '{}') ORDER BY e.ordinal, e.id) AS layout,
           bool_or(i.n IS NULL) AS empty_estimate,
           bool_or(e.rows_expected <> e.rows_extracted) AS row_mismatch,
           bool_or(i.total_owns_resources) AS total_owns_resources,
           bool_or(t.n = 1 AND t.amount <> e.total_amount) AS total_mismatch,
           bool_or(t.distinct_amounts > 1) AS conflicting_totals
    FROM prc_estimates e JOIN prc_document_versions v ON v.id = e.document_version_id
    LEFT JOIN items i ON i.estimate_id = e.id
    LEFT JOIN totals t ON t.estimate_id = e.id
    GROUP BY v.id, v.document_id, v.content_hash
),
duplicates AS (
    SELECT sha256, count(DISTINCT layout) AS layouts
    FROM versions WHERE sha256 IS NOT NULL GROUP BY sha256 HAVING count(*) > 1
),
signals AS (
    SELECT v.id, v.sha256, v.item_count, v.resource_count, array_remove(ARRAY[
        CASE WHEN v.estimates > 1 THEN 'multiple_estimates' END,
        CASE WHEN v.empty_estimate THEN 'empty_estimate' END,
        CASE WHEN v.row_mismatch THEN 'row_mismatch' END,
        CASE WHEN v.total_owns_resources THEN 'total_owns_resources' END,
        CASE WHEN v.total_mismatch THEN 'total_mismatch' END,
        CASE WHEN v.conflicting_totals THEN 'conflicting_totals' END,
        CASE WHEN d.layouts > 1 THEN 'same_hash_layout_drift' END
    ], NULL) AS signals
    FROM versions v LEFT JOIN duplicates d USING (sha256)
)
\if :{?signals}
SELECT row_to_json(s) FROM signals s WHERE cardinality(signals) > 0 ORDER BY id, sha256;
\else
SELECT flag, count(*) AS versions, count(DISTINCT sha256) AS hashes,
       array_agg(id ORDER BY id) AS document_ids
FROM signals CROSS JOIN LATERAL unnest(signals) flag GROUP BY flag ORDER BY flag;
\endif
COMMIT;
