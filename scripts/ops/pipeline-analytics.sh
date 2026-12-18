#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
export PIPELINE_PROJECT=${PIPELINE_PROJECT:-agelto_dev}
snapshot=$(timeout 45 docker exec "$PIPELINE_PROJECT-app-1" php artisan ops:pipeline-analytics --no-ansi) || {
    echo 'UNKNOWN pipeline snapshot unavailable' >&2
    exit 1
}
exec python3 scripts/ops/pipeline_analytics.py <<<"$snapshot"
