#!/usr/bin/env bash

set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
readonly root
readonly script="$root/docker/scripts/rotate-production-secrets.sh"

fail() {
    printf '[FAIL] %s\n' "$*" >&2
    exit 1
}

expect_fail() {
    local label=$1
    shift
    if "$@" >/dev/null 2>&1; then
        fail "$label unexpectedly passed"
    fi
}

bash -n "$script"
matrix=$("$script" check)
app_consumers='app,horizon,horizon-prepare,scheduler,process-relay,process-reconciler,process-feeder,process-projector,doctor'
for credential in APP DB REDIS MINIO MINIO_ROOT; do
    expected="$app_consumers"
    case "$credential" in
        DB) expected="$app_consumers,postgres" ;;
        REDIS) expected="$app_consumers,redis,redis-cache,redis-session" ;;
        MINIO) expected="$app_consumers" ;;
        MINIO_ROOT) expected='minio' ;;
    esac
    grep -Fx "$credential:$expected" <<<"$matrix" >/dev/null || fail "$credential dependency matrix differs from production services"
done

fixture_root=$(mktemp -d)
trap 'find "$fixture_root" -depth -delete' EXIT
before="$fixture_root/before"
next="$fixture_root/next"
printf 'current-SENTINEL-secret\n' > "$before"
printf 'next-SENTINEL-secret\n' > "$next"
chmod 0600 "$before" "$next"

adapter="$fixture_root/adapter"
cat > "$adapter" <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
action=$1
credential=$2
consumer=${3:-}
printf '%s:%s:%s\n' "$action" "$credential" "$consumer" >> "${ROTATION_LOG:?}"
[[ $action != verify-consumer || ${FAIL_CONSUMER:-} != "$consumer" ]] || exit 41
EOF
chmod 0700 "$adapter"

lock="$fixture_root/shared.lock"
for credential in APP DB REDIS MINIO MINIO_ROOT; do
    export ROTATION_LOG="$fixture_root/$credential.log"
    state="$fixture_root/$credential.state"
    "$script" fixture --credential "$credential" --before-file "$before" --next-file "$next" \
        --adapter "$adapter" --state-file "$state" --lock-file "$lock" >/dev/null
    grep -qx "credential=$credential" "$state"
    grep -qx 'status=applied' "$state"
    grep -q '^retire-old:' "$ROTATION_LOG" || fail "$credential did not retire the old credential after green consumers"
    expected=$(sed -n "s/^$credential://p" <<<"$matrix" | tr ',' '\n')
    observed=$(sed -n "s/^verify-consumer:$credential://p" "$ROTATION_LOG")
    [[ $observed == "$expected" ]] || fail "$credential did not verify every declared consumer in order"
    ! grep -En 'SENTINEL' "$ROTATION_LOG" "$state" >/dev/null
done

export ROTATION_LOG="$fixture_root/failure.log"
expect_fail 'partial DB cutover' env FAIL_CONSUMER=scheduler ROTATION_LOG="$ROTATION_LOG" \
    "$script" fixture --credential DB --before-file "$before" --next-file "$next" \
    --adapter "$adapter" --state-file "$fixture_root/failure.state" --lock-file "$lock"
! grep -q '^retire-old:' "$ROTATION_LOG"
mapfile -t rollback_order < <(sed -n 's/^rollback-consumer:DB://p' "$ROTATION_LOG")
[[ ${rollback_order[*]} == 'horizon-prepare horizon app' ]] || fail 'partial cutover did not roll back consumers in reverse order'

cp "$before" "$fixture_root/same"
chmod 0600 "$fixture_root/same"
expect_fail 'unchanged credential' "$script" fixture --credential APP --before-file "$before" --next-file "$fixture_root/same" \
    --adapter "$adapter" --state-file "$fixture_root/same.state" --lock-file "$lock"
chmod 0644 "$next"
expect_fail 'weak next credential permissions' "$script" fixture --credential APP --before-file "$before" --next-file "$next" \
    --adapter "$adapter" --state-file "$fixture_root/weak.state" --lock-file "$lock"
chmod 0600 "$next"
expect_fail 'unknown credential enum' "$script" fixture --credential SMTP --before-file "$before" --next-file "$next" \
    --adapter "$adapter" --state-file "$fixture_root/unknown.state" --lock-file "$lock"

exec 8>"$lock"
flock -n 8
expect_fail 'rotation lock contention' "$script" fixture --credential APP --before-file "$before" --next-file "$next" \
    --adapter "$adapter" --state-file "$fixture_root/locked.state" --lock-file "$lock"
flock -u 8

expect_fail 'live apply' "$script" apply
grep -Fq 'minio_app_password' "$script" || fail 'rotation script must declare minio_app_password'
! grep -Fq 'horizon-prepare' <<<"$(sed -n 's/^MINIO_ROOT://p' <<<"$matrix")" || fail 'horizon-prepare must never consume MINIO_ROOT'

# Non-root worker-prepare staged secret permissions & Zero-Secrets boundary
stage_repo="$fixture_root/stage-repo"
mkdir -p "$stage_repo/docker/scripts" "$stage_repo/local/secrets"
cp "$root/docker/secrets.contract" "$stage_repo/docker/secrets.contract"
bash "$root/docker/scripts/secrets-init.sh" --root "$stage_repo" >/dev/null
for sec in app_key db_password redis_password minio_app_password; do
    test "$(stat -c %a "$stage_repo/local/secrets/prepare/$sec")" = 640 || fail "staged prepare/$sec must be 0640"
done
for forbidden in proxyma_wire_digest_key minio_root_password admin_initial_password redis_acl; do
    test ! -e "$stage_repo/local/secrets/prepare/$forbidden" || fail "forbidden secret $forbidden staged for prepare"
done
bash "$root/docker/scripts/secrets-init.sh" --root "$stage_repo" --rotate db_password >/dev/null
test "$(stat -c %a "$stage_repo/local/secrets/prepare/db_password.next")" = 640 || fail 'rotated prepare db_password.next must be 0640'
expect_fail 'prepare rejects leaked LLM key' env -i PATH="$PATH" APP_ENV=production APP_DEBUG=false HORIZON_ROLE=prepare GEMINI_API_KEY=leaked sh "$root/docker/php/entrypoint.d/10-secrets.sh"
expect_fail 'prepare rejects proxyma wire key' env -i PATH="$PATH" APP_ENV=production APP_DEBUG=false HORIZON_ROLE=prepare PROXYMA_WIRE_DIGEST_KEY=leaked sh "$root/docker/php/entrypoint.d/10-secrets.sh"

! grep -En -- 'eval|\|\| true|SENTINEL|token|printf.*(before_file|next_file)|cat.*(before_file|next_file)' "$script" >/dev/null
printf 'Secret rotation contract passed\n'
