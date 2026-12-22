"""One plan drives both job selection and the two result checks."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys

FAST = {"changes", "preflight", "dependencies", "manifest", "kit-build"}
RELEASE = {"load", "release-samples", "coverage-shards", "coverage-merge", "release-quality"}
COVERAGE = {".github/actions/release-sample/action.yml",
            "docker/tests/process-core/rig.py", "phpunit.xml", "docker/scripts/collect-release-quality-evidence.sh",
            "docker/scripts/release-quality-groups.py", "docker/scripts/merge-coverage-shards.py",
            "docker/scripts/compare-coverage-shards.py", "docker/scripts/merge-subprocess-coverage.php",
            "docker/scripts/check-new-file-coverage.py",
            "app/Services/Procurement/Prepare/Tools/SubprocessCoverageBridge.php"}
FRONTEND = {"package.json", "pnpm-lock.yaml", "pnpm-workspace.yaml", "vite.config.js"}
COMPOSER = {"composer.json", "composer.lock", "docker/private-vendors.lock.json"}
# Last revision before adding the GC/backpressure indexes. Without a previous release
# tag we still lint all migrations added or edited since adopting this policy.
SQUAWK_BASE = "6e60b80c78d94845954205849dea9bd5e8f77380"


def route(event, scope, paths, new_php_files=None):
    if event not in {"pull_request", "merge_group", "push", "workflow_dispatch", "release"}:
        raise ValueError(f"Unknown event: {event}")
    release = event == "release" or event == "workflow_dispatch" and scope != "routine"
    paths = set(paths or ())
    new_files = list(new_php_files or ())
    shell = any(p.endswith(".sh") for p in paths)
    known = FRONTEND | COMPOSER | {"Makefile", "artisan", "pint.json", ".squawk.toml",
                                  "phpunit.xml", "tools/deny.toml"}
    prefixes = ("docs/", "scripts/", "app/", "bootstrap/", "config/", "database/", "lang/",
                "routes/", "resources/", "public/", "tests/", "phpstan", "docker/", "docker-compose",
                ".dockerignore", ".env", "e2e/", "playwright.config.", "tools/estimates-kit/",
                "tools/agelto-supervisor/", ".github/trivy/")
    unknown = any(p not in known and not p.startswith(prefixes) and not p.endswith(".md") for p in paths)
    shell_only = event == "pull_request" and shell and all(p.endswith(".sh") for p in paths)
    full = event != "pull_request" or not paths or (unknown and not shell_only)

    def touches(*prefixes):
        return any(path.startswith(prefixes) for path in paths)

    ci = full or not shell_only and touches("docker/scripts/ci/", "docker/tests/ci-contract.sh", "docker/tests/ci_contract.py")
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
    if shell_only:
        # Keep the independent image, browser, migration and coverage triggers below.
        php = kit = supervisor = False
    crates = [name for name, enabled in (("estimates-kit", kit), ("agelto-supervisor", supervisor)) if enabled]
    coverage = event == "pull_request" and (bool(paths & COVERAGE) or touches("docker/tests/process-core/test_merge_coverage",
                                 "docker/tests/process-core/test_compare_coverage", ".github/actions/release-sample/"))
    new_file_coverage = event in {"pull_request", "merge_group"} and bool(new_files)
    php |= coverage or new_file_coverage
    browser = ci or touches("docker-compose", "docker/compose", "docker/php/entrypoint", "docker/scheduler",
                             "e2e/", "playwright.config.", "docker/tests/clean-install-e2e.sh",
                             "app/Filament/", "app/Guards/", "app/Policies/", "resources/views/", "routes/web.php",
                             "docker/scripts/bootstrap.sh", ".github/actions/setup-node/")
    image = ci or docker or bool(paths & (FRONTEND | COMPOSER)) or touches("resources/", "public/", ".github/trivy/")
    jobs = {"changes", "preflight", "fast-gate"}
    if php or docs or kit or image or browser or shell:
        jobs.add("dependencies")
    if shell:
        jobs.add("lint")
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
    if coverage or new_file_coverage:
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


def new_app_php_files(base, cwd=None):
    """Return new/copied/modified-rename PHP files under app/; pure renames (R100) are excluded."""
    if not base or base == "0" * 40:
        return None
    if not re.fullmatch("[a-f0-9]{40}", base):
        raise ValueError("Invalid base SHA")
    if subprocess.run(["git", "cat-file", "-e", base + "^{commit}"], capture_output=True, cwd=cwd).returncode:
        return None
    raw = subprocess.check_output(
        ["git", "diff", "--name-status", "-M", "-C", "-z", base, "HEAD", "--", "app/"],
        cwd=cwd,
    )
    tokens = [tok for tok in raw.decode().split("\0") if tok != ""]
    selected = set()
    i = 0
    while i < len(tokens):
        status = tokens[i]
        code = status[0]
        if code in {"R", "C"}:
            if i + 2 >= len(tokens):
                raise ValueError(f"Malformed git diff --name-status output near {status!r}")
            old_path, new_path = tokens[i + 1:i + 3]
            i += 3
            if code == "C" and new_path.endswith(".php"):
                selected.add(new_path)
            elif code == "R" and (status != "R100" or not old_path.endswith(".php")) and new_path.endswith(".php"):
                selected.add(new_path)
        else:
            if i + 1 >= len(tokens):
                raise ValueError(f"Malformed git diff --name-status output near {status!r}")
            path = tokens[i + 1]
            i += 2
            if code == "A" and path.endswith(".php"):
                selected.add(path)
    return sorted(selected)


def plan():
    event = os.environ["GITHUB_EVENT_NAME"]
    base = os.environ.get("BASE_SHA")
    paths = changed(base)
    new_files = new_app_php_files(base) if event in {"pull_request", "merge_group"} else []
    if new_files is None:
        sys.exit("Comparison base SHA is unavailable for new PHP file coverage")
    if event in {"pull_request", "merge_group"} and not new_files and os.getenv("GITHUB_STEP_SUMMARY"):
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
            print("No new app PHP files. Deletions and exact PHP renames are excluded.", file=summary)
    result = route(event, os.environ.get("SCOPE"), paths, new_php_files=new_files)
    result["new_php_files"] = new_files
    result["new_php_files_base_available"] = paths is not None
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
    report = {**result, "sha": os.environ["GITHUB_SHA"], "attempt": os.environ["GITHUB_RUN_ATTEMPT"],
              "run": os.environ["GITHUB_RUN_ID"], "event": event, "base": os.getenv("BASE_SHA")}
    Path(os.environ["RUNNER_TEMP"], "plan.json").write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps(report, indent=2))
    with open(os.environ["GITHUB_OUTPUT"], "a") as out:
        for key, value in result.items():
            print(f"{key}={json.dumps(value, separators=(',', ':'))}", file=out)


def failed(required, statuses, fast=False):
    if not isinstance(required, (list, set)) or len(set(required)) != len(required):
        raise ValueError("Invalid CI plan")
    required = set(required)
    if not {"changes", "preflight", "fast-gate"} < required:
        raise ValueError("Incomplete CI plan")
    for job, inputs in {"e2e": {"build-security"}, "timings": {"tests", "faults", "unit", "kit-contract", "docs"},
                        "tests": {"timings"}, "unit": {"timings"}, "build-security": {"dependencies"},
                        "quality": {"faults", "manifest", "lint", "phpstan", "docs", "kit-build", "kit-contract"}}.items():
        if job in required and not inputs <= required:
            raise ValueError(f"Incomplete CI plan for {job}")
    if fast:
        required &= FAST
    bad = {name for name, status in statuses.items() if status not in {"success", "skipped"}}
    if not fast:
        bad.update(name for name, status in statuses.items() if status == "success" and name not in required)
    return bad | {name for name in required if statuses.get(name) != "success"}


if __name__ == "__main__":
    if sys.argv[1:] == ["plan"]:
        plan()
    elif sys.argv[1:] in (["fast"], ["gate"]):
        needs = json.loads(os.environ["RESULTS"])
        statuses = {name: job.get("result") for name, job in needs.items()}
        print(json.dumps(statuses, indent=2))
        required = json.loads(os.environ.get("REQUIRED") or "[]")
        fast = sys.argv[1] == "fast"
        if os.getenv("GITHUB_STEP_SUMMARY"):
            with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
                print(f"### {sys.argv[1]} · {os.environ['GITHUB_SHA']} · attempt {os.environ['GITHUB_RUN_ATTEMPT']}", file=summary)
                print("| Job | Required | Result | Producer attempt | SHA-256 |\n|---|---|---|---|---|", file=summary)
                for name in sorted(set(statuses) | (set(required) & FAST if fast else set(required))):
                    outputs = needs.get(name, {}).get("outputs", {})
                    status = statuses.get(name, "missing")
                    if status == "skipped":
                        status += " (required input or condition failed)" if name in required else " (outside plan)"
                    print(f"| {name} | {name in required} | {status} | {outputs.get('attempt', '')} | "
                          f"{outputs.get('digest', '')} |", file=summary)
        bad = failed(required, statuses, fast)
        event = os.getenv("GITHUB_EVENT_NAME")
        raw_files = os.getenv("NEW_PHP_FILES", "" if event in {"pull_request", "merge_group"} else "[]")
        try:
            gate_new_files = json.loads(raw_files)
        except json.JSONDecodeError:
            sys.exit("Invalid or missing NEW_PHP_FILES")
        if not isinstance(gate_new_files, list) or not all(
                isinstance(p, str) and p.startswith("app/") and p.endswith(".php") and ".." not in p.split("/")
                for p in gate_new_files):
            sys.exit("Invalid NEW_PHP_FILES list")
        if event in {"pull_request", "merge_group"}:
            if os.getenv("NEW_PHP_FILES_BASE_AVAILABLE") != "true":
                sys.exit("Missing comparison base for new PHP file coverage")
            if gate_new_files and not {"coverage-shards", "coverage-merge"} <= set(required):
                sys.exit("Missing required new PHP file coverage jobs")
        if event and event != "pull_request" and required != route(event, os.getenv("SCOPE"), None, new_php_files=gate_new_files)["jobs"]:
            sys.exit("Incomplete full CI plan")
        if not fast and not bad:
            for consumer, producer in (("e2e", "build-security"), ("timings", "timings")):
                if consumer in required:
                    outputs = needs[producer].get("outputs", {})
                    attempt = outputs.get("attempt", "")
                    if (not re.fullmatch("[a-f0-9]{64}", outputs.get("digest", ""))
                            or not attempt.isdecimal() or not 1 <= int(attempt) <= int(os.environ["GITHUB_RUN_ATTEMPT"])):
                        sys.exit(f"Missing or invalid artifact evidence: {producer}")
        if bad:
            sys.exit("CI gate failed: " + ", ".join(sorted(bad)))
    else:
        sys.exit("Expected plan, fast or gate")
