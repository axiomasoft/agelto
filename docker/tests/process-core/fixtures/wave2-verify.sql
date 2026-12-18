DO $$
BEGIN
    IF (SELECT array_agg(migration::text ORDER BY id) FROM public.migrations) IS DISTINCT FROM ARRAY[
        '2026_12_18_110000_index_process_feeder_candidates',
        '2026_12_18_120000_remove_auto_download_enabled',
        '2026_12_18_130000_create_discovery_schema',
        '2026_12_18_130000_create_ops_supervisor',
        '2026_12_18_130100_create_ops_supervisor_settings',
        '2026_12_18_180000_tune_process_outbox_autovacuum'
    ] OR (SELECT count(*) FROM public.migrations WHERE batch = 1) <> 2 THEN
        RAISE EXCEPTION 'Unexpected Wave 2 migration history';
    END IF;
    IF (SELECT count(*) FROM discovery.policy) <> 1
        OR (SELECT count(*) FROM prc_ops_checks) <> 0
        OR (SELECT count(*) FROM prc_settings WHERE "group" = 'ops_supervisor') <> 10
        OR NOT EXISTS (SELECT FROM prc_settings WHERE "group" = 'ops_supervisor' AND name = 'mode' AND payload::text = '"off"')
        OR NOT EXISTS (SELECT FROM pg_class WHERE oid = 'prc_process_outbox'::regclass
                       AND reloptions @> ARRAY['autovacuum_vacuum_scale_factor=0.01']) THEN
        RAISE EXCEPTION 'Wave 2 upgrade incomplete';
    END IF;
END $$;
