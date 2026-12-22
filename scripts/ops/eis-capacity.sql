-- Private hourly snapshots: psql -X -qAt -v ON_ERROR_STOP=1 -f scripts/ops/eis-capacity.sql >>capacity.jsonl
-- Use on each database separately. WAL is cluster-wide. Never sum WAL from databases in the same cluster.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '30s';
WITH relations AS (
    SELECT coalesce(parent.relname, c.relname) AS root, c.oid, s.n_live_tup, s.n_dead_tup
    FROM pg_stat_user_tables s
    JOIN pg_class c ON c.oid=s.relid
    LEFT JOIN pg_inherits inh ON inh.inhrelid=c.oid
    LEFT JOIN pg_class parent ON parent.oid=inh.inhparent
    WHERE c.relkind='r' AND s.schemaname='public'
), sizes AS (
    SELECT root, sum(pg_total_relation_size(oid)) AS total_bytes,
           sum(pg_indexes_size(oid)) AS index_bytes, sum(n_live_tup) AS estimated_live,
           sum(n_dead_tup) AS estimated_dead
    FROM relations GROUP BY root
)
SELECT jsonb_build_object(
    'at', now() AT TIME ZONE 'UTC', 'database', current_database(),
    'database_bytes', pg_database_size(current_database()), 'stats_reset', d.stats_reset,
    'temp_files', d.temp_files, 'temp_bytes', d.temp_bytes, 'deadlocks', d.deadlocks,
    'cluster_wal_bytes', w.wal_bytes, 'wal_reset', w.stats_reset,
    'relations', (SELECT jsonb_object_agg(root,to_jsonb(sizes)-'root') FROM sizes)
)
FROM pg_stat_database d CROSS JOIN pg_stat_wal w WHERE d.datname=current_database();
COMMIT;
