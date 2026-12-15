#!/usr/bin/env bash

set -euo pipefail

root_dir=''
env_file=''
project_name=''
create=false
phase=readiness

usage() { echo 'usage: test-database.sh --root <repository> --env-file <path> --project-name <name> [--create] [--phase identity|readiness]' >&2; }

while (($#)); do
    case "$1" in
        --root) [[ $# -ge 2 ]] || { usage; exit 64; }; root_dir="$2"; shift 2 ;;
        --env-file) [[ $# -ge 2 ]] || { usage; exit 64; }; env_file="$2"; shift 2 ;;
        --project-name) [[ $# -ge 2 ]] || { usage; exit 64; }; project_name="$2"; shift 2 ;;
        --create) create=true; shift ;;
        --phase) [[ $# -ge 2 ]] || { usage; exit 64; }; phase="$2"; shift 2 ;;
        *) usage; exit 64 ;;
    esac
done

[[ -n "$root_dir" && -n "$env_file" && -n "$project_name" ]] || { usage; exit 64; }
[[ "$project_name" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || { usage; exit 64; }
[[ "$phase" == identity || "$phase" == readiness ]] || { usage; exit 64; }

root_dir=$(cd "$root_dir" && pwd -P)
if [[ "$env_file" != /* ]]; then
    env_file="$root_dir/$env_file"
fi
[[ -f "$env_file" ]] || { echo "Missing environment file: $env_file" >&2; exit 64; }

test_database=$(sed -n 's/.*<env name="DB_DATABASE" value="\([^"]*\)".*/\1/p' "$root_dir/phpunit.xml" | head -n 1)
[[ "$test_database" == agelto_test ]] || { echo "Refusing non-test database: ${test_database:-missing}" >&2; exit 65; }

compose=(docker compose --project-directory "$root_dir" --project-name "$project_name" --env-file "$env_file" -f "$root_dir/docker-compose.yml")
grep -q postgres < <("${compose[@]}" ps --status running postgres) || { echo 'Postgres is not running.' >&2; exit 66; }
"${compose[@]}" exec -T postgres sh -lc 'pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' >/dev/null

if [[ "$phase" == identity ]] && ! $create; then
    printf 'Test database identity/connectivity ready: %s\n' "$test_database"
    exit 0
fi

if $create; then
    "${compose[@]}" exec -T postgres sh -lc "psql -v ON_ERROR_STOP=1 -U \"\$POSTGRES_USER\" -d postgres -tc \"SELECT 1 FROM pg_database WHERE datname = '$test_database'\" | grep -q 1 || createdb -U \"\$POSTGRES_USER\" -O \"\$POSTGRES_USER\" '$test_database'"
fi

grep -qx 1 < <("${compose[@]}" exec -T postgres sh -lc "psql -U \"\$POSTGRES_USER\" -d postgres -Atqc \"SELECT 1 FROM pg_database WHERE datname = '$test_database'\"") || { echo "Missing test database: $test_database" >&2; exit 67; }
if [[ "$phase" == identity ]]; then
    printf 'Test database identity/connectivity ready: %s\n' "$test_database"
    exit 0
fi
grep -q app < <("${compose[@]}" ps --status running app) || { echo 'Application container is not running.' >&2; exit 69; }

if ! migration_status=$("${compose[@]}" exec -T -e APP_ENV=testing -e DB_DATABASE="$test_database" app php artisan migrate:status --env=testing --no-interaction); then
    echo "Cannot inspect migrations in $test_database." >&2
    exit 70
fi

if grep -q Pending <<< "$migration_status"; then
    echo "Pending migrations in $test_database." >&2
    exit 68
fi

printf 'Test database ready: %s\n' "$test_database"
