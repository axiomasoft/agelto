#!/usr/bin/env bash
# Lints the given Laravel migrations with Squawk: each file's up() is rendered to SQL by
# `php artisan db:migration-sql` (pretend mode; statements are recorded, not executed) and the
# scripts are checked against .squawk.toml. The PostgreSQL connection in DB_* is only used to
# read the server version, which the schema grammar needs; nothing is written to it.
#
#   SQUAWK=/path/to/squawk bash docker/scripts/squawk-migrations.sh database/migrations/x.php ...
set -euo pipefail

root_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$root_dir"

if [[ $# -eq 0 ]]; then
    echo 'No migrations given; nothing to lint.'
    exit 0
fi

sql_dir=$(mktemp -d)
trap 'rm -rf "$sql_dir"' EXIT

for migration in "$@"; do
    if ! php artisan db:migration-sql "$migration" > "$sql_dir/$(basename "$migration" .php).sql"; then
        printf 'Failed to render SQL for %s\n' "$migration" >&2
        exit 1
    fi
done

"${SQUAWK:-squawk}" --config .squawk.toml "$sql_dir"/*.sql
