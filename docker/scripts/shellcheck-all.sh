#!/usr/bin/env bash

set -euo pipefail

if ! command -v shellcheck >/dev/null 2>&1; then
    printf 'shellcheck is required but not found in PATH\n' >&2
    exit 127
fi

# Read all Git-tracked shell scripts safely (preserving spaces and special characters).
files=()
if ! mapfile -d '' -t files < <(git ls-files -z -- '*.sh') || ! wait "$!"; then
    printf 'Failed to list tracked shell scripts with git ls-files\n' >&2
    exit 1
fi

if ((${#files[@]} == 0)); then
    printf 'No tracked *.sh files found by git ls-files\n' >&2
    exit 1
fi

shellcheck -S warning -- "${files[@]}"
