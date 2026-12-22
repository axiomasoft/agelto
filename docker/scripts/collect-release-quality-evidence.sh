#!/usr/bin/env bash

set -euo pipefail

root_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
evidence_dir=${RELEASE_QUALITY_EVIDENCE_DIR:-"$root_dir/.ci-artifacts/release-quality"}
project_name=${COMPOSE_PROJECT_NAME:-agelto_dev}
env_file=${ENV_FILE:-.env}

[[ $# -le 1 ]] || { echo 'Expected at most one release-quality group' >&2; exit 64; }
group=${1:-all}
# Besides `all` (every sample in one process, for local use) a group is exactly one sample or,
# for coverage, one shard: CI runs each in its own job.
case "$group" in
    all|profile|coverage|coverage-[1-4]|serial-[1-5]|random-104729|random-130363|random-155921) ;;
    *) echo "Unknown release-quality group: $group" >&2; exit 64 ;;
esac

wanted() { [[ "$group" == all || "$group" == "$1" ]]; }

cd "$root_dir"
[[ -n "$evidence_dir" ]] || { echo 'Evidence directory path must not be empty' >&2; exit 2; }
resolved_evidence=$(realpath -m "$evidence_dir")
resolved_root=$(realpath -m "$root_dir")
resolved_tmp=$(realpath -m "${TMPDIR:-/tmp}")
if [[ "$resolved_evidence" == "/" || "$resolved_evidence" == "$resolved_root" ]]; then
    echo "Refusing unsafe evidence directory: $evidence_dir" >&2
    exit 2
fi
if [[ "$resolved_evidence" != "$resolved_root"/* && "$resolved_evidence" != "$resolved_tmp"/* ]]; then
    echo "Refusing evidence directory outside repository or TMPDIR: $evidence_dir" >&2
    exit 2
fi
rm -rf "$evidence_dir"
mkdir -p "$evidence_dir"

if [[ "$project_name" == agelto_core_test ]]; then
    compose=(docker compose --project-directory "$root_dir/docker" --project-name "$project_name" \
        --env-file "$env_file" -f "$root_dir/docker/compose.core-test.yml")
    if [[ "${CORE_TEST_PG_TMPFS:-0}" == 1 ]]; then
        compose+=(-f "$root_dir/docker/compose.core-test-memory.yml")
    fi
    app=("${compose[@]}" exec -T app)
else
    # Retain the existing local release evidence carrier.
    make test-preflight ENV_FILE="$env_file"
    compose=(docker compose --project-directory "$root_dir" --project-name "$project_name" \
        --env-file "$env_file" -f "$root_dir/docker-compose.yml")
    app=("${compose[@]}" exec -T -e APP_ENV=testing -e DB_DATABASE=agelto_test -e DB_HOST=postgres app)
fi
app_root=$("${compose[@]}" exec -T app pwd)

run_test() (
    local name=$1
    shift

    # Select the isolated temp directory before Pest enumerates a large suite.
    local php=(php -d memory_limit=1G -d "auto_prepend_file=$app_root/tests/prepare-root.php")
    local subproc_dir=""
    local subproc_run_id=""
    local subproc_sha=""
    local extra_env=()
    if [[ "$name" == coverage || "$name" == coverage-[1-4] ]]; then
        # Coverage retains per-test execution data for the full corpus.
        # Exclude dependency and runtime trees explicitly.
        php+=(-d memory_limit=2G -d pcov.enabled=1 -d "pcov.directory=$app_root" \
              -d 'pcov.exclude=~(vendor|storage|node_modules)~')
        subproc_run_id="rq-$(date -u +%Y%m%dT%H%M%SZ)-$$-$name"
        subproc_sha=$(git rev-parse HEAD)
        subproc_dir="$app_root/storage/app/release-quality/subproc-cov-$subproc_run_id"
        cleanup_coverage() {
            local dir=storage/app/release-quality
            "${app[@]}" rm -rf -- "$subproc_dir" "$dir/$name.raw.php" "$dir/$name.php.tmp" "$dir/coverage-clover.xml.tmp"
        }
        trap cleanup_coverage EXIT
        "${app[@]}" mkdir -m 0700 "$subproc_dir"
        extra_env=(
            "AGELTO_SUBPROCESS_COVERAGE_DIR=$subproc_dir"
            "AGELTO_SUBPROCESS_COVERAGE_RUN_ID=$subproc_run_id"
            "AGELTO_SUBPROCESS_COVERAGE_SHARD=$name"
            "AGELTO_SUBPROCESS_COVERAGE_SHA=$subproc_sha"
        )
    fi
    if [[ "$project_name" == agelto_core_test ]]; then
        extra_env+=(AGELTO_RELEASE_TIMINGS=1)
    fi
    local started finished elapsed
    started=$(date +%s%3N)
    local pest=()
    if ((${#extra_env[@]} > 0)); then
        pest=(env "${extra_env[@]}")
    fi
    pest+=("${php[@]}" ./vendor/bin/pest --ci --no-tia --compact --log-junit="storage/app/release-quality/$name.xml" "$@")
    if [[ "$project_name" == agelto_core_test ]]; then
        if ! PYTHONPATH="$root_dir/docker/tests/process-core" python3 -B - "$evidence_dir" "$name" "${pest[@]}" <<'PYTHON'
from pathlib import Path
import sys
from rig import bounded_pest

folder, name = Path(sys.argv[1]), sys.argv[2]
sys.exit(bounded_pest(folder, name, sys.argv[3:], folder / (name + ".txt")).returncode)
PYTHON
        then
            # Preserve the failing JUnit and every earlier sample for diagnosis.
            # A failed sample still exits before any group provenance is written.
            "${compose[@]}" cp "app:$app_root/storage/app/release-quality/$name.xml" "$evidence_dir/$name.xml" || :
            cat "$evidence_dir/$name.txt" >&2
            exit 1
        fi
    elif ! "${app[@]}" "${pest[@]}" >"$evidence_dir/$name.txt" 2>&1; then
        "${compose[@]}" cp "app:$app_root/storage/app/release-quality/$name.xml" "$evidence_dir/$name.xml" || :
        cat "$evidence_dir/$name.txt" >&2
        exit 1
    fi
    if [[ "$name" == coverage ]]; then
        "${app[@]}" php -d memory_limit=3G docker/scripts/merge-subprocess-coverage.php \
            --base-php="storage/app/release-quality/coverage.raw.php" \
            --subproc-dir="$subproc_dir" \
            --run-id="$subproc_run_id" \
            --shard="$name" \
            --sha="$subproc_sha" \
            --app-root="$app_root" \
            --out-clover="storage/app/release-quality/coverage-clover.xml"
    elif [[ "$name" == coverage-[1-4] ]]; then
        "${app[@]}" php -d memory_limit=3G docker/scripts/merge-subprocess-coverage.php \
            --base-php="storage/app/release-quality/$name.raw.php" \
            --subproc-dir="$subproc_dir" \
            --run-id="$subproc_run_id" \
            --shard="$name" \
            --sha="$subproc_sha" \
            --app-root="$app_root" \
            --out-php="storage/app/release-quality/$name.php"
    fi
    finished=$(date +%s%3N)
    elapsed=$((finished - started))
    printf '%s\n' "$elapsed" >"$evidence_dir/$name.milliseconds"
    "${compose[@]}" cp "app:$app_root/storage/app/release-quality/$name.xml" "$evidence_dir/$name.xml"
)

"${app[@]}" sh -ec 'rm -rf storage/app/release-quality && mkdir -p storage/app/release-quality'

for run in 1 2 3 4 5; do
    if wanted "serial-$run"; then run_test "serial-$run"; fi
done
if wanted profile; then
    run_test profile --profile
fi
if wanted coverage; then
    run_test coverage --coverage-php=storage/app/release-quality/coverage.raw.php
fi
if [[ "$group" == coverage-[1-4] ]]; then
    shard=${group#coverage-}
    run_test "$group" "--shard=$shard/4" "--coverage-php=storage/app/release-quality/$group.raw.php"
fi
for seed in 104729 130363 155921; do
    if wanted "random-$seed"; then run_test "random-$seed" --order-by=random --random-order-seed="$seed"; fi
done

"${compose[@]}" cp "app:$app_root/storage/app/release-quality/." "$evidence_dir/"
if [[ "$group" == all ]]; then
    python3 docker/scripts/check-release-quality.py \
        --budget tests/performance-budget.json \
        --evidence "$evidence_dir" \
        --write-summary "$evidence_dir/summary.json"
else
    python3 docker/scripts/release-quality-groups.py write "$group" "$evidence_dir"
fi

printf 'Release-quality evidence: %s\n' "$evidence_dir"
