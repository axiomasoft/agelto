#!/usr/bin/env bash

set -euo pipefail

deploy_class=${1:?"deploy class is required"}
root_dir=${2:?"repository root is required"}
env_file=${3:?"environment file is required"}

case "$deploy_class" in
    code|php-deps|frontend|runtime|image-promotion) ;;
    *)
        echo "Unsupported deploy class: $deploy_class" >&2
        exit 64
        ;;
esac

: "${IMAGE_TAG:?IMAGE_TAG is required}"
: "${COMPOSE_PROJECT_NAME:?COMPOSE_PROJECT_NAME is required}"

if [[ "$IMAGE_TAG" == 'latest' ]]; then
    echo 'IMAGE_TAG=latest is forbidden for production deploys' >&2
    exit 2
fi

if [[ "$env_file" != /* ]]; then
    env_file="$root_dir/$env_file"
fi

if [[ ! -f "$env_file" ]]; then
    echo "Environment file is required: $env_file" >&2
    exit 2
fi

compose=(
    docker compose
    --project-directory "$root_dir"
    --project-name "$COMPOSE_PROJECT_NAME"
    --env-file "$env_file"
)

supervisor_overlay=false
desktop_control_overlay=false
compose_files=()
if [[ -n "${COMPOSE_FILE:-}" ]]; then
    sep=${COMPOSE_PATH_SEPARATOR:-:}
    IFS="$sep" read -r -a raw_compose_files <<<"$COMPOSE_FILE"
    for item in "${raw_compose_files[@]}"; do
        [[ -n "$item" ]] || continue
        if [[ "$item" != /* ]]; then
            item="$root_dir/$item"
        fi
        compose_files+=("$item")
        if [[ "$item" == */compose.supervisor.yml || "$item" == "$root_dir/docker/compose.supervisor.yml" ]]; then
            supervisor_overlay=true
        fi
        if [[ "$item" == */compose.desktop-control.yml || "$item" == "$root_dir/docker/compose.desktop-control.yml" ]]; then
            desktop_control_overlay=true
        fi
    done
fi

if (( ${#compose_files[@]} == 0 )); then
    compose_files+=("$root_dir/docker-compose.prod.yml")
fi

case "${AGELTO_SUPERVISOR_ENABLED:-}" in
    1|true|TRUE|yes|YES)
        supervisor_overlay=true
        ;;
    0|false|FALSE|no|NO)
        supervisor_overlay=false
        ;;
    '')
        if ! "$supervisor_overlay"; then
            supervisor_containers=$(docker ps -a -q \
                --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" \
                --filter "label=com.docker.compose.service=agelto-supervisor") || {
                echo 'Failed to inspect existing agelto-supervisor containers' >&2
                exit 1
            }
            if [[ -n "$supervisor_containers" ]]; then
                supervisor_overlay=true
            fi
        fi
        ;;
    *)
        echo "Invalid AGELTO_SUPERVISOR_ENABLED value: ${AGELTO_SUPERVISOR_ENABLED}" >&2
        exit 64
        ;;
esac

if "$supervisor_overlay"; then
    has_supervisor_file=false
    for item in "${compose_files[@]}"; do
        if [[ "$item" == */compose.supervisor.yml ]]; then
            has_supervisor_file=true
            break
        fi
    done
    if ! "$has_supervisor_file"; then
        compose_files+=("$root_dir/docker/compose.supervisor.yml")
    fi
fi

for item in "${compose_files[@]}"; do
    compose+=(-f "$item")
done

"${compose[@]}" config >/dev/null

if [[ "$deploy_class" == 'image-promotion' ]]; then
    registry=$("${compose[@]}" config --environment | sed -n 's/^IMAGE_REGISTRY=//p')
    [[ -z "$registry" || "$registry" =~ ^ghcr\.io/[a-z0-9][a-z0-9-]*$ || ( "$registry" =~ ^[A-Za-z0-9][A-Za-z0-9.-]*(:[0-9]+)?$ \
        && ( "$registry" == *.* || "$registry" == *:* || "$registry" == localhost ) ) ]] || {
        echo 'IMAGE_REGISTRY must be a qualified hostname, host:port or ghcr.io/owner' >&2
        exit 2
    }
    prefix="${registry:+$registry/}agelto"
    app_image="$prefix/app:$IMAGE_TAG"
    worker_image="$prefix/worker-prepare:$IMAGE_TAG"
    doctor_image="$prefix/doctor:$IMAGE_TAG"
    postgres_image="$prefix/postgres:$IMAGE_TAG"
    pull_images=("$app_image" "$worker_image" "$doctor_image" "$postgres_image")
    if "$supervisor_overlay"; then
        supervisor_image="$prefix/supervisor:$IMAGE_TAG"
        pull_images+=("$supervisor_image")
    fi
    for image in "${pull_images[@]}"; do
        docker pull "$image"
    done

    revision_label='{{index .Config.Labels "org.opencontainers.image.revision"}}'
    image_labels="$revision_label:{{index .Config.Labels \"io.agelto.vendor-lock-sha\"}}"
    app_labels=$(docker image inspect --format "$image_labels" "$app_image")
    if [[ ! "$app_labels" =~ ^[0-9a-f]{40}:[0-9a-f]{64}$ ]]; then
        echo "Image $app_image is missing required revision or vendor-lock labels" >&2
        exit 2
    fi
    for image in "$worker_image" "$doctor_image"; do
        if [[ "$(docker image inspect --format "$image_labels" "$image")" != "$app_labels" ]]; then
            echo "Image $image revision or vendor-lock label mismatch" >&2
            exit 2
        fi
    done
    if [[ "$(docker image inspect --format "$revision_label" "$postgres_image")" != "${app_labels%%:*}" ]]; then
        echo "Image $postgres_image revision label mismatch" >&2
        exit 2
    fi
    if "$supervisor_overlay" && [[ "$(docker image inspect --format "$revision_label" "$supervisor_image")" != "${app_labels%%:*}" ]]; then
        echo "Image $supervisor_image revision label mismatch" >&2
        exit 2
    fi
    if [[ -n "${EXPECTED_SOURCE_SHA:-}" && "${app_labels%%:*}" != "$EXPECTED_SOURCE_SHA" ]]; then
        echo "Image $app_image revision does not match EXPECTED_SOURCE_SHA" >&2
        exit 2
    fi
    exit 0
fi

has_existing_secrets=false
for secret_name in app_key db_password redis_password minio_app_password; do
    if [[ -e "$root_dir/local/secrets/$secret_name" ]]; then
        has_existing_secrets=true
        break
    fi
done
if "$has_existing_secrets"; then
    bash "$root_dir/docker/scripts/secrets-init.sh" --root "$root_dir" --stage-prepare
fi

# Every invalidation class consumes an already promoted immutable image. Production hosts never
# build application images: the class selects operator intent/preflight, not a host-side build path.
services=(app horizon horizon-prepare scheduler process-relay process-reconciler process-feeder process-projector)
up_services=("${services[@]}")
if "$supervisor_overlay"; then
    up_services+=(agelto-supervisor)
fi
if "$desktop_control_overlay"; then
    up_services+=(desktop-control)
fi
"${compose[@]}" pull "${up_services[@]}"
"${compose[@]}" up -d --no-build --wait --remove-orphans "${up_services[@]}"
"${compose[@]}" exec -T app php artisan app:readiness --format=agent
