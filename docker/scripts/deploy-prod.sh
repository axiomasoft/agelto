#!/usr/bin/env bash
# The host owns the Compose definition, secrets and ingress. Only release images change.
set -euo pipefail

fail() { echo "deploy-prod: $*" >&2; exit 1; }
valid_sha() { [[ $1 =~ ^[0-9a-f]{40}$ ]]; }
valid_sha "${1:-}" || fail 'expected a full lowercase commit SHA'
[[ $# == 1 || ( $# == 2 && $2 == --worker ) ]] || fail 'unexpected arguments'
candidate=$1
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
cd "$root"
state=$root/local/cd
mkdir -p "$state"
if [[ $# == 1 ]]; then
    exec 9>"$state/lock"
    flock -n 9 || fail 'another deployment is running'
    log="$state/deploy-$candidate.log"
    status="$state/deploy-$candidate.status"
    rm -f "$status" "$log"
    (umask 077; : > "$log")

    # Keep the lock and all three streams independent of the SSH reader.
    # A separate shell records even an early exit or a failed rollback.
    setsid bash -c '
        rc=0
        bash docker/scripts/deploy-prod.sh "$1" --worker || rc=$?
        printf "%s\n" "$rc" > "$2.tmp" && mv -fT "$2.tmp" "$2"
    ' deploy "$candidate" "$status" </dev/null >>"$log" 2>&1 &
    pid=$!
    tail -n +1 -f --pid="$pid" -s 0.1 "$log" 9>&-
    wait "$pid" || fail 'deployment runner failed'
    [[ -s $status ]] || fail 'missing deployment status'
    rc=$(<"$status")
    [[ $rc =~ ^[0-9]{1,3}$ && $rc -le 255 ]] || fail 'invalid deployment status'
    exit "$rc"
fi
[[ /dev/fd/9 -ef $state/lock ]] || fail 'missing deployment lock'
flock -n 9 || fail 'another deployment is running'

env_file=$root/.env.production
[[ -f $env_file ]] || fail 'missing .env.production'
export COMPOSE_PROJECT_NAME=agelto_prod IMAGE_TAG="$candidate"
export COMPOSE_FILE=docker-compose.prod.yml:docker/compose.cd.yml
export COMPOSE_PATH_SEPARATOR=: AGELTO_SUPERVISOR_ENABLED=false
supervisor=$(docker ps -a -q --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" \
    --filter 'label=com.docker.compose.service=agelto-supervisor') || fail 'cannot inspect agelto-supervisor'
named_supervisor=$(docker ps -a -q --filter 'name=^/agelto-supervisor$') || fail 'cannot inspect agelto-supervisor'
[[ -z $supervisor && -z $named_supervisor ]] || fail 'agelto-supervisor exists, unsupported by Production CD'
compose=(docker compose --project-directory "$root" --project-name "$COMPOSE_PROJECT_NAME"
    --env-file "$env_file" -f docker-compose.prod.yml -f docker/compose.cd.yml)
settings=$("${compose[@]}" config --environment | grep -E '^(IMAGE_REGISTRY|APP_URL|AGELTO_DOCUMENTS_DEPLOY|DB_DATABASE)=')
documents=$(sed -n 's/^AGELTO_DOCUMENTS_DEPLOY=//p' <<< "$settings")
case "$documents" in
    true)
        [[ $(sed -n 's/^DB_DATABASE=//p' <<< "$settings") != agelto_intel ]] || fail 'Intel requires a separate database'
        export COMPOSE_FILE="$COMPOSE_FILE:docker/compose.documents.yml"
        compose+=(-f docker/compose.documents.yml)
        "${compose[@]}" config -q || fail 'invalid documents deployment configuration'
        ;;
    false|'') ;;
    *) fail 'AGELTO_DOCUMENTS_DEPLOY must be true or false' ;;
esac
registry=$(sed -n 's/^IMAGE_REGISTRY=//p' <<< "$settings")
url=$(sed -n 's/^APP_URL=//p' <<< "$settings")
[[ $url =~ ^https://([a-zA-Z0-9.-]+)/?$ ]] || fail 'expected an HTTPS production APP_URL'
host=${BASH_REMATCH[1]}
[[ $registry =~ ^ghcr\.io/[a-z0-9][a-z0-9-]*$ ]] || fail 'expected IMAGE_REGISTRY=ghcr.io/owner'
prefix="$registry/agelto"
data=(postgres redis redis-cache redis-session minio)
daemons=(process-feeder process-relay process-reconciler process-projector)
workers=(scheduler "${daemons[@]}" horizon horizon-prepare)

# Never allow Compose to recreate storage or select another tag during rollback.
start() {
    "${compose[@]}" up -d --no-deps --no-build --pull never --wait --wait-timeout 180 "$@"
}

clear_settings_cache() {
    # Serialized settings may have a different set of properties in either release.
    "${compose[@]}" run --rm -T --no-deps --pull never app timeout 60 php artisan settings:clear-cache
}

drain() {
    # Compose sends SIGTERM and honours each stop_grace_period (450s for Horizon).
    "${compose[@]}" stop scheduler "${daemons[@]}" || return 1
    "${compose[@]}" stop horizon horizon-prepare
}

# Docker stop can succeed even when a job exceeded its grace period.
verify_drain() {
    local service id result
    for service in "${workers[@]}"; do
        id=$("${compose[@]}" ps -aq "$service")
        [[ -n $id ]] || fail "$service did not drain: missing container"
        result=$(docker inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$id")
        [[ $result == 'exited 0' || $result == 'exited 143' ]] || fail "$service did not drain: $result"
    done
}

health() {
    local slot=$1 service id status expected role
    for service in "${data[@]}" "$slot" "${workers[@]}"; do
        id=$("${compose[@]}" ps -q "$service") || return 1
        [[ -n $id ]] || { echo "Missing $service" >&2; return 1; }
        status=$(docker inspect -f '{{.State.Health.Status}} {{.Config.Image}}' "$id") || return 1
        [[ $status == 'healthy '* ]] || { echo "$service: $status" >&2; return 1; }
        case "$service" in
            postgres|redis|redis-cache|redis-session|minio) continue ;;
            horizon-prepare) expected="$prefix/worker-prepare:$IMAGE_TAG" ;;
            *) expected="$prefix/app:$IMAGE_TAG" ;;
        esac
        [[ ${status#* } == "$expected" ]] || { echo "$service: unexpected image" >&2; return 1; }
    done
    for role in relay reconcile feed project; do
        "${compose[@]}" exec -T "$slot" php artisan process:daemon "$role" --health || return 1
    done
}

ingress() {
    local headers
    headers=$(curl -fsS --noproxy '*' --max-time 15 --resolve "$host:443:127.0.0.1" \
        -D - -o /dev/null "https://$host/up") || return 1
    [[ $headers =~ ^HTTP/[^[:space:]]+[[:space:]]200[[:space:]] ]] || return 1
    tr -d '\r' <<< "$headers" | grep -Fxi "X-Agelto-Slot: $1"
}

# Nginx checks current/green per request. Rename on the same filesystem publishes
# both the selected HTTP slot and its release record in a single operation.
select_slot() {
    ln -sfnT "$1" "$state/next" || return 1
    mv -Tf "$state/next" "$state/current"
}

active=app
if [[ -L $state/current ]]; then
    active=$(readlink "$state/current")
    [[ $active == app || $active == app-green ]] || fail 'invalid active slot'
    previous=$(<"$state/current/sha")
    valid_sha "$previous" || fail 'invalid release record'
else
    # Adopt only a fully healthy base installation, never an arbitrary running tag.
    id=$("${compose[@]}" ps -q app)
    image=$(docker inspect -f '{{.Config.Image}}' "$id")
    previous=${image##*:}
    valid_sha "$previous" || fail 'install the initial SHA release first'
    IMAGE_TAG="$previous" health app || fail 'initial installation is not healthy'
    mkdir -p "$state/app"
    printf '%s\n' "$previous" > "$state/app/sha"
    ingress app || fail 'initial ingress check failed'
    select_slot app
fi
next=app-green
if [[ $active == app-green ]]; then next=app; fi

if [[ $candidate == "$previous" ]] && health "$active"; then
    ingress "$active" || fail 'ingress check failed'
    echo "$candidate already healthy on $active"
    exit 0
fi

# Check the local rollback pair before touching live workers. Promotion pulls all
# four images and verifies OCI revisions and matching vendor-lock labels.
docker image inspect "$prefix/app:$previous" "$prefix/worker-prepare:$previous" >/dev/null
EXPECTED_SOURCE_SHA="$candidate" bash docker/scripts/release-deploy.sh image-promotion "$root" "$env_file"
bash docker/scripts/secrets-init.sh --root "$root" --stage-prepare

rollback() {
    local rc=$?
    trap - EXIT HUP INT TERM
    echo "Deployment failed, restoring $previous on $active" >&2
    export IMAGE_TAG="$previous"
    select_slot "$active" || fail "ROLLBACK FAILED: select $active"
    drain || fail 'ROLLBACK FAILED: drain workers'
    clear_settings_cache || fail 'ROLLBACK FAILED: clear settings cache'
    start "$active" || fail "ROLLBACK FAILED: start $active"
    start "${workers[@]}" || fail 'ROLLBACK FAILED: start workers'
    health "$active" || fail "ROLLBACK FAILED: health $active"
    ingress "$active" || fail "ROLLBACK FAILED: ingress $active"
    "${compose[@]}" stop "$next" || fail "ROLLBACK FAILED: stop $next"
    echo "Restored $previous" >&2
    exit "$rc"
}

trap rollback EXIT
trap 'exit 1' HUP INT TERM
drain
verify_drain
# Only backward-compatible migrations are admitted. Rollback never reverses data.
"${compose[@]}" run --rm -T --no-deps --pull never \
    -e PGOPTIONS='-c lock_timeout=10s -c statement_timeout=300000' \
    app timeout 900 php artisan migrate --force
if [[ $documents == true ]]; then
    for action in migrate partitions; do
        if [[ $action == migrate ]]; then
            args=(migrate --database=intel --path=database/migrations/intel --force)
        else
            args=(intel:partitions:ensure)
        fi
        "${compose[@]}" run --rm -T --no-deps --pull never \
            -e PGOPTIONS='-c lock_timeout=10s -c statement_timeout=300000' \
            app timeout 900 php artisan "${args[@]}"
    done
fi
clear_settings_cache
start "$next"
start "${workers[@]}"
health "$next"
mkdir -p "$state/$next"
if [[ $next == app-green ]]; then touch "$state/$next/green"; fi
printf '%s\n' "$candidate" > "$state/$next/sha"
printf '%s\n' "$previous" > "$state/$next/previous"
select_slot "$next"
ingress "$next"
health "$next"
trap - EXIT HUP INT TERM
# Leave the old HTTP slot warm for in-flight uploads until the next deployment.
echo "Production $candidate on $next (previous $previous)"
