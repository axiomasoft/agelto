#!/usr/bin/env bash

set -euo pipefail

root_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$root_dir"

ci_workflow=.github/workflows/ci.yml
tia_workflow=.github/workflows/tia-baseline.yml
deep_workflow=.github/workflows/deep-checks.yml
core_setup=.github/actions/setup-core-test/action.yml
vendor_setup=.github/actions/setup-vendors/action.yml

for required_file in "$ci_workflow" "$tia_workflow" "$deep_workflow" "$core_setup" "$vendor_setup" .github/CODEOWNERS docker/scripts/coverage-gate.py; do
    test -f "$required_file" || { echo "Missing CI carrier: $required_file" >&2; exit 1; }
done

docker run --rm -v "$root_dir:/workspace:ro" -w /workspace --entrypoint actionlint \
    rhysd/actionlint@sha256:ef8299f97635c4c30e2298f48f30763ab782a4ad2c95b744649439a039421e36 \
    -no-color .github/workflows/ci.yml .github/workflows/tia-baseline.yml .github/workflows/deep-checks.yml .github/workflows/coverage-shards.yml

grep -q '^  pull_request:$' "$ci_workflow"
grep -q '^  push:$' "$ci_workflow"
grep -q '^permissions:$' "$ci_workflow"
grep -q '^  contents: read$' "$ci_workflow"
grep -q '^concurrency:$' "$ci_workflow"
grep -Fq '  cancel-in-progress: ${{ github.event_name == '\''pull_request'\'' }}' "$ci_workflow"
if grep -rnE 'pull_request_target|write-all|continue-on-error|verify:[[:space:]]*false|secrets\.[A-Za-z_]+.*cache|cache.*secrets' .github/workflows; then
    echo 'Forbidden workflow configuration' >&2
    exit 1
fi
# Deep runs are started on demand only (paid minutes once the repository is private), and
# dependency updates are reviewed by hand, so no cron triggers and no update bots.
if grep -rnE '^[[:space:]]*schedule:' .github/workflows; then
    echo 'Workflows must not run on a schedule; use workflow_dispatch' >&2
    exit 1
fi
if ls .github/dependabot.y*ml .github/renovate.json* renovate.json* 2>/dev/null | grep -q .; then
    echo 'Automated dependency-update bots are not used in this repository' >&2
    exit 1
fi

python3 - <<'PY'
import re
from pathlib import Path

for path in [*Path('.github/workflows').glob('*.yml'), *Path('.github/actions').glob('*/action.yml')]:
    for number, line in enumerate(path.read_text().splitlines(), start=1):
        if 'uses:' not in line:
            continue
        reference = line.split('uses:', 1)[1].split('#', 1)[0].strip()
        if reference.startswith('./'):
            continue
        if not re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)?@[0-9a-f]{40}', reference):
            raise SystemExit(f'{path}:{number}: action is not pinned to a full SHA')
PY

grep -Eq 'actions/cache/restore@[0-9a-f]{40}' "$core_setup"
grep -Eq 'actions/cache/save@[0-9a-f]{40}' "$core_setup"
grep -Fq "github.event_name == 'push'" "$ci_workflow"
grep -Eq "runner\.os.*runner\.arch.*hashFiles\('composer\.lock', 'pnpm-lock\.yaml', 'pnpm-workspace\.yaml'\)" "$core_setup"
grep -Fq 'make core-test-up' "$core_setup"
grep -Fq 'php artisan filament:assets --no-interaction' "$core_setup"
grep -Fq 'php artisan livewire:publish --assets --no-interaction' "$core_setup"
! grep -Fq 'DB_CONNECTION: sqlite' "$core_setup"
grep -Fq 'vendor_manifest.py --rows' "$vendor_setup"
# Every pinned vendor repository gets its own credential-free checkout.
vendor_keys=$(python3 -B docker/scripts/vendor_manifest.py --rows | cut -f1)
for key in $vendor_keys; do
    grep -Fq "path: local/vendors/$key" "$vendor_setup"
done
[[ $(grep -Fc 'persist-credentials: false' "$vendor_setup") -eq $(wc -w <<< "$vendor_keys") ]]

python3 - <<'PYCODE'
import json
import re
import subprocess
import textwrap
from pathlib import Path

workflows = Path('.github/workflows')
ci = (workflows / 'ci.yml').read_text()
tia = (workflows / 'tia-baseline.yml').read_text()
jobs = dict(re.findall(r'^  ([a-z][a-z0-9-]+):\n((?:^ {4,}.*\n|^\n)*)', ci.split('jobs:\n', 1)[1], re.M))
for name, target in {'quality': 'core-quality', 'tests': 'core-test-shard',
                     'release-samples': 'core-test-release-sample', 'coverage-shards': 'core-test-release-sample', 'faults': 'core-test-faults',
                     'load': 'core-test-load'}.items():
    assert './.github/actions/setup-core-test' in jobs[name], f'{name} must boot the isolated rig'
    assert f'run: make {target}' in jobs[name], f'{name} must run {target}'
for name in ('release-samples', 'coverage-shards', 'coverage-merge', 'release-quality', 'load'):
    condition = re.search(r'^    if: (.*)$', jobs[name], re.M).group(1)
    assert condition == "needs.changes.outputs.release == 'true'", f'{name} runs only on the release path'
for name in ('quality', 'tests'):
    assert "needs.changes.outputs.routine == 'true'" in jobs[name], f'{name} runs only on the routine path'
routing = jobs['changes'].split('      - id: full\n', 1)[1].split('      - id: filter\n', 1)[0]
for event, routine, release in (('pull_request', 'true', 'false'), ('push', 'true', 'false'), ('release', 'false', 'true')):
    run = subprocess.run(['bash', '-c', textwrap.dedent(routing.split('        run: |\n', 1)[1])], capture_output=True, text=True,
                         env={'EVENT': event, 'SCOPE': '', 'GITHUB_OUTPUT': '/dev/stdout'}, check=True)
    assert f'routine={routine}' in run.stdout and f'release={release}' in run.stdout, (event, run.stdout)
for scope, routine, release in (('routine', 'true', 'false'), ('full', 'false', 'true'), ('', 'false', 'true')):
    run = subprocess.run(['bash', '-c', textwrap.dedent(routing.split('        run: |\n', 1)[1])], capture_output=True, text=True,
                         env={'EVENT': 'workflow_dispatch', 'SCOPE': scope, 'GITHUB_OUTPUT': '/dev/stdout'}, check=True)
    assert 'all=true' in run.stdout and f'routine={routine}' in run.stdout and f'release={release}' in run.stdout, (scope, run.stdout)
assert "if: needs.changes.outputs.php == 'true'" in jobs['faults']
assert 'shard: [1, 2]' in jobs['faults'] and 'SHARD: ${{ matrix.shard }}/2' in jobs['faults']
assert 'shard: [1, 2, 3, 4]' in jobs['tests'] and 'max-parallel: 4' in jobs['tests']
assert "SHARD: ${{ matrix.shard }}/4" in jobs['tests']
assert 'CORE_TEST_PARALLEL: auto' in jobs['tests']
assert 'ENV_FILE: .env.example' in ci and 'ENV_FILE: .env.example' in tia
assert 'run: make bootstrap MODE=dev' not in ci + tia
assert 'make core-test-tia' in tia and './.github/actions/setup-core-test' in tia
# The rig's own TIA budget must fire before the job limit, so a slow recording fails with evidence.
tia_budget = int(re.search(r'"tia": (\d+)', Path('docker/tests/process-core/rig.py').read_text()).group(1))
tia_timeout = int(re.search(r'^    timeout-minutes: (\d+)$', tia, re.M).group(1))
assert tia_timeout * 60 >= tia_budget + 600, f'TIA job timeout {tia_timeout} min must exceed the rig budget {tia_budget} s plus setup'
# DAG: path routing -> cheap preflight -> rig jobs -> one required gate.
assert 'dorny/paths-filter@' in jobs['changes']
browser_filter = jobs['changes'].split('            browser:\n', 1)[1].split('            image:\n', 1)[0]
assert "'docker/tests/clean-install-e2e.sh'" in browser_filter
for name in ('quality', 'tests', 'faults', 'e2e'):
    assert re.search(r'^    needs: \[changes, preflight\]$', jobs[name], re.M), f'{name} must wait for preflight'
for name in ('release-samples', 'coverage-shards', 'load'):
    assert re.search(r'^    needs: \[changes, preflight\]$', jobs[name], re.M), f'{name} must wait for preflight'
assert re.search(r'^    needs: \[changes, preflight, coverage-shards\]$', jobs['coverage-merge'], re.M)
assert re.search(r'^    needs: \[changes, preflight, release-samples, coverage-merge\]$', jobs['release-quality'], re.M)
# One job per release sample: 5 serial, 3 selected-serial, 3 random orders and the profile run.
samples = re.findall(r'^          - (\S+)$', jobs['release-samples'].split('        sample:\n', 1)[1], re.M)
assert samples == ['profile', *(f'serial-{i}' for i in range(1, 6)), *(f'selected-serial-{i}' for i in range(1, 4)),
                   'random-104729', 'random-130363', 'random-155921'], samples
assert 'PROCESS_CORE_RELEASE_GROUP: ${{ matrix.sample }}' in jobs['release-samples']
assert 'check-sample-budget.py' in jobs['release-samples']
assert 'PROCESS_CORE_RELEASE_GROUP: coverage-${{ matrix.shard }}' in jobs['coverage-shards']
assert 'shard: [1, 2, 3, 4]' in jobs['coverage-shards']
assert './.github/actions/setup-core-test' in jobs['coverage-merge']
assert 'run: make core-test-reset' in jobs['coverage-merge']
assert 'merge-coverage-shards.py' in jobs['coverage-merge']
assert 'check-coverage-floor.py' in jobs['coverage-merge']
assert 'check-sample-budget.py' in jobs['coverage-merge']
assert 'release-quality-groups.py verify' in jobs['release-quality']
assert '--require-coverage-shards' in jobs['release-quality']
assert 'check-release-quality.py' in jobs['release-quality']
for step in ('ci-contract.sh', 'zizmorcore/zizmor-action@', 'docker/scripts/squawk-migrations.sh', 'shellcheck -S warning', 'DocsIntegrityTest.php', 'unittest discover -s docker/tests/process-core', 'pint --test', 'phpstan analyse'):
    assert step in jobs['preflight'], f'preflight must run {step}'
gate = jobs['ci-gate']
assert '    if: always()' in gate and 'toJSON(needs)' in gate
declared = set(jobs) - {'ci-gate'}
gate_needs = set(re.search(r'^    needs: \[(.*)\]$', gate, re.M).group(1).split(', '))
assert gate_needs == declared, f'ci-gate must need every job: {sorted(declared - gate_needs)}'
gate_shell = textwrap.dedent(gate.split('        run: |\n', 1)[1])
release = {name: 'success' for name in gate_needs}
release.update(quality='skipped', tests='skipped')

def check_gate(release_path, statuses, success):
    results = {name: {'result': status} for name, status in statuses.items()}
    run = subprocess.run(['bash', '-c', gate_shell], capture_output=True, text=True,
                         env={'RELEASE': release_path, 'RESULTS': json.dumps(results)})
    assert (run.returncode == 0) == success, (release_path, statuses, run.stdout, run.stderr)

check_gate('true', release, True)
for name in ('changes', 'preflight', 'rust', 'rust-supply-chain', 'release-samples', 'coverage-shards', 'coverage-merge', 'release-quality', 'faults', 'load', 'e2e', 'build-security'):
    check_gate('true', {**release, name: 'skipped'}, False)
check_gate('false', {**release, 'load': 'skipped'}, True)
for status in ('failure', 'cancelled'):
    check_gate('false', {**release, 'tests': status}, False)
assert all('timeout-minutes:' in body for body in jobs.values()), 'every job needs a timeout'
# Every Rust tool is formatted, linted with denied warnings and tested on its own path filter.
rust_filter = jobs['changes'].split('            rust:\n', 1)[1]
assert "'tools/**'" in rust_filter.split('\n\n', 1)[0]
assert "'docker/supervisor/**'" in rust_filter.split('\n\n', 1)[0]
assert re.search(r'^    needs: changes$', jobs['rust'], re.M)
crates = re.search(r'^        crate: \[(.*)\]$', jobs['rust'], re.M).group(1).split(', ')
assert sorted(crates) == sorted(p.parent.name for p in Path('tools').glob('*/Cargo.toml')), crates
for step in ('cargo fmt --check', 'cargo clippy --locked --all-targets -- -D warnings', 'cargo test --locked'):
    assert step in jobs['rust'], f'rust must run {step}'
# Squawk lints exactly the added or modified migrations that path routing lists.
migrations_filter = jobs['changes'].split('            migrations:\n', 1)[1].split('            php:\n', 1)[0]
assert "added|modified: 'database/migrations/*.php'" in migrations_filter
assert 'list-files: json' in jobs['changes'] and 'steps.filter.outputs.migrations_files' in jobs['changes']
assert 'needs.changes.outputs.migrations' in jobs['preflight']
# Every Rust tool's lock file is checked by cargo-deny under the shared policy.
assert re.search(r'^    needs: changes$', jobs['rust-supply-chain'], re.M)
assert "if: needs.changes.outputs.rust == 'true'" in jobs['rust-supply-chain']
assert './.github/actions/setup-cargo-deny' in jobs['rust-supply-chain']
assert 'docker/scripts/cargo-deny-tools.sh' in jobs['rust-supply-chain']
# Deep checks start only by hand; mutation testing stays serial (pestphp/pest#1937) and guarded.
deep = (workflows / 'deep-checks.yml').read_text()
assert re.search(r'^on:\n  workflow_dispatch:\n', deep, re.M), 'deep-checks.yml must start only via workflow_dispatch'
assert not re.search(r'^  (push|pull_request|release|workflow_run):', deep, re.M), 'deep-checks.yml must have no automatic trigger'
deep_jobs = dict(re.findall(r'^  ([a-z][a-z0-9-]+):\n((?:^ {4,}.*\n|^\n)*)', deep.split('jobs:\n', 1)[1], re.M))
assert set(deep_jobs) == {'mutation', 'flaky', 'rust-advisories'}, sorted(deep_jobs)
assert all('timeout-minutes:' in body for body in deep_jobs.values()), 'every deep check needs a timeout'
assert 'docker/scripts/mutation-run.py' in deep_jobs['mutation'] and '--parallel' not in deep_jobs['mutation']
assert '--parallel' not in Path('docker/scripts/mutation-run.py').read_text().split('def mutate_command', 1)[1].split('def ', 1)[0]
profiles = json.loads(Path('tests/mutation-profiles.json').read_text())['profiles']
assert sorted(profiles) == sorted(re.search(r'profile: \[(.*)\]', deep_jobs['mutation']).group(1).split(', ')), 'matrix must list every mutation profile'
assert 'actions: read' in deep_jobs['flaky'] and 'docker/scripts/flaky-report.py collect' in deep_jobs['flaky']
assert 'docker/scripts/cargo-deny-tools.sh advisories' in deep_jobs['rust-advisories']
PYCODE
grep -Fq 'coverage_contract' docker/scripts/check-release-quality.py
grep -Fq 'DocsIntegrityTest.php' docker/tests/process-core/rig.py
grep -Fq '"audit", "--locked", "--no-interaction"' docker/tests/process-core/rig.py
grep -Fq 'clean-install-e2e.sh' "$ci_workflow"
grep -Fq 'E2E_ARTIFACT_DIR: ci-artifacts' "$ci_workflow"
! grep -Fq '.ci-artifacts/' "$ci_workflow"
grep -Fq 'E2E_ARTIFACT_DIR' docker/tests/clean-install-e2e.sh
grep -Fq 'E2E_AUTH_FILE="$candidate/.e2e-auth/$run_id/admin.json"' docker/tests/clean-install-e2e.sh
! grep -Fq 'E2E_AUTH_FILE="$output_dir/admin.json"' docker/tests/clean-install-e2e.sh
grep -Fq 'export IMAGE_TAG="$image_tag"' docker/tests/clean-install-e2e.sh
grep -Fq 'playwright-report/index.html' "$ci_workflow"
grep -Fq 'playwright-report/**' "$ci_workflow"
grep -Fq 'test-results/**' "$ci_workflow"
[[ $(grep -Fc 'uses: ./.github/actions/setup-vendors' "$ci_workflow") -eq 3 ]]
grep -Fq 'make image:build' "$ci_workflow"
grep -Fq 'docker build --build-arg SOURCE_SHA="$GITHUB_SHA" -t "agelto/postgres:$IMAGE_TAG"' "$ci_workflow"
grep -Fq 'pnpm audit --audit-level=high' "$ci_workflow"
[[ $(grep -Ec 'aquasecurity/trivy-action@[0-9a-f]{40}' "$ci_workflow") -eq 6 ]]
grep -Fq 'include-hidden-files: true' "$tia_workflow"
grep -Fq 'pest-tia-baseline' "$tia_workflow"
grep -Fq 'baselined()' tests/Pest.php
grep -q 'test.*junit' docker/Makefile
grep -q 'test.*tia-baseline-export' docker/Makefile
grep -Fq -- '--ci --no-tia' docker/Makefile

if grep -Eq 'AZGUARD_CI_TOKEN|ci-private-dependency-preflight' "$ci_workflow" "$tia_workflow"; then
    echo 'Forbidden workflow configuration' >&2
    exit 1
fi

grep -Fq 'prod:storage:init' docker/tests/clean-install-e2e.sh
grep -Eq 'vendor_manifest\.py.*--rows' docker/tests/clean-install-e2e.sh
if grep -q 'estimates/files/.*\.gsfx' docker/compose.core-test.yml; then
    echo 'The isolated rig must use the tracked GSFX fixture' >&2
    exit 1
fi


echo 'CI contract passed'
