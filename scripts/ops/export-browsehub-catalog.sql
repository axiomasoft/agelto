-- psql -XqAt -v ON_ERROR_STOP=1. Redirect only to a private 0600 file outside Git.
-- The target will rebuild generation and apply state. No bearer token, leases or tasks.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM bh_workstations) OR EXISTS (
        SELECT FROM bh_workstations w
        LEFT JOIN bh_profile_bindings b ON b.workstation_id=w.id
        LEFT JOIN pxm_routes r ON r.id::text=b.route_ref AND r.tenant_key='system'
        LEFT JOIN pxm_route_profiles p ON p.tenant_key='system' AND p.profile_key=w.route_pool_key
        LEFT JOIN pxm_route_profile_members m ON m.route_id=r.id AND m.profile_id=p.id
        WHERE b.id IS NULL OR b.namespace <> 'eis' OR b.auto_managed
           OR COALESCE(b.metadata->>'driver_kind','') NOT IN ('chromium_cdp','yandex_mv3')
           OR (b.metadata - 'driver_kind' - 'desired_running') <> '{}'::jsonb
           OR m.id IS NULL OR NOT r.enabled OR r.kind <> 'proxy'
           OR r.retired_at IS NOT NULL OR p.retired_at IS NOT NULL
    ) THEN RAISE EXCEPTION 'Missing or unsupported station, metadata or proxy binding';
    END IF;
END $$;
SELECT jsonb_build_object('version',1,'stations',jsonb_agg(jsonb_build_object(
    'id',w.id,'name',w.name,'enabled',w.enabled,'token_hash',w.token_hash,'pool',w.route_pool_key,
    'profiles',(SELECT jsonb_agg(jsonb_build_object(
        'name',b.profile_name,'namespace',b.namespace,'route',r.route_key,'driver',b.metadata->>'driver_kind'
    ) ORDER BY b.profile_name) FROM bh_profile_bindings b JOIN pxm_routes r ON r.id::text=b.route_ref
    WHERE b.workstation_id=w.id)
) ORDER BY w.id)) FROM bh_workstations w;
COMMIT;
