#!/usr/bin/env bash
# Closed transport snapshot for the isolated preflight network. Never source the archive as SQL.
set -euo pipefail
umask 077
export LC_ALL=C
die() { printf '%s\n' "$1" >&2; exit 1; }
[[ $# -ge 2 ]] || die 'usage: proxyma-clean-catalog.sh export DIR | import DIR DATABASE'
dir=$(realpath -m "$2")
root=$(git rev-parse --show-toplevel)
[[ "$dir/" != "$root/"* && "$dir/" != "$HOME/projects/"* ]] || die 'Archive belongs outside Git.'
tables=(endpoints encrypted_secrets routes shared_route_grants route_profiles route_profile_members policy_heads policy_revisions bindings binding_revisions budgets)
budget_fields='id,tenant_key,scope_key,emission_interval_us,burst,max_inflight,mandatory,revision,hour_limit,day_limit,quota_policy_key,traffic_class,traffic_parent_id,traffic_percent'
psql_catalog() {
    docker exec -i agelto-check-pg psql -X -qAt -v ON_ERROR_STOP=1 -v VERBOSITY=terse -U agelto_clean_app -d "$1"
}
case "$1" in
export)
    if git -C "$(dirname "$dir")" rev-parse --is-inside-work-tree >/dev/null 2>&1; then die 'Destination inside Git'; fi
    mkdir -m 700 -- "$dir"
    cd "$dir"
    {
        echo 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;'
        echo "SELECT 1 / CASE WHEN EXISTS (SELECT FROM pxm_budgets WHERE inflight<>0 OR greatest(tat,send_tat,cooldown_until)>clock_timestamp() OR day_limit IS NOT NULL OR hour_limit IS NOT NULL) THEN 0 ELSE 1 END;"
        for t in "${tables[@]}"; do
            printf '%s\n' "\\echo @@$t"
            query="SELECT * FROM pxm_$t"
            case "$t" in
                encrypted_secrets) query='SELECT s.* FROM pxm_encrypted_secrets s JOIN pxm_endpoints e ON (s.tenant_key,s.endpoint_id,s.reference,s.version)=(e.tenant_key,e.id,e.credential_ref,e.credential_version)' ;;
                policy_revisions) query='SELECT r.* FROM pxm_policy_revisions r JOIN pxm_policy_heads h ON h.current_revision_id=r.id AND h.tenant_key=r.tenant_key' ;;
                binding_revisions) query='SELECT r.* FROM pxm_binding_revisions r JOIN pxm_bindings b ON (b.id,b.tenant_key,b.revision)=(r.binding_id,r.tenant_key,r.revision)' ;;
                budgets) query="SELECT $budget_fields FROM pxm_budgets" ;;
            esac
            echo "COPY ($query ORDER BY 1,2) TO STDOUT;"
        done
        echo 'COMMIT;'
    } | psql_catalog agelto_clean | awk '/^@@[a-z_]+$/ {file=substr($0,3)".copy"; printf "%s", "" > file; close(file); next} file {print >> file}'
    files=()
    for t in "${tables[@]}"; do
        files+=("$t.copy")
        printf '%s %s\n' "$t" "$(wc -l < "$t.copy")"
    done
    sha256sum -- "${files[@]}" >SHA256SUMS
    ;;
import)
    [[ $# == 3 && "$3" =~ ^(pxmseed_[a-z0-9_]+|agelto_eis2025)$ ]] || die 'Unexpected target'
    cd "$dir"
    [[ $(stat -c '%u:%a' .) == "$(id -u):700" ]] || die 'Archive directory must be private'
    files=()
    for t in "${tables[@]}"; do
        [[ -f $t.copy && ! -L $t.copy ]] || die 'Missing catalog table'
        if grep -Fqx '\.' "$t.copy"; then die 'Invalid end-of-copy marker'; fi
        files+=("$t.copy")
    done
    sha256sum -- "${files[@]}" | cmp - SHA256SUMS
    [[ $(echo 'SELECT count(*) FROM pxm_route_profiles' | psql_catalog "$3") == 0 ]] || die 'Existing catalog, import refused'
    {
        echo 'BEGIN; SET LOCAL lock_timeout = '\''3s'\''; SET CONSTRAINTS ALL DEFERRED;'
        for t in "${tables[@]}" attempts operations audit_events catalog_command_receipts targets; do
            echo "LOCK TABLE pxm_$t IN SHARE ROW EXCLUSIVE MODE;"
            echo "SELECT 1 / CASE WHEN EXISTS (SELECT FROM pxm_$t) THEN 0 ELSE 1 END;"
        done
        echo "SELECT 1 / CASE WHEN EXISTS (SELECT FROM prc_procurements) OR EXISTS (SELECT FROM bh_tasks) THEN 0 ELSE 1 END;"
        for t in "${tables[@]}"; do
            fields=''
            if [[ "$t" == budgets ]]; then fields="($budget_fields)"; fi
            echo "COPY pxm_$t $fields FROM STDIN;"
            cat "$t.copy"
            echo '\.'
        done
        cat <<'SQL'
SET CONSTRAINTS ALL IMMEDIATE;
DO $$
BEGIN
 IF (SELECT count(*) FROM pxm_endpoints)<>13 OR (SELECT count(*) FROM pxm_encrypted_secrets)<>13
   OR (SELECT count(*) FROM pxm_routes)<>16 OR (SELECT count(*) FROM pxm_routes WHERE kind='proxy' AND enabled)<>7
   OR (SELECT count(*) FROM pxm_route_profiles)<>7 OR (SELECT count(*) FROM pxm_route_profile_members)<>42
   OR (SELECT count(*) FROM pxm_bindings)<>4 OR (SELECT count(*) FROM pxm_policy_heads)<>5
   OR (SELECT count(*) FROM pxm_budgets)<>272
   OR EXISTS (SELECT FROM pxm_budgets WHERE inflight<>0 OR greatest(tat,send_tat,cooldown_until)<>'-infinity')
   OR EXISTS (SELECT FROM pxm_bindings b LEFT JOIN prc_crawlers c ON c.id::text=b.subject_id WHERE b.subject_type='crawler' AND c.id IS NULL)
 THEN RAISE EXCEPTION 'Preflight catalog invariant mismatch'; END IF;
END $$;
COMMIT;
SQL
    } | psql_catalog "$3" >/dev/null
    echo "Imported catalog into $3. Run platform:sync-catalog and ops:budget audit before use."
    ;;
*) die 'Expected export or import' ;;
esac
