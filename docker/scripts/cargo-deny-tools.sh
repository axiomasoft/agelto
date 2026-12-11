#!/usr/bin/env bash
# Runs cargo-deny for every Rust tool under tools/ (each crate has its own Cargo.lock) with the
# shared policy tools/deny.toml. All crates are checked before the exit status is decided, so
# one run reports every finding. Pass check names (advisories, licenses, ...) to narrow it.
set -euo pipefail

root_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$root_dir"

shopt -s nullglob
manifests=(tools/*/Cargo.toml)
if [[ ${#manifests[@]} -eq 0 ]]; then
    echo 'No Rust tools found under tools/' >&2
    exit 1
fi

failed=()
for manifest in "${manifests[@]}"; do
    echo "::group::cargo deny ${manifest%/Cargo.toml}"
    if ! cargo-deny --locked --manifest-path "$manifest" --config tools/deny.toml check "$@"; then
        failed+=("${manifest%/Cargo.toml}")
    fi
    echo '::endgroup::'
done

if [[ ${#failed[@]} -gt 0 ]]; then
    echo "cargo-deny failed for: ${failed[*]}" >&2
    exit 1
fi
