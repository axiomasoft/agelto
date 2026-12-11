#!/usr/bin/env bash
set -euo pipefail

root_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
temp_dir=$(mktemp -d)
trap 'rm -rf "$temp_dir"' EXIT
mkdir -p "$temp_dir/bin"
log_file="$temp_dir/docker.argv"

cat > "$temp_dir/bin/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${DOCKER_LOG:?}"
if [[ "$*" == *'config --environment' && -n ${IMAGE_REGISTRY:-} ]]; then
    printf 'IMAGE_REGISTRY=%s\n' "$IMAGE_REGISTRY"
fi
if [[ "${1:-}" == 'ps' ]]; then
    if [[ -n ${FAKE_SUPERVISOR_PS_FAIL:-} ]]; then
        echo 'daemon unavailable' >&2
        exit 1
    fi
    if [[ -n ${FAKE_SUPERVISOR_RUNNING:-} ]]; then
        printf 'sup-container-123\n'
    fi
    exit 0
fi
if [[ "${1:-} ${2:-}" == 'image inspect' ]]; then
    if [[ "$*" == *'agelto/doctor:'* && -v FAKE_DOCTOR_IMAGE_LABELS ]]; then
        printf '%s\n' "${FAKE_DOCTOR_IMAGE_LABELS:-:}"
    elif [[ "$*" == *'agelto/worker-prepare:'* && -v FAKE_WORKER_IMAGE_LABELS ]]; then
        printf '%s\n' "$FAKE_WORKER_IMAGE_LABELS"
    elif [[ "$*" == *'agelto/supervisor:'* ]]; then
        if [[ -v FAKE_SUPERVISOR_IMAGE_REVISION ]]; then
            printf '%s\n' "${FAKE_SUPERVISOR_IMAGE_REVISION}"
        elif [[ -v FAKE_IMAGE_LABELS ]]; then
            printf '%s\n' "${FAKE_IMAGE_LABELS%%:*}"
        else
            printf '%s\n' 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef'
        fi
    elif [[ "$*" == *'agelto/postgres:'* ]]; then
        if [[ -v FAKE_POSTGRES_IMAGE_REVISION ]]; then
            printf '%s\n' "${FAKE_POSTGRES_IMAGE_REVISION}"
        elif [[ -v FAKE_IMAGE_LABELS ]]; then
            printf '%s\n' "${FAKE_IMAGE_LABELS%%:*}"
        else
            printf '%s\n' 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef'
        fi
    elif [[ -v FAKE_IMAGE_LABELS ]]; then
        printf '%s\n' "${FAKE_IMAGE_LABELS:-:}"
    else
        printf '%s\n' "${FAKE_IMAGE_LABELS:-deadbeefdeadbeefdeadbeefdeadbeefdeadbeef:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef}"
    fi
fi
exit 0
EOF
chmod +x "$temp_dir/bin/docker"

run_release_target() {
    : > "$log_file"
    PATH="$temp_dir/bin:$PATH" DOCKER_LOG="$log_file" make -s -C "$root_dir" "$1" IMAGE_TAG=2026.08.10.1 COMPOSE_PROJECT_NAME=agelto_contract ENV_FILE=.env.example
}

for target in prod:deploy:code prod:deploy:php-deps prod:deploy:frontend prod:deploy:runtime; do
    run_release_target "$target"
    grep -F 'compose --project-directory ' "$log_file" | grep -F -- '--project-name agelto_contract' | grep -F 'docker-compose.prod.yml config' >/dev/null
    grep -F 'pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector' "$log_file" >/dev/null
    grep -F 'up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector' "$log_file" >/dev/null
    grep -F 'exec -T app php artisan app:readiness --format=agent' "$log_file" >/dev/null
    ! grep -Eq '(^| )(build|down|latest)( |$)' "$log_file"
done

run_release_target prod:image:promote
grep -Fx 'pull agelto/app:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/worker-prepare:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/doctor:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/postgres:2026.08.10.1' "$log_file" >/dev/null
grep -F 'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}}:{{index .Config.Labels "io.agelto.vendor-lock-sha"}} agelto/app:2026.08.10.1' "$log_file" >/dev/null
grep -F 'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}}:{{index .Config.Labels "io.agelto.vendor-lock-sha"}} agelto/doctor:2026.08.10.1' "$log_file" >/dev/null
grep -F 'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}}:{{index .Config.Labels "io.agelto.vendor-lock-sha"}} agelto/worker-prepare:2026.08.10.1' "$log_file" >/dev/null
grep -F 'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}} agelto/postgres:2026.08.10.1' "$log_file" >/dev/null
! grep -Eq '(^| )(build|down|latest)( |$)' "$log_file"

! FAKE_IMAGE_LABELS='' run_release_target prod:image:promote >/dev/null 2>&1
! FAKE_IMAGE_LABELS='deadbeef:' run_release_target prod:image:promote >/dev/null 2>&1
! FAKE_DOCTOR_IMAGE_LABELS='1111111111111111111111111111111111111111:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef' run_release_target prod:image:promote >/dev/null 2>&1
! FAKE_WORKER_IMAGE_LABELS='1111111111111111111111111111111111111111:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef' run_release_target prod:image:promote >/dev/null 2>&1
! FAKE_POSTGRES_IMAGE_REVISION='1111111111111111111111111111111111111111' run_release_target prod:image:promote >/dev/null 2>&1
! EXPECTED_SOURCE_SHA='1111111111111111111111111111111111111111' run_release_target prod:image:promote >/dev/null 2>&1

IMAGE_REGISTRY=registry.example.test:5000 run_release_target prod:image:promote
for image in app worker-prepare doctor postgres; do
    grep -Fx "pull registry.example.test:5000/agelto/$image:2026.08.10.1" "$log_file" >/dev/null
done
! IMAGE_REGISTRY=ambiguous_namespace run_release_target prod:image:promote >/dev/null 2>&1
! grep -Eq '^pull ' "$log_file"

run_release_target prod:deploy:image
grep -Fx 'pull agelto/app:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/worker-prepare:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/doctor:2026.08.10.1' "$log_file" >/dev/null
grep -Fx 'pull agelto/postgres:2026.08.10.1' "$log_file" >/dev/null
grep -F 'pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector' "$log_file" >/dev/null
grep -F 'up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector' "$log_file" >/dev/null
grep -F 'exec -T app php artisan app:readiness --format=agent' "$log_file" >/dev/null
! grep -Eq '(^| )(build|down|latest)( |$)' "$log_file"

# Optional compose.supervisor.yml overlay preservation (Finding 9) & supervisor image/fail-closed detection
: > "$log_file"
COMPOSE_FILE="docker-compose.prod.yml:docker/compose.supervisor.yml" run_release_target prod:deploy:runtime
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml config" "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null

: > "$log_file"
COMPOSE_FILE="docker-compose.prod.yml:docker/compose.desktop-control.yml" run_release_target prod:deploy:runtime
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.desktop-control.yml pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector desktop-control" "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.desktop-control.yml up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector desktop-control" "$log_file" >/dev/null

: > "$log_file"
COMPOSE_FILE="docker-compose.prod.yml:docker/compose.desktop-control.yml:docker/compose.desktop-control-cluster.yml" run_release_target prod:deploy:runtime
grep -F " -f $root_dir/docker/compose.desktop-control-cluster.yml config" "$log_file" >/dev/null
grep -F " -f $root_dir/docker/compose.desktop-control-cluster.yml up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector desktop-control" "$log_file" >/dev/null

: > "$log_file"
AGELTO_SUPERVISOR_ENABLED=1 run_release_target prod:deploy:runtime
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null

: > "$log_file"
AGELTO_SUPERVISOR_ENABLED=1 run_release_target prod:image:promote
grep -Fx 'pull agelto/supervisor:2026.08.10.1' "$log_file" >/dev/null
grep -F 'image inspect --format {{index .Config.Labels "org.opencontainers.image.revision"}} agelto/supervisor:2026.08.10.1' "$log_file" >/dev/null
! FAKE_SUPERVISOR_IMAGE_REVISION='1111111111111111111111111111111111111111' AGELTO_SUPERVISOR_ENABLED=1 run_release_target prod:image:promote >/dev/null 2>&1

: > "$log_file"
FAKE_SUPERVISOR_RUNNING=1 run_release_target prod:deploy:runtime
grep -F 'ps -a -q --filter label=com.docker.compose.project=agelto_contract --filter label=com.docker.compose.service=agelto-supervisor' "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml pull app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null
grep -F " -f $root_dir/docker-compose.prod.yml -f $root_dir/docker/compose.supervisor.yml up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector agelto-supervisor" "$log_file" >/dev/null

: > "$log_file"
! FAKE_SUPERVISOR_PS_FAIL=1 run_release_target prod:deploy:runtime >/dev/null 2>&1
! grep -Eq 'up -d' "$log_file"

# Pre-P6.4 upgrade staging: existing local/secrets without local/secrets/prepare must stage & verify before up
upgrade_root="$temp_dir/upgrade-repo"
mkdir -p "$upgrade_root/docker/scripts" "$upgrade_root/local/secrets"
cp "$root_dir/docker/secrets.contract" "$upgrade_root/docker/secrets.contract"
cp "$root_dir/docker/scripts/secrets-init.sh" "$upgrade_root/docker/scripts/secrets-init.sh"
cp "$root_dir/docker/scripts/release-deploy.sh" "$upgrade_root/docker/scripts/release-deploy.sh"
cp "$root_dir/docker-compose.prod.yml" "$upgrade_root/docker-compose.prod.yml"
cp "$root_dir/.env.example" "$upgrade_root/.env.example"
bash "$upgrade_root/docker/scripts/secrets-init.sh" --root "$upgrade_root" >/dev/null
rm -rf "$upgrade_root/local/secrets/prepare"
: > "$log_file"
PATH="$temp_dir/bin:$PATH" DOCKER_LOG="$log_file" IMAGE_TAG=2026.08.10.1 COMPOSE_PROJECT_NAME=agelto_upgrade \
    bash "$upgrade_root/docker/scripts/release-deploy.sh" runtime "$upgrade_root" .env.example >/dev/null
for sec in app_key db_password redis_password minio_app_password; do
    test -f "$upgrade_root/local/secrets/prepare/$sec"
    test "$(stat -c %a "$upgrade_root/local/secrets/prepare/$sec")" = 640
    cmp -s "$upgrade_root/local/secrets/$sec" "$upgrade_root/local/secrets/prepare/$sec"
done
grep -F 'up -d --no-build --wait --remove-orphans app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector' "$log_file" >/dev/null

if [[ ${1:-} == --deploy-only ]]; then
    printf '%s\n' 'Релиз ожидает готовности и проверяет все образы выбранного реестра'
    exit 0
fi

bash "$root_dir/docker/tests/make-contract.sh"
bash "$root_dir/docker/tests/compose-contract.sh"
bash "$root_dir/docker/tests/dev-code-sync.sh"
bash "$root_dir/docker/tests/prod-image-contract.sh" application
bash "$root_dir/docker/tests/vite-contract.sh" dynamic

# Check the deployment contract in the developer documentation.
release_boundary='Production использует promoted неизменяемый `IMAGE_TAG` без bind mount исходников, `vendor` и frontend и никогда не собирает образы на хосте'
grep -F "$release_boundary" "$root_dir/docs/dev/docker/production.md" >/dev/null
grep -F 'up -d --wait --no-build' "$root_dir/docs/dev/docker/production.md" >/dev/null
grep -F 'make prod:deploy:{code,php-deps,frontend,runtime}' "$root_dir/docs/dev/commands.md" >/dev/null
for target in prod:deploy:code prod:deploy:php-deps prod:deploy:frontend prod:deploy:runtime prod:image:promote prod:deploy:image; do
    grep -F "$target" "$root_dir/docs/dev/process/deploy.md" >/dev/null
done
! grep -En '\byarn\b' \
    "$root_dir/docs/dev/getting-started.md" \
    "$root_dir/docs/dev/commands.md" \
    "$root_dir/docs/dev/docker/index.md" \
    "$root_dir/docs/dev/docker/development.md" \
    "$root_dir/docs/dev/docker/production.md" \
    "$root_dir/docs/dev/docker/troubleshooting.md" \
    "$root_dir/docs/dev/process/deploy.md"

git -C "$root_dir" diff --check

echo 'release contract passed'
