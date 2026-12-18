SELECT json_build_object(
  'ops_settings', (SELECT json_object_agg(name, payload ORDER BY name) FROM public.prc_settings WHERE "group"='ops_supervisor'),
  'discovery_domain', (SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE contypid='discovery.sha256'::regtype),
  'discovery_view', (SELECT pg_get_viewdef('discovery.blacklist'::regclass)),
  'migration_order', (SELECT json_agg(migration ORDER BY id) FROM public.migrations
    WHERE left(migration,17) IN ('2026_10_25_100000','2026_12_18_130000')),
  'extensions', (SELECT coalesce(json_agg(x ORDER BY x.extname), '[]') FROM
    (SELECT extname, extversion, n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace) x),
  'enums', (SELECT coalesce(json_object_agg(enum_name, labels ORDER BY enum_name), '{}') FROM (
    SELECT t.typname AS enum_name, array_agg(e.enumlabel ORDER BY e.enumsortorder) AS labels
    FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace JOIN pg_enum e ON e.enumtypid = t.oid
    WHERE n.nspname IN ('public','discovery') GROUP BY t.typname) x),
  'columns', (SELECT coalesce(json_agg(x ORDER BY x.table_schema,x.table_name,x.ordinal_position), '[]') FROM
    (SELECT table_schema,table_name,column_name,ordinal_position,data_type,udt_name,is_nullable,column_default
     FROM information_schema.columns WHERE table_schema IN ('public','partman','discovery')) x),
  'constraints', (SELECT coalesce(json_agg(x ORDER BY x.schema,x.table_name,x.name), '[]') FROM
    (SELECT n.nspname AS schema,c.relname AS table_name,k.conname AS name,k.contype AS type,
            pg_get_constraintdef(k.oid) AS definition
     FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace
     -- PostgreSQL 18+ also stores NOT NULL as contype 'n'; nullability is already compared via columns.
     WHERE n.nspname IN ('public','partman','discovery') AND k.contype <> 'n') x),
  'indexes', (SELECT coalesce(json_agg(x ORDER BY x.schemaname,x.tablename,x.indexname), '[]') FROM
    (SELECT schemaname,tablename,indexname,indexdef FROM pg_indexes WHERE schemaname IN ('public','partman','discovery')) x),
  'partitions', (SELECT coalesce(json_agg(x ORDER BY x.parent,x.child), '[]') FROM
    (SELECT i.inhparent::regclass::text AS parent,i.inhrelid::regclass::text AS child,
            pg_get_expr(c.relpartbound,c.oid) AS bounds
     FROM pg_inherits i JOIN pg_class c ON c.oid=i.inhrelid JOIN pg_namespace n ON n.oid=c.relnamespace
     WHERE n.nspname='public') x),
  'partman', (SELECT coalesce(json_agg(row_to_json(p) ORDER BY p.parent_table), '[]') FROM partman.part_config p)
);
