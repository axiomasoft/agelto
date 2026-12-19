#!/usr/bin/env bash
set -euo pipefail

trivy="$RUNNER_TEMP/trivy"
"$trivy" image --download-db-only
# A restored cache is not proof of freshness.
updated=$(jq -er '.UpdatedAt' "$TRIVY_CACHE_DIR/db/metadata.json")
timestamp=$(date -u -d "$updated" +%s)
age=$(( $(date -u +%s) - timestamp ))
(( age >= 0 && age <= 86400 )) || { echo "Invalid Trivy DB age: $age" >&2; exit 1; }

root=$(mktemp -d "$RUNNER_TEMP/scans.XXXXXXXX")
for queue in a b; do
    mkdir "$root/$queue"
    cp -R "$TRIVY_CACHE_DIR/db" "$root/$queue/"
done

scan() {
    local queue=$1 name=$2 ref=$3 code=0
    shift 3
    TRIVY_CACHE_DIR="$root/$queue" "$trivy" image --skip-db-update --severity HIGH,CRITICAL \
        --exit-code 1 --ignore-unfixed --output "$root/$name.txt" "$@" "$ref" || code=$?
    echo "$name: exit $code"
    if [[ -f $root/$name.txt ]]; then cat "$root/$name.txt"; fi
    return "$code"
}

(
    failed=0
    scan a app "agelto/app:$IMAGE_TAG" || failed=1
    scan a doctor "agelto/doctor:$IMAGE_TAG" || failed=1
    scan a redis "$REDIS_IMAGE" --ignorefile .github/trivy/redis.trivyignore || failed=1
    exit "$failed"
) &
first=$!
(
    failed=0
    flags=()
    if [[ -n ${GOSU_PATH:-} ]]; then flags+=(--skip-files "$GOSU_PATH"); fi
    scan b worker-prepare "agelto/worker-prepare:$IMAGE_TAG" || failed=1
    scan b postgres "agelto/postgres:$IMAGE_TAG" "${flags[@]}" || failed=1
    scan b silo "$SILO_IMAGE" --ignorefile .github/trivy/silo.trivyignore || failed=1
    exit "$failed"
) &
second=$!
timeout 30s python3 docker/scripts/ci/scheduler_smoke.py &
smoke=$!
failed=0
for pid in "$first" "$second" "$smoke"; do
    wait "$pid" || failed=1
done
exit "$failed"
