"""One plan drives both job selection and the two result checks."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys

FAST = {"changes", "preflight", "dependencies", "manifest", "schema", "lint", "phpstan",
        "docs", "kit-build", "kit-contract", "unit", "rust", "rust-supply-chain"}
RELEASE = {"load", "release-samples", "coverage-shards", "coverage-merge", "release-quality"}
COVERAGE = {".github/actions/release-sample/action.yml",
            "docker/tests/process-core/rig.py", "phpunit.xml", "docker/scripts/collect-release-quality-evidence.sh",
            "docker/scripts/release-quality-groups.py", "docker/scripts/merge-coverage-shards.py",
            "docker/scripts/compare-coverage-shards.py"}
FRONTEND = {"package.json", "pnpm-lock.yaml", "pnpm-workspace.yaml", "vite.config.js"}
COMPOSER = {"composer.json", "composer.lock", "docker/private-vendors.lock.json"}
# Last revision before adding the GC/backpressure indexes. Without a previous release
# tag we still lint all migrations added or edited since adopting this policy.
SQUAWK_BASE = "6e60b80c78d94845954205849dea9bd5e8f77380"


def route(event, scope, paths):
    if event not in {"pull_request", "merge_group", "push", "workflow_dispatch", "release"}:
        raise ValueError(f"Unknown event: {event}")
    release = event == "release" or event == "workflow_dispatch" and scope != "routine"
    full = release or event == "workflow_dispatch" or paths is None
    paths = set(paths or ())

    def touches(*prefixes):
        return any(path.startswith(prefixes) for path in paths)

    ci = full or touches(".github/workflows/ci.yml", ".github/actions/setup-core-test/",
                         ".github/actions/setup-vendors/", ".github/actions/setup-php/",
                         ".github/actions/prepare-runtime/", ".github/actions/restore-", ".github/actions/collect-diagnostics/",
                         ".github/actions/release-sample/", "docker/scripts/ci/", "docker/tests/ci-contract.sh")
    docs = ci or touches("docs/", "scripts/documentation/") or any(p.endswith(".md") for p in paths)
    docker = touches("docker/", "docker-compose", ".dockerignore", ".env")
    php = ci or docker or bool(paths & (FRONTEND | COMPOSER)) or touches(
        "app/", "bootstrap/", "config/", "database/", "lang/", "routes/", "resources/", "public/",
        "tests/", "phpstan") or any(
        p.startswith("scripts/") and not p.startswith("scripts/documentation/") for p in paths) or bool(paths & {
            "Makefile", "artisan", "pint.json", ".squawk.toml", "phpunit.xml"})
    kit = ci or touches("tools/estimates-kit/", "app/Services/Procurement/Prepare/",
                         "app/Services/Procurement/Extraction/", "app/Dto/Procurement/Ai/Planning/",
                         "tests/Fixtures/Procurement/Extraction/", "resources/corpus/estimates/", ".github/actions/setup-cargo/")
    supervisor = ci or touches("tools/agelto-supervisor/", "docker/supervisor/", ".github/actions/setup-cargo/")
    crates = [name for name, enabled in (("estimates-kit", kit), ("agelto-supervisor", supervisor)) if enabled]
    coverage = event == "pull_request" and (bool(paths & COVERAGE) or touches("docker/tests/process-core/test_merge_coverage",
                                 "docker/tests/process-core/test_compare_coverage", ".github/actions/release-sample/"))
    php |= coverage
    browser = ci or touches("e2e/", "playwright.config.", "docker/tests/clean-install-e2e.sh",
                             "app/Filament/", "app/Guards/", "app/Policies/", "resources/views/", "routes/web.php",
                             "docker/scripts/bootstrap.sh", ".github/actions/setup-node/")
    image = ci or docker or bool(paths & (FRONTEND | COMPOSER)) or touches("resources/", "public/", ".github/trivy/")
    if event != "pull_request":
        browser |= php or image
    jobs = {"changes", "preflight", "fast-gate"}
    if php or docs or kit:
        jobs.add("dependencies")
    if php:
        jobs.update({"manifest", "lint", "phpstan", "quality", "faults"})
        if not release:
            jobs.update({"unit", "tests", "timings"})
    if php or touches("docs/dev/process-schema.md", "docs/dev/runbooks/process-test-rig.md"):
        jobs.add("manifest")
    if php or docs:
        jobs.add("docs")
    if php or kit:
        jobs.update({"kit-build", "kit-contract"})
    if crates:
        jobs.add("rust")
    if crates or touches("tools/deny.toml", ".github/actions/setup-cargo-deny/"):
        jobs.add("rust-supply-chain")
    if ci or touches("database/migrations/", ".squawk.toml", "docker/scripts/squawk-migrations.sh",
                     "app/Console/Commands/Database/MigrationSqlCommand.php"):
        jobs.add("schema")
    if image or browser:
        jobs.add("build-security")
    if browser:
        jobs.add("e2e")
    if coverage:
        jobs.update({"coverage-shards", "coverage-merge"})
    if release:
        jobs.update(RELEASE)
    return {"jobs": sorted(jobs), "crates": crates, "release": release, "compare": coverage,
            "build_docs": docs or bool(paths & FRONTEND)}


def changed(base):
    if not base or base == "0" * 40:
        return None
    if not re.fullmatch("[a-f0-9]{40}", base):
        raise ValueError("Invalid base SHA")
    if subprocess.run(["git", "cat-file", "-e", base + "^{commit}"], capture_output=True).returncode:
        return None
    raw = subprocess.check_output(["git", "diff", "--no-renames", "--name-only", "-z", base, "HEAD"])
    return set(raw.decode().split("\0")) - {""}


def plan():
    event = os.environ["GITHUB_EVENT_NAME"]
    paths = changed(os.environ.get("BASE_SHA"))
    result = route(event, os.environ.get("SCOPE"), paths)
    migrations = set()
    if "schema" in result["jobs"]:
        if paths is None or any(p == ".squawk.toml" or p.startswith(("database/migrations/support/",
                "docker/scripts/squawk-migrations.sh", "app/Console/Commands/Database/")) for p in paths):
            tag = subprocess.run(["git", "describe", "--tags", "--abbrev=0", "HEAD^"],
                                 capture_output=True, text=True).stdout.strip()
            base = subprocess.check_output(["git", "rev-parse", "--verify", "--end-of-options", tag + "^{commit}"],
                                           text=True).strip() if tag else SQUAWK_BASE
            paths = changed(base)
        files = {str(p) for p in Path("database/migrations").glob("*.php")}
        migrations = files if paths is None else files & paths
    result["migrations"] = sorted(migrations)
    print(json.dumps(result, indent=2))
    with open(os.environ["GITHUB_OUTPUT"], "a") as out:
        for key, value in result.items():
            print(f"{key}={json.dumps(value, separators=(',', ':'))}", file=out)


def failed(required, statuses, fast=False):
    required = set(required)
    if not {"changes", "preflight", "fast-gate"} <= required:
        raise ValueError("Incomplete CI plan")
    if fast:
        required &= FAST
    bad = {name for name, status in statuses.items() if status not in {"success", "skipped"}}
    return bad | {name for name in required if statuses.get(name) != "success"}


if __name__ == "__main__":
    if sys.argv[1:] == ["plan"]:
        plan()
    elif sys.argv[1:] in (["fast"], ["gate"]):
        statuses = {name: job["result"] for name, job in json.loads(os.environ["RESULTS"]).items()}
        print(json.dumps(statuses, indent=2))
        bad = failed(json.loads(os.environ["REQUIRED"]), statuses, sys.argv[1] == "fast")
        if bad:
            sys.exit("CI gate failed: " + ", ".join(sorted(bad)))
    else:
        sys.exit("Expected plan, fast or gate")
