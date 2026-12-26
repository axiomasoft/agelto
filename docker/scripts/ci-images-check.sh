#!/usr/bin/env bash
set -euo pipefail

trivy="$RUNNER_TEMP/trivy"
"$trivy" image --download-db-only
"$trivy" image --download-java-db-only
# A restored cache is not proof of freshness.
check_db_age() {
    local name=$1 metadata=$2 max_age=$3 updated timestamp age
    updated=$(jq -er '.UpdatedAt' "$metadata")
    timestamp=$(date -u -d "$updated" +%s)
    age=$(( $(date -u +%s) - timestamp ))
    (( age >= 0 && age <= max_age )) || { echo "Invalid Trivy $name age: $age" >&2; exit 1; }
}
check_db_age "DB" "$TRIVY_CACHE_DIR/db/metadata.json" 86400
check_db_age "Java DB" "$TRIVY_CACHE_DIR/java-db/metadata.json" 604800

root=$(mktemp -d "$RUNNER_TEMP/scans.XXXXXXXX")
trap 'rm -rf "$root"' EXIT
for queue in a b; do
    mkdir "$root/$queue"
    cp -R --reflink=auto "$TRIVY_CACHE_DIR/db" "$TRIVY_CACHE_DIR/java-db" "$root/$queue/"
done

scan() {
    local queue=$1 name=$2 ref=$3 code=0
    shift 3
    TRIVY_CACHE_DIR="$root/$queue" "$trivy" image --skip-db-update --skip-java-db-update --severity HIGH,CRITICAL \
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
timeout 60s python3 docker/scripts/ci/scheduler_smoke.py &
smoke=$!
failed=0
for pid in "$first" "$second" "$smoke"; do
    wait "$pid" || failed=1
done
exit "$failed"
