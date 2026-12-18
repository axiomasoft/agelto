#!/usr/bin/env bash
set -euo pipefail

root_dir=$(git rev-parse --show-toplevel)
cd "$root_dir"
workflows=(.github/workflows/*.yml)
if command -v actionlint >/dev/null; then
    actionlint -no-color "${workflows[@]}"
else
    docker run --rm -v "$root_dir:/workspace:ro" -w /workspace --entrypoint actionlint \
        rhysd/actionlint@sha256:ef8299f97635c4c30e2298f48f30763ab782a4ad2c95b744649439a039421e36 \
        -no-color "${workflows[@]}"
fi

python3 -B docker/tests/ci_contract.py
python3 -B docker/tests/test_deploy_prod.py
