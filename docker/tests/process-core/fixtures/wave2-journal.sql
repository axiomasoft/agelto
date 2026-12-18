-- The old migration is absent from the source tree. Its journal row must survive the upgrade.
INSERT INTO public.migrations (migration, batch) VALUES
    ('2026_12_18_110000_index_process_feeder_candidates', 1),
    ('2026_12_18_120000_remove_auto_download_enabled', 1);
