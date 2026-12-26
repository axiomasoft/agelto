"""Contract tests for the CI plan, gates, workflow permissions and suite ownership."""
from pathlib import Path
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest

import yaml

sys.path.insert(0, "docker/scripts/ci")
sys.path.insert(0, "docker/tests/process-core")
import history
import plan
import rig
import summary
import scheduler_smoke


def load(path):
    # BaseLoader keeps keys such as "on" and values such as "false" literal.
    return yaml.load(path.read_text(), Loader=yaml.BaseLoader)


workflows = {path.stem: load(path) for path in Path(".github/workflows").glob("*.yml")}
actions = {str(path.parent): load(path) for path in Path(".github/actions").glob("*/action.yml")}
jobs = workflows["ci"]["jobs"]


def needs(job):
    deps = job.get("needs", [])
    return {deps} if isinstance(deps, str) else set(deps)


def steps(job):
    for step in job["steps"]:
        yield step
        action = step.get("uses", "")
        if action.startswith("./"):
            yield from steps(actions[action[2:]]["runs"])


class WorkflowContract(unittest.TestCase):
    def test_only_manual_full_runs_are_grouped_by_candidate(self):
        concurrency = workflows["ci"]["concurrency"]
        self.assertIn("github.event_name == 'workflow_dispatch' && inputs.scope == 'full' && github.sha || 'shared'",
                      concurrency["group"])
        self.assertIn("github.event.pull_request.number || github.ref", concurrency["group"])
        self.assertEqual(concurrency["cancel-in-progress"], "${{ github.event_name == 'pull_request' }}")
        for job in ("release-samples", "coverage-shards"):
            script = "\n".join(step.get("run", "") for step in steps(jobs[job]))
            self.assertLess(script.index("release-quality-groups.py preflight"), script.index("make core-test-release-sample"))
            self.assertIn("docker/scripts/ci/summary.py", script)

    def test_junit_timings_are_summed_by_safe_path(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            (path / "serial.xml").write_text("""<testsuite>
              <testcase classname="Tests.Unit.SlowTest" time="2.25"/>
              <testcase file="/var/www/html/tests/Unit/SlowTest.php" time="3.25"/>
              <testcase classname="Tests.Unit.FastTest" time="1"/>
              <testcase classname="Tests.Unit.InvalidTest" time="nan"/>
              <testcase classname="Tests.Unit.BadTest" time="oops"/>
              <testcase file="tests/Unit/Secret;Test.php" time="20"/>
            </testsuite>""")
            text = summary.summarize(path)
            self.assertIn("Unit — 6.5 с", text)
            self.assertIn("5.5 с  tests/Unit/SlowTest.php", text)
            self.assertLess(text.index("SlowTest"), text.index("FastTest"))
            self.assertNotRegex(text, "InvalidTest|BadTest|Secret|make core-test-file")

    def test_only_numeric_timings_from_a_single_release_process_reach_the_summary(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            (path / "serial-1.xml").write_text('<testsuite><testcase classname="Tests.Unit.OneTest" time="3"/></testsuite>')
            log = path / "serial-1.txt"
            line = 'AGELTO_PHASES_NS {"laravel":[2,1250000000],"query":[2,12],"refresh":["secret",0],"begin":[1,-2]}\n'
            log.write_text("untrusted\n" + line)
            text = summary.summarize(path)
            self.assertIn("| Загрузка Laravel | 2 | 1.250 |", text)
            self.assertNotRegex(text, "untrusted|secret|query|Подготовка БД|Остальные обёртки")
            for invalid in ("AGELTO_PHASES_NS {", line * 2, "AGELTO_PHASES_NS []"):
                log.write_text(invalid)
                self.assertNotIn("Загрузка Laravel", summary.summarize(path))

    def test_supply_chain_and_permissions(self):
        for bot in (".github/dependabot.y*ml", ".github/renovate.json*", "renovate.json*"):
            self.assertFalse(list(Path(".").glob(bot)))
        self.assertTrue(Path(".github/CODEOWNERS").is_file())
        for name, workflow in workflows.items():
            self.assertNotIn("pull_request_target", workflow["on"])
            self.assertEqual("schedule" in workflow["on"], name == "ci-canary")
            self.assertEqual(workflow["permissions"], {"contents": "read"})
            for job_id, job in workflow["jobs"].items():
                self.assertGreater(int(job["timeout-minutes"]), 0)
                if (name, job_id) == ("deploy", "publish"):
                    self.assertEqual(job["permissions"], {"contents": "read", "actions": "read", "packages": "write"})
                else:
                    self.assertFalse(set(job.get("permissions", {}).values()) - {"read"})
                self.assertNotIn("continue-on-error", job)
                for step in steps(job):
                    self.assertNotIn("continue-on-error", step)
                    self.assertNotEqual(step.get("with", {}).get("verify"), "false")
                    ref = step.get("uses", "./")
                    if not ref.startswith("./"):
                        self.assertRegex(ref, r"^[\w.-]+/[\w./-]+@[0-9a-f]{40}$")
                    if ref.startswith("actions/checkout@"):
                        self.assertEqual(step["with"]["persist-credentials"], "false")
                    if ref.startswith("actions/cache/"):
                        self.assertNotIn("secrets.", str(step))
                    if ref.startswith("actions/cache/save@"):
                        self.assertIn("github.event_name == 'push'", step["if"])
                        self.assertIn("refs/heads/main", step["if"])
        sources = {step["with"]["path"] for step in actions[".github/actions/setup-vendors"]["runs"]["steps"]
                   if step.get("uses", "").startswith("actions/checkout@")}
        self.assertEqual(sources, {"local/vendors/" + key for key in rig.vendor_keys()})

    def test_deploy_promotes_only_trusted_ci_images(self):
        cd = workflows["deploy"]
        self.assertEqual(set(cd["on"]), {"workflow_dispatch", "workflow_run"})
        self.assertEqual(cd["on"]["workflow_run"], {"branches": ["main"], "types": ["completed"], "workflows": ["CI"]})
        self.assertEqual(cd["concurrency"]["cancel-in-progress"], "false")
        resolve, publish, deploy = (cd["jobs"][key] for key in ("resolve", "publish", "deploy"))
        for guard in ("github.ref == 'refs/heads/main'", "vars.PRODUCTION_AUTO_DEPLOY == 'true'",
                      "workflow_run.event == 'push'", "workflow_run.conclusion == 'success'",
                      "workflow_run.path == '.github/workflows/ci.yml'",
                      "workflow_run.head_repository.full_name == github.repository"):
            self.assertIn(guard, resolve["if"])
        self.assertNotIn("status=success", str(resolve))
        self.assertEqual(needs(publish), {"resolve"})
        self.assertEqual(needs(deploy), {"resolve", "publish"})
        self.assertEqual(deploy["environment"], "production")
        self.assertIn("StrictHostKeyChecking=yes", str(deploy))
        self.assertNotIn("actions/checkout", str(cd))
        self.assertNotIn("secrets.", str(publish))
        self.assertIn("sha256sum --strict --check", str(publish))
        self.assertIn("production-${{ github.sha }}", str(jobs["build-security"]))

    def test_deploy_resolver_uses_latest_attempt_and_matching_artifact(self):
        script = workflows["deploy"]["jobs"]["resolve"]["steps"][0]["run"]
        sha, repo = "a" * 40, "test/project"
        run = dict(id=11, run_attempt=2, head_repository={"full_name": repo}, head_branch="main",
                   head_sha=sha, event="push", path=".github/workflows/ci.yml",
                   created_at="2026-12-18T10:00:00Z", status="completed", conclusion="success")
        gate = dict(name="CI gate", head_sha=sha, conclusion="success")
        artifact = dict(name="production-" + sha, expired=False, id=22, workflow_run={"head_sha": sha},
                        digest="sha256:" + "b" * 64)
        stub = """
        gh() {
          case "$*" in
            *commits/*) echo "$AUTO_SHA" ;;
            *ci.yml/runs*) echo "$RUNS" ;;
            *runs/11/attempts/2/jobs*) echo "$JOBS" ;;
            *runs/11/artifacts*) echo "$ARTIFACTS" ;;
            *) exit 99 ;;
          esac
        }
        """
        for event in ("workflow_dispatch", "workflow_run"):
            def resolve(runs, jobs=(gate,), artifacts=(artifact,)):
                with tempfile.TemporaryDirectory() as folder:
                    output = Path(folder, "output")
                    env = dict(os.environ, GITHUB_REPOSITORY=repo, GITHUB_EVENT_NAME=event, AUTO_SHA=sha, REF="main",
                               AUTO_RUN="11", AUTO_ATTEMPT="2", GITHUB_OUTPUT=str(output),
                               RUNS=json.dumps([{"workflow_runs": runs}]), JOBS=json.dumps([{"jobs": jobs}]),
                               ARTIFACTS=json.dumps({"artifacts": artifacts}))
                    result = subprocess.run(["bash", "-euo", "pipefail", "-c", stub + script], env=env, capture_output=True)
                    return result.returncode == 0 and output.exists() and "digest=" + artifact["digest"] in output.read_text()

            self.assertTrue(resolve([run]))
            for conclusion in ("failure", "cancelled", None):
                self.assertFalse(resolve([run, dict(run, id=12, conclusion=conclusion, created_at="2026-12-18T11:00:00Z")]))
            for change in ({"head_sha": "b" * 40}, {"head_branch": "other"}, {"status": "in_progress"},
                           {"head_repository": {"full_name": "other/project"}}, {"event": "pull_request"}):
                self.assertFalse(resolve([dict(run, **change)]))
            self.assertFalse(resolve([run], jobs=[]))
            self.assertFalse(resolve([run], jobs=[dict(gate, conclusion="skipped")]))
            self.assertFalse(resolve([run], artifacts=[]))
            for change in ({"expired": True}, {"digest": None}, {"workflow_run": {"head_sha": "b" * 40}}):
                self.assertFalse(resolve([run], artifacts=[dict(artifact, **change)]))

    def test_gate_checks_every_selected_result(self):
        self.assertEqual(needs(jobs["ci-gate"]), set(jobs) - {"ci-gate"})
        self.assertEqual(needs(jobs["fast-gate"]), plan.FAST)
        for gate, mode in (("ci-gate", "gate"), ("fast-gate", "fast")):
            job = jobs[gate]
            self.assertEqual(job["if"], "always()")
            evaluator = next(s for s in job["steps"] if "plan.py " + mode in s.get("run", ""))
            self.assertIn("toJSON(needs)", evaluator["env"]["RESULTS"])
            self.assertIn("needs.changes.outputs.jobs", evaluator["env"]["REQUIRED"])
            self.assertIn("needs.changes.outputs.new_php_files", evaluator["env"]["NEW_PHP_FILES"])
            self.assertIn("needs.changes.outputs.new_php_files_base_available", evaluator["env"]["NEW_PHP_FILES_BASE_AVAILABLE"])
        for event, scope, paths in [
            ("pull_request", "", {"app/Example.php"}), ("push", "", {"docs/dev/ci.md"}),
            ("merge_group", "", {"app/Example.php"}), ("release", "", None),
            ("workflow_dispatch", "full", None), ("workflow_dispatch", "routine", None),
            ("pull_request", "", {"docker/tests/process-core/rig.py"}),
            ("pull_request", "", {"tools/agelto-supervisor/Cargo.toml"}),
            ("pull_request", "", {"tools/estimates-kit/src/main.rs"})]:
            selected = set(plan.route(event, scope, paths)["jobs"])
            self.assertLessEqual(selected, needs(jobs["ci-gate"]))
            states = {job: "success" if job in selected else "skipped" for job in needs(jobs["ci-gate"])}
            self.assertFalse(plan.failed(selected, states))
            fast = {job: states[job] for job in plan.FAST}
            self.assertFalse(plan.failed(selected, fast, fast=True))
            for job in selected - {"fast-gate"}:
                self.assertLessEqual(needs(jobs[job]), selected, (event, scope, job))
            for job in selected:
                self.assertIn(job, plan.failed(selected, {**states, job: "skipped"}))
                self.assertIn(job, plan.failed(selected, {k: v for k, v in states.items() if k != job}))
                if job in plan.FAST:
                    self.assertIn(job, plan.failed(selected, {**fast, job: "skipped"}, fast=True))
            for status in ("cancelled", "failure"):
                self.assertIn("load", plan.failed(selected, {**states, "load": status}))
        with self.assertRaises(ValueError):
            plan.failed([], {"changes": "success"})
        for name in set(jobs) - {"preflight", "changes", "fast-gate", "ci-gate"}:
            self.assertIn("changes", needs(jobs[name]))
            self.assertIn(f"contains(fromJSON(needs.changes.outputs.jobs), '{name}')", jobs[name]["if"])

    def test_graph_executes_all_planned_jobs_despite_skipped_ancestors(self):
        # Parse only the exact conjunction supported by the workflow. Implicit success()
        # also tests transitive dependencies and would skip jobs downstream of fast-gate.
        for name, job in jobs.items():
            if not needs(job) or name in {"fast-gate", "ci-gate"}:
                continue
            terms = re.split(r"\s*&&\s*", job["if"].strip())
            self.assertCountEqual(terms, ["!cancelled()", f"contains(fromJSON(needs.changes.outputs.jobs), '{name}')",
                                         *(f"needs.{dep}.result == 'success'" for dep in needs(job))], name)
        for event, scope, paths in [
            ("pull_request", "", {"docs/dev/ci.md"}), ("pull_request", "", {"app/Example.php"}),
            ("pull_request", "", {"app/Filament/Pages/Example.php"}),
            ("pull_request", "", {"database/migrations/new.php"}),
            ("pull_request", "", {"tools/estimates-kit/src/main.rs"}),
            ("pull_request", "", {".github/workflows/ci.yml"}), ("pull_request", "", None),
            ("pull_request", "", {"unknown"}), ("merge_group", "", {"README.md"}),
            ("workflow_dispatch", "routine", None), ("release", "", None),
            ("push", "", {"app/Services/Procurement/Document/ProcurementSiblingDeduplicator.php"}),
        ]:
            selected = set(plan.route(event, scope, paths)["jobs"])
            states = {}
            pending = set(jobs) - {"ci-gate"}
            while pending:
                ready = {name for name in pending if needs(jobs[name]) <= states.keys()}
                self.assertTrue(ready, pending)
                for name in ready:
                    inputs = {dep: states[dep] for dep in needs(jobs[name])}
                    if name == "fast-gate":
                        ok = not plan.failed(selected, inputs, fast=True)
                    else:
                        ok = name in selected and all(result == "success" for result in inputs.values())
                    states[name] = "success" if ok else "skipped"
                pending -= ready
            self.assertEqual({name for name, result in states.items() if result == "success"}, selected)
            self.assertFalse(plan.failed(selected, states))
        # Historical run 50285178233. A selective rerun may reuse successful inputs only.
        self.assertEqual(plan.failed(selected, {**states, "timings": "skipped", "e2e": "skipped"}), {"e2e", "timings"})
        for result in ("skipped", "cancelled", "failure", None):
            self.assertEqual(plan.failed(selected, {**states, "e2e": result}), {"e2e"})
        with self.assertRaises(ValueError):
            plan.failed(selected - {"timings"}, states)
        self.assertNotIn("unit", plan.FAST)
        self.assertNotIn("phpstan", plan.FAST)
        self.assertIn("sha256sum --strict --check", str(jobs["e2e"]))

    def test_migrations_and_sql_cannot_be_rebaselined_away(self):
        old = {"file": {"owner": "Ops", "expires": "2027-03-31", "sites": {"read": {"hash": 2}}}}
        history.check(old, {}, set())
        for removed in ({"old.php"}, {"renamed.php"}):
            with self.assertRaises(ValueError):
                history.check(old, old, removed)
        for changes in ({"hash": 3}, {"edited": 1}, {"hash": 1, "new": 1}):
            with self.assertRaises(ValueError):
                history.check(old, {"file": {**old["file"], "sites": {"read": changes}}}, set())

    def test_boundary_rejects_modified_and_duplicated_sql(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            shutil.copytree("app", root / "app")
            (root / "scripts").mkdir()
            path = "app/Services/Ops/BoundaryProbe.php"
            source = root / path
            statement = """DB::statement("SET LOCAL lock_timeout = '200ms'");"""
            original = "<?php function probe() { " + statement + " }"
            source.write_text(original)
            baseline = json.loads(history.BASELINE.read_text())
            (root / history.BASELINE).write_text(json.dumps(baseline))
            command = ["php", "scripts/check-domain-boundaries.php", folder]
            result = subprocess.run(command, capture_output=True, text=True)
            self.assertEqual(result.returncode, 1)
            match = re.search(r"BoundaryProbe\.php:1 probe:statement new SQL fragment ([a-f0-9]{64})", result.stderr)
            self.assertIsNotNone(match, result.stderr)
            baseline[path] = {"owner": "Test", "expires": "2099-12-31", "sites": {"probe:statement": {match[1]: 1}}}
            (root / history.BASELINE).write_text(json.dumps(baseline))
            subprocess.run(command, capture_output=True, check=True)
            for mutation in (statement * 2, statement.replace("200ms", "999ms"), ""):
                source.write_text(original.replace(statement, mutation))
                result = subprocess.run(command, capture_output=True, text=True)
                self.assertEqual(result.returncode, 1)
                self.assertIn("SQL baseline count changed", result.stderr)

    def test_gate_requires_artifact_evidence_and_permits_reuse_in_same_run(self):
        required = plan.route("push", "", None)["jobs"]
        inputs = {name: {"result": "success"} for name in required}
        for name in ("build-security", "timings"):
            inputs[name]["outputs"] = {"attempt": "1", "digest": "a" * 64}

        def verdict():
            env = dict(os.environ, GITHUB_EVENT_NAME="push", GITHUB_RUN_ATTEMPT="2", GITHUB_STEP_SUMMARY="",
                       REQUIRED=json.dumps(required), RESULTS=json.dumps(inputs))
            return subprocess.run([sys.executable, "-B", "docker/scripts/ci/plan.py", "gate"],
                                  env=env, capture_output=True, text=True)

        self.assertEqual(verdict().returncode, 0)
        inputs["timings"]["outputs"]["attempt"] = "3"
        self.assertIn("invalid artifact evidence: timings", verdict().stderr)
        inputs["timings"]["outputs"]["attempt"] = "2"
        inputs["build-security"]["outputs"]["digest"] = "z" * 64
        self.assertIn("invalid artifact evidence: build-security", verdict().stderr)
        del inputs["build-security"]["outputs"]["digest"]
        self.assertIn("invalid artifact evidence: build-security", verdict().stderr)

    def test_timings_consumes_exactly_this_revision_of_each_shard(self):
        sha = "a" * 40
        script = next(step["run"] for step in jobs["timings"]["steps"] if step.get("id") == "weights")
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            (root / "docker/scripts").mkdir(parents=True)
            shutil.copy("docker/scripts/pest-shard-timings.py", root / "docker/scripts")
            (root / "tests/Unit").mkdir(parents=True)
            env = dict(os.environ, GITHUB_SHA=sha, GITHUB_OUTPUT=str(root / "output"))
            for job in needs(jobs["timings"]) - {"changes"}:
                template, = [step["with"]["name"] for step in jobs[job]["steps"]
                             if step.get("uses", "").startswith("actions/upload-artifact@")
                             and step["with"]["name"].startswith(("junit-", "faults-"))]
                for shard in jobs[job].get("strategy", {}).get("matrix", {}).get("shard", [""]):
                    name = template.replace("${{ matrix.shard }}", shard).replace("${{ github.sha }}", sha)
                    report = root / "ci-artifacts/reports" / name
                    if shard:
                        report /= "suite"
                    report.mkdir(parents=True)
                    cls = job.replace("-", "") + shard + "Test"
                    (root / "tests/Unit" / (cls + ".php")).touch()
                    (report / "junit.xml").write_text(f'<testsuite><testcase classname="Tests.Unit.{cls}"/></testsuite>')

            def rebuild():
                return subprocess.run(["bash", "-ec", script], cwd=root, env=env, capture_output=True, text=True)

            result = rebuild()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertRegex((root / "output").read_text(), r"^digest=[a-f0-9]{64}$")
            reports = root / "ci-artifacts/reports"
            duplicate = reports / f"faults-2-{sha}/suite/junit-duplicate.xml"
            shutil.copy(duplicate.with_name("junit.xml"), duplicate)
            self.assertIn("more than one routine report", rebuild().stderr)
            duplicate.unlink()
            for producer in ("faults-3", "junit-shard-6"):
                current = reports / f"{producer}-{sha}"
                foreign = reports / (producer + "-" + "b" * 40)
                current.rename(foreign)
                self.assertIn(f"Missing JUnit report for {producer}", rebuild().stderr)
                foreign.rename(current)

    def test_skip_canary_runs_the_actual_gate(self):
        canary = workflows["ci-canary"]["jobs"]["check"]
        self.assertEqual(canary["if"], "always()")
        for status in ("skipped", "success", "failure"):
            env = dict(os.environ, RESULT=status, GITHUB_STEP_SUMMARY="")
            outcome = subprocess.run(["bash", "-ec", canary["steps"][-1]["run"]], env=env, capture_output=True)
            self.assertEqual(outcome.returncode == 0, status == "skipped", outcome.stderr)

    def test_admin_registration_caches_only_test_databases(self):
        smoke, = (step for step in jobs["dependencies"]["steps"]
                  if "AdminPanelRegistrationTest.php" in step.get("run", ""))
        self.assertIn("php artisan config:cache", smoke["run"])
        self.assertEqual(smoke["env"]["DB_DATABASE"], "agelto_test")
        self.assertEqual(smoke["env"]["INTEL_DB_DATABASE"], "agelto_intel_test")

    def test_scans_isolate_databases_and_collect_every_status(self):
        script = Path("docker/scripts/ci-images-check.sh").resolve()
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            smoke = root / "docker/scripts/ci/scheduler_smoke.py"
            smoke.parent.mkdir(parents=True)
            smoke.write_text('import os\nraise SystemExit(int(os.getenv("FAIL") == "smoke"))')
            binary = root / "trivy"
            binary.write_text("""#!/bin/bash
set -eu
if [[ $2 == --download-db-only ]]; then
    echo "download-db" >> downloads
    mkdir -p "$TRIVY_CACHE_DIR/db"
    date -u -d "${DB_UPDATED_AT:-now}" '+{"UpdatedAt":"%FT%TZ"}' > "$TRIVY_CACHE_DIR/db/metadata.json"
    exit 0
fi
if [[ $2 == --download-java-db-only ]]; then
    echo "download-java-db" >> downloads
    mkdir -p "$TRIVY_CACHE_DIR/java-db"
    date -u -d "${JAVA_DB_UPDATED_AT:-now}" '+{"UpdatedAt":"%FT%TZ"}' > "$TRIVY_CACHE_DIR/java-db/metadata.json"
    exit 0
fi
test -s "$TRIVY_CACHE_DIR/db/metadata.json"
test -s "$TRIVY_CACHE_DIR/java-db/metadata.json"
[[ $2 == --skip-db-update && $3 == --skip-java-db-update ]]
echo "$TRIVY_CACHE_DIR ${!#}" >> scans
[[ ${!#} != "$FAIL" ]]
""")
            binary.chmod(0o755)
            for failure in ("", "agelto/app:test", "agelto/worker-prepare:test", "smoke"):
                env = dict(os.environ, RUNNER_TEMP=folder, TRIVY_CACHE_DIR=str(root / "cache"),
                           REDIS_IMAGE="redis", SILO_IMAGE="silo", IMAGE_TAG="test", FAIL=failure)
                result = subprocess.run(["bash", str(script)], cwd=root, env=env, capture_output=True)
                self.assertEqual(result.returncode, int(bool(failure)), result.stderr)
                self.assertEqual((root / "downloads").read_text().splitlines(), ["download-db", "download-java-db"])
                lines = (root / "scans").read_text().splitlines()
                self.assertEqual(len({line.split()[0] for line in lines}), 2)
                self.assertCountEqual([line.split()[1] for line in lines], [
                    "agelto/app:test", "agelto/doctor:test", "agelto/worker-prepare:test",
                    "agelto/postgres:test", "redis", "silo"])
                (root / "downloads").unlink()
                (root / "scans").unlink()
            # Reject stale Java DB metadata before launching parallel queues.
            stale = dict(os.environ, RUNNER_TEMP=folder, TRIVY_CACHE_DIR=str(root / "cache"),
                         REDIS_IMAGE="redis", SILO_IMAGE="silo", IMAGE_TAG="test", FAIL="",
                         JAVA_DB_UPDATED_AT="8 days ago")
            result = subprocess.run(["bash", str(script)], cwd=root, env=stale, capture_output=True, text=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("Invalid Trivy Java DB age", result.stderr)
            self.assertFalse((root / "scans").exists())

    def test_e2e_rejects_bad_archive_and_foreign_revision(self):
        verify, = [step["run"] for step in jobs["e2e"]["steps"] if "docker load" in step.get("run", "")]
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            (root / "production").mkdir()
            archive = root / "production/images.tar.zst"
            archive.write_bytes(b"fixture")
            digest = hashlib.sha256(archive.read_bytes()).hexdigest()
            for tool, body in {"zstd": 'cat "$2"', "docker": """
if [[ $1 == load ]]; then
    cat >/dev/null
else
    echo "${!#}" >> "$RUNNER_TEMP/inspected"
    echo "$REVISION"
fi
"""}.items():
                executable = root / tool
                executable.write_text("#!/bin/bash\n" + body)
                executable.chmod(0o755)
            sha = "a" * 40
            for value, revision, count in (("0" * 64, sha, 0), (digest, "b" * 40, 1), (digest, sha, 4)):
                inspected = root / "inspected"
                inspected.write_text("")
                env = dict(os.environ, PATH=folder + os.pathsep + os.environ["PATH"], RUNNER_TEMP=folder,
                           GITHUB_SHA=sha, IMAGE_TAG="ci-" + sha, DIGEST=value, REVISION=revision)
                result = subprocess.run(["bash", "-eo", "pipefail", "-c", verify], env=env, capture_output=True)
                self.assertEqual(result.returncode == 0, count == 4, result.stderr)
                self.assertEqual(len(inspected.read_text().splitlines()), count)

    def test_critical_routes_and_scheduler(self):
        def selected(path):
            return set(plan.route("pull_request", "", {path})["jobs"])

        for path in ("app/Services/Procurement/Network/ProxyPool.php", "app/Support/Telemetry/DailyLogFallback.php",
                     "config/logging.php", "app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php",
                     "tests/Integration/Procurement/Concurrency/DocumentFeederConcurrencyTest.php"):
            self.assertTrue({"unit", "tests", "faults", "timings", "manifest", "quality"} <= selected(path), path)
        for path in ("docker/php/Dockerfile", "docker/php/install-prepare-tools.sh"):
            self.assertIn("build-security", selected(path))
            self.assertNotIn("e2e", selected(path))
        for path in ("docker-compose.prod.yml", "docker/php/entrypoint.d/10-secrets.sh", "docker/scheduler/config"):
            self.assertTrue({"build-security", "e2e"} <= selected(path))
        self.assertTrue({"rust", "rust-supply-chain"} <= selected("tools/agelto-supervisor/src/main.rs"))
        self.assertEqual(selected("unknown.xyz"), set(plan.route("push", "", None)["jobs"]))
        check, = [step for step in jobs["build-security"]["steps"] if "ci-images-check.sh" in step.get("run", "")]
        self.assertNotIn("if", check)
        script = Path("docker/scripts/ci-images-check.sh").read_text()
        self.assertEqual(script.count("scheduler_smoke.py"), 1)
        self.assertIn('wait "$pid" || failed=1', script)
        service = dict(image="agelto/app:ci-test", working_dir="/app", user="48:49", read_only=True,
                       cap_drop=["ALL"], security_opt=["no-new-privileges:true"], tmpfs=["/app/bootstrap/cache:rw"])
        args = scheduler_smoke.command(service, "ci-test")
        for value in ("48:49", "--read-only", "--cap-drop", "ALL", "--security-opt", "no-new-privileges:true",
                      "--network", "none", "--tmpfs", "/app/bootstrap/cache:rw", service["image"]):
            self.assertIn(value, args)
        with self.assertRaises(ValueError):
            scheduler_smoke.command(service, "ci-other")
        verify, = [step["run"] for step in jobs["e2e"]["steps"] if "docker load" in step.get("run", "")]
        self.assertIn("sha256sum --strict --check", verify)
        self.assertIn("app doctor worker-prepare postgres", verify)
        self.assertIn('[[ $revision == "$GITHUB_SHA" ]]', verify)

    def test_paths_and_modes(self):
        self.assertTrue({"release", "push", "pull_request", "merge_group", "workflow_dispatch"} <= workflows["ci"]["on"].keys())
        docs = plan.route("pull_request", "", {"docs/dev/ci.md"})
        self.assertTrue(docs["build_docs"])
        self.assertIn("docs", docs["jobs"])
        self.assertFalse(set(docs["jobs"]) & {"build-security", "e2e", "tests", "quality", "kit-build"})
        for path in ("tools/estimates-kit/src/main.rs", "app/Services/Procurement/Prepare/A.php",
                     "app/Services/Procurement/Extraction/Verification/B.php"):
            result = plan.route("pull_request", "", {path})
            self.assertEqual(result["crates"], ["estimates-kit"])
            self.assertTrue({"kit-build", "kit-contract", "rust", "rust-supply-chain"} <= set(result["jobs"]))
        full = plan.route("workflow_dispatch", "routine", None)
        for event, paths in (("push", {"docs/dev/ci.md"}), ("merge_group", {"README.md"}),
                             ("pull_request", {"tools/paddle-ocr/main.py", "docs/dev/ci.md"}),
                             ("pull_request", None), ("pull_request", {".github/workflows/ci.yml"})):
            self.assertEqual(plan.route(event, "", paths), full)
        for path, required in {"app/Guards/A.php": "e2e", "resources/views/a.blade.php": "e2e",
                               ".squawk.toml": "schema", "pint.json": "lint", "pnpm-lock.yaml": "tests",
                               "scripts/documentation/check.sh": "lint",
                               "database/migrations/new.php": "schema", "docker/scripts/merge-coverage-shards.py": "coverage-merge"}.items():
            self.assertIn(required, plan.route("pull_request", "", {path})["jobs"])
        for path in ("check.sh", "scripts/ops/a.sh", "docker/host/backup/check.sh", "scripts/documentation/check.sh"):
            selected = set(plan.route("pull_request", "", {path})["jobs"])
            self.assertTrue({"dependencies", "lint"} <= selected)
            self.assertFalse(selected & {"tests", "quality", "e2e", "rust", "kit-build"})
        doc_shell = plan.route("pull_request", "", {"scripts/documentation/check.sh"})
        self.assertTrue({"dependencies", "lint", "docs"} <= set(doc_shell["jobs"]))
        self.assertFalse(set(doc_shell["jobs"]) & {"tests", "quality", "e2e", "rust", "kit-build"})
        for event, scope in (("release", ""), ("workflow_dispatch", "full"), ("workflow_dispatch", "routine")):
            selected = set(plan.route(event, scope, None)["jobs"])
            self.assertTrue({"quality", "schema", "manifest", "dependencies", "faults", "e2e"} <= selected)
            self.assertEqual(selected & plan.RELEASE, set() if scope == "routine" else plan.RELEASE)
            self.assertEqual("tests" in selected, scope == "routine")
        self.assertEqual(set(plan.route("release", "", None)["crates"]), {p.parent.name for p in Path("tools").glob("*/Cargo.toml")})

    def test_faults_and_static_checks_have_one_owner(self):
        files = set()
        for item in map(Path, rig.SUITE_PATHS["faults"]):
            files.update(item.rglob("*Test.php") if item.is_dir() else [item])
        marked = {p for folder in ("Unit", "Feature", "Integration") for p in Path("tests", folder).rglob("*Test.php")
                  if re.search(r"pest\(\)->group\([^;]*'faults'", p.read_text())}
        self.assertEqual(files, marked)
        self.assertEqual(len(files), 23)
        commands = [s.get("run", "") for job in jobs.values() for s in steps(job)]
        for token in ("pint --test", "make ci-phpstan", "DocsIntegrityTest.php", "make core-manifest-check",
                      "make ci-kit-contract", "composer audit --locked", "check-domain-boundaries.php",
                      "bash docker/scripts/shellcheck-all.sh"):
            self.assertEqual(sum(token in cmd for cmd in commands), 1, token)
        shellcheck_script = Path("docker/scripts/shellcheck-all.sh").read_text()
        self.assertIn("git ls-files -z -- '*.sh'", shellcheck_script)
        self.assertIn('shellcheck -S warning -- "${files[@]}"', shellcheck_script)

    def test_shellcheck_all_checks_nested_paths_with_spaces_and_requires_tool(self):
        script = Path("docker/scripts/shellcheck-all.sh").resolve()
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            subprocess.run(["git", "init", "-q"], cwd=root, check=True)
            nested = root / "nested dir"
            nested.mkdir()
            target = nested / "check script.sh"
            target.write_text("#!/usr/bin/env bash\nset -euo pipefail\nreadonly val=\"$(echo hi)\"\necho \"$val\"\n")
            subprocess.run(["git", "add", "--", "nested dir/check script.sh"], cwd=root, check=True)

            bad = subprocess.run(["bash", str(script)], cwd=root, capture_output=True, text=True)
            self.assertNotEqual(bad.returncode, 0)
            self.assertIn("SC2155", bad.stdout + bad.stderr)

            target.write_text("#!/usr/bin/env bash\nset -euo pipefail\nval=\"$(echo hi)\"\nreadonly val\necho \"$val\"\n")
            good = subprocess.run(["bash", str(script)], cwd=root, capture_output=True, text=True)
            self.assertEqual(good.returncode, 0, good.stderr)

            missing = subprocess.run(
                [shutil.which("bash"), str(script)],
                cwd=root,
                env={"PATH": "/nonexistent"},
                capture_output=True,
                text=True,
            )
            fake = root / "git"
            fake.write_text("#!/bin/sh\nprintf 'nested dir/check script.sh\\0'\nexit 42\n")
            fake.chmod(0o755)
            failed = subprocess.run(["bash", str(script)], cwd=root, capture_output=True, text=True,
                                    env={**os.environ, "PATH": folder + ":" + os.environ["PATH"]})
            self.assertNotEqual(failed.returncode, 0)
            self.assertIn("Failed to list", failed.stderr)
            self.assertEqual(missing.returncode, 127)
            self.assertIn("shellcheck is required", missing.stderr)
        # Acceptance includes vendor/axiomasoft/... files from composer install.
        self.assertIn("dependencies", needs(jobs["manifest"]))
        self.assertIn("./.github/actions/restore-runtime", str(jobs["manifest"]))
        self.assertIn("--verify-routine", str(jobs["timings"]))
        self.assertIn("make core-test-install", str(jobs["quality"]))
        self.assertNotIn("make core-quality", str(jobs))
        self.assertIn("AGELTO_DOC_KIT_BINARY", Path("docker/compose.core-test.yml").read_text())
        self.assertIn("../resources:/var/www/html/resources:ro", Path("docker/compose.core-test.yml").read_text())
        for name in ("unit", "tests", "faults", "quality", "release-samples", "coverage-shards", "load"):
            self.assertTrue(any("make core-test-up" in s.get("run", "") for s in steps(jobs[name])))
            self.assertTrue(any(s.get("if") == "failure()" and "collect-diagnostics" in s.get("uses", "")
                                for s in jobs[name]["steps"]), name)
        self.assertNotIn("github.sha", str([s["with"]["key"] for s in steps(jobs["phpstan"])
                                            if "key" in s.get("with", {})]))

    def test_tools_and_cache_ownership(self):
        for name, commands in {
            "rust": ["cargo fmt --check", "cargo clippy --locked", "-D warnings", "cargo test --locked"],
            "rust-supply-chain": ["cargo-deny-tools.sh"],
            "schema": ["squawk-migrations.sh", "sha256sum --check"],
            "kit-build": ["cargo build --release --locked", "sha256sum"],
        }.items():
            script = "\n".join(step.get("run", "") for step in steps(jobs[name]))
            for command in commands:
                self.assertIn(command, script)
        self.assertIn("needs.changes.outputs.migrations", str(jobs["schema"]))
        self.assertIn("needs.changes.outputs.crates", str(jobs["rust"]["strategy"]))
        for name, key in (("dependencies", "composer-"), ("phpstan", "phpstan-"), ("rust", "cargo-src-"),
                          ("build-security", "trivy-db-"), ("e2e", "playwright-")):
            caches = [s for s in steps(jobs[name]) if s.get("uses", "").startswith("actions/cache/")]
            restore, = [s for s in caches if "/restore@" in s["uses"] and s["with"]["key"].startswith(key)]
            primary = "steps." + restore["id"] + ".outputs.cache-primary-key"
            save, = [s for s in caches if "/save@" in s["uses"] and s["with"]["path"] == restore["with"]["path"]]
            self.assertIn(primary, save["with"]["key"])
            self.assertNotIn("github.sha", restore["with"]["key"])
            self.assertNotIn("target/", restore["with"]["path"])
            if name != "e2e":
                self.assertTrue(restore["with"]["restore-keys"])
        for job, suite in (("tests", "shard"), ("faults", "faults")):
            total = rig.SHARDED_SUITES[suite]["total"]
            self.assertEqual(list(map(int, jobs[job]["strategy"]["matrix"]["shard"])), list(range(1, total + 1)))

            selectors = [step["env"]["SHARD"] for step in jobs[job]["steps"] if "SHARD" in step.get("env", {})]
            self.assertEqual(selectors, ["${{ matrix.shard }}/" + str(total)])

    def test_build_uses_its_own_inputs_and_e2e_needs_both_producers(self):
        self.assertEqual(needs(jobs["build-security"]), {"changes", "preflight"})
        self.assertNotIn("needs.dependencies", jobs["build-security"]["if"])
        self.assertEqual(needs(jobs["e2e"]), {"changes", "dependencies", "build-security"})
        for producer in ("dependencies", "build-security"):
            self.assertIn(f"needs.{producer}.result == 'success'", jobs["e2e"]["if"])

    def test_memory_database_only_for_disposable_matrix_jobs(self):
        enabled = {job for job, spec in jobs.items() if spec.get("env", {}).get("CORE_TEST_PG_TMPFS") == "1"}
        self.assertEqual(enabled, {"tests", "release-samples", "coverage-shards"})

    def test_evidence_and_manual_checks(self):
        samples = set(jobs["release-samples"]["strategy"]["matrix"]["sample"])
        self.assertEqual(samples, {group for group in rig.RELEASE_SAMPLE_GROUPS if not group.startswith("coverage")})
        self.assertEqual(len(samples), 9)
        self.assertFalse(any("core-test-" in step.get("run", "") for step in steps(jobs["coverage-merge"])))
        self.assertIn("check-coverage-floor.py", str(jobs["coverage-merge"]))
        self.assertIn("check-new-file-coverage.py", str(jobs["coverage-merge"]))
        self.assertIn("--require-coverage-shards", str(jobs["release-quality"]))
        new_php_pr = plan.route("pull_request", "", {"app/NewService.php"}, new_php_files=["app/NewService.php"])
        self.assertTrue({"coverage-shards", "coverage-merge"} <= set(new_php_pr["jobs"]))
        self.assertFalse(new_php_pr["compare"])
        new_php_mg = plan.route("merge_group", "", {"app/NewService.php"}, new_php_files=["app/NewService.php"])
        self.assertTrue({"coverage-shards", "coverage-merge"} <= set(new_php_mg["jobs"]))
        md_only = plan.route("pull_request", "", {"docs/dev/ci.md"}, new_php_files=[])
        self.assertFalse({"coverage-shards", "coverage-merge"} & set(md_only["jobs"]))
        deep = workflows["deep-checks"]
        self.assertEqual(set(deep["on"]), {"workflow_dispatch"})
        self.assertIn("inputs.check", deep["concurrency"]["group"])
        mutation = deep["jobs"]["mutation"]
        self.assertEqual(set(mutation["strategy"]["matrix"]["profile"]),
                         set(json.loads(Path("tests/mutation-profiles.json").read_text())["profiles"]))
        self.assertNotIn("--parallel", str(mutation))
        self.assertNotIn("--parallel", Path("docker/scripts/mutation-run.py").read_text().split("def mutate_command")[1].split("def ")[0])
        self.assertIn("flaky-report.py collect", str(deep))
        self.assertIn("cargo-deny-tools.sh advisories", str(deep))
        tia = workflows["tia-baseline"]["jobs"]["baseline"]
        self.assertIn("make core-test-tia", str(tia))
        self.assertGreater(int(tia["timeout-minutes"]) * 60, rig.SUITE_BUDGET_SECONDS["tia"] + 600)
        for name in ("release-samples", "coverage-shards"):
            self.assertGreater(int(jobs[name]["timeout-minutes"]) * 60, rig.SUITE_BUDGET_SECONDS["regression"] + 600)
        e2e = Path("docker/tests/clean-install-e2e.sh").read_text()
        self.assertIn('E2E_AUTH_FILE="$candidate/.e2e-auth/', e2e)
        self.assertNotIn('E2E_AUTH_FILE="$output_dir/', e2e)
        self.assertIn("prod:storage:init", e2e)

    def test_junit_summary_uses_repository_paths_only(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            (path / "junit.xml").write_text('''<testsuite>
              <testcase file="/var/www/html/tests/Feature/GoodTest.php::name" name="check"><error type="DomainException">secret</error></testcase>
              <testcase classname="P.Tests.Unit.OtherTest"><failure/></testcase>
              <testcase file="tests/Feature/Unsafe;rmTest.php"><failure/></testcase>
              <testcase file="tests/Unit/PassedTest.php"/></testsuite>''')
            text = summary.summarize(path)
            self.assertIn("make core-test-file TEST_FILE=tests/Feature/GoodTest.php", text)
            self.assertIn("make core-test-file TEST_FILE=tests/Unit/OtherTest.php", text)
            self.assertIn("check (DomainException)", text)
            self.assertNotIn("secret", text)
            self.assertNotIn("Unsafe", text)
            self.assertNotIn("Passed", text)


if __name__ == "__main__":
    unittest.main()
