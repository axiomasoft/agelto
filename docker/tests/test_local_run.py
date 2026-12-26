#!/usr/bin/env python3
"""Exercise only copied launchers in a disposable tree with simulated console commands."""
import fcntl
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest

STATE = Path("state.json")
KEY = "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"
OTHER = "aaaaaaaa-bbbb-cccc-dddd-ffffffffffff"


def guard(query, state):
    """Use the launcher's actual predicates over read-only fixture CTEs."""
    if "FROM bh_profile_bindings" in query:
        return state["acks"]
    history = state["history"]
    runs = " UNION ALL ".join(
        f"SELECT {i}, {p}, 'manual', 'manual:{key}', NULL, '{result}'"
        for i, (p, key, result) in enumerate(history)
    ) or "SELECT NULL,NULL,NULL,NULL,NULL,NULL WHERE false"
    fixtures = f"""WITH
      prc_control_scopes(scope_key,desired_mode,control_version,change_reason) AS
        (VALUES ('acquisition',?,?,?),('documents',?,2,''),('monitoring','paused',2,'')),
      prc_settings(name,payload) AS (VALUES ('auto_analysis_enabled',?)),
      prc_crawlers(id,registry_id,profile_version,is_active,listing_kind) AS
        (VALUES (1,1,1,true,'archive'),(2,2,6,true,'archive'),(3,3,4,true,'archive')),
      prc_registries(id,platform_id) AS (VALUES (1,1),(2,2),(3,3)),
      prc_platforms(id,code) AS (VALUES (1,'eis'),(2,'alpha'),(3,'beta')),
      prc_process_runs(id,profile_id,kind,trigger_key,cancel_requested_at,discovery_outcome) AS ({runs}),
      prc_crawl_runs(process_run_id,listing_kind) AS (SELECT id,'archive' FROM prc_process_runs),
      prc_process_work AS (SELECT 1 WHERE ?), bh_tasks AS (SELECT 1 WHERE false),
      prc_procurements AS (SELECT 1 WHERE false), prc_documents AS (SELECT 1 WHERE false)
    """
    sql = query.replace("SELECT FROM", "SELECT 1 FROM").replace("payload::text", "payload").replace("!~", "NOT REGEXP")
    connection = sqlite3.connect(":memory:")
    connection.create_function("regexp", 2, lambda pat, text: bool(re.search(pat, text)))
    args = [state[k] for k in ("scope", "version", "reason", "documents", "auto", "work")]
    result = connection.execute(fixtures + sql, args).fetchone()
    return result[0] if result else ""


def mock(name, args):
    state = json.loads(STATE.read_text())
    fail = os.environ.get("FAIL")
    with Path("calls").open("a") as log:
        print(name, *args, file=log)
    if name == "docker":
        assert args == ["context", "show"]
        print("default")
    elif name == "systemctl":
        assert args in (["--user", "is-active", "--quiet", "browsehub-worker.service"],
                        ["--user", "restart", "browsehub-worker.service"])
        if "restart" in args:
            state["acks"] = 7
    elif name == "local-verify":
        if fail == "verify":
            return 1
    elif args[0] == "read-sql":
        print(guard(args[1], state))
    else:
        assert name == "local-stack" and args[:4] == ["exec", "-T", "app", "php"]
        options = dict(arg.split("=", 1) for arg in args if arg.startswith("--") and "=" in arg)
        if args[4] == "scripts/ops/procurement-preflight.php":
            assert "--annual" in args and "--collection" in args and "--operator" in options
            assert ("--paused" in args) == (state["scope"] == "paused")
            if fail == "operator" or (fail == "preflight" and "--paused" not in args):
                return 1
            if fail == "raced" and "--paused" not in args:
                state.update(version=state["version"] + 1, reason="external")
        elif args[5] == "process:control":
            assert args[7] == "acquisition" and int(options["--expected"]) == state["version"]
            resume = args[6] == "resume"
            state.update(version=state["version"] + 1, scope="enabled" if resume else "paused",
                         reason=options["--reason"])
            if fail == "reply" and resume:
                STATE.write_text(json.dumps(state))
                return 1
        elif args[5] == "process:run":
            if "--preview" in args:
                print(json.dumps(dict(profile_id=int(args[6]), profile_version=int(options["--expect-profile-version"]),
                                      kind=options["--kind"], planned_windows=1, has_continuation=fail == "partial",
                                      **{"from": options["--from"], "to": options["--to"]})))
            elif fail == "allocate":
                return 1
            elif fail == "missing":
                return 0
            else:
                assert state["scope"] == "enabled"
                assert options["--user"] and int(options["--collection-version"]) == state["version"]
                state["history"].append([int(args[6]), options["--command-id"], "collecting"])
        else:
            assert args[5] in ("app:readiness", "ops:budget")
    STATE.write_text(json.dumps(state))
    return 0


def plan(profile, revision, platform, key):
    return [f"--profile={profile}", f"--platform={platform}", f"--expect-profile-version={revision}",
            "--kind=archive", "--from=2024-02-29", "--to=2024-03-31", f"--command-id={key}", "--user=12"]


FIRST = plan(2, 6, "alpha", KEY)
SECOND = plan(3, 4, "beta", OTHER)


class LocalRun(unittest.TestCase):
    def setUp(self):
        sandbox = tempfile.TemporaryDirectory()
        self.addCleanup(sandbox.cleanup)
        self.root = Path(sandbox.name)
        self.ops = self.root / "scripts/ops"
        self.ops.mkdir(parents=True)
        for instance in ("test-ag", "dev"):
            directory = self.root / "local" / instance
            directory.mkdir(parents=True)
            (directory / ".env").touch()
        for script in ("local-run", "eis-2025"):
            shutil.copy(Path(__file__).resolve().parents[2] / "scripts/ops" / script, self.ops)
        for name in ("docker", "systemctl", "local-stack", "local-verify"):
            shutil.copy(__file__, self.ops / name)
            (self.ops / name).chmod(0o700)
        self.seed()

    def seed(self, **updates):
        state = dict(scope="paused", version=8, documents="paused", auto="false", work=False,
                     acks=0, history=[], reason="initial")
        state.update(updates)
        (self.root / STATE).write_text(json.dumps(state))
        (self.root / "calls").write_text("")

    def invoke(self, *args, preset=False, ok=True, fail=""):
        script = "eis-2025" if preset else "local-run"
        result = subprocess.run([self.ops / script, *args], cwd=self.root, text=True, capture_output=True,
                                env=dict(PATH=f"{self.ops}:/usr/bin:/bin", AGELTO_INSTANCE="test-ag", FAIL=fail),
                                timeout=12)
        self.assertEqual(result.returncode == 0, ok, (result.stdout, result.stderr))
        self.calls = (self.root / "calls").read_text()
        self.state = json.loads((self.root / STATE).read_text())

    def test_pinned_check_and_rehearsal(self):
        self.invoke("--check", preset=True)
        self.assertIn("process:run 1 --kind=archive --from=2025-01-01 --to=2025-12-31", self.calls)
        self.assertNotIn("restart", self.calls)
        self.assertNotIn("process:control", self.calls)
        self.invoke("--check", "--profile=2", preset=True, ok=False)
        self.invoke("--add", "8", preset=True, ok=False)
        self.invoke("--rehearse", "8", preset=True)
        self.assertIn("restart browsehub-worker.service", self.calls)
        self.assertIn("--preset=eis-2025 --browsehub-acks=7", self.calls)
        self.assertEqual((self.state["version"], self.state["scope"], self.state["history"]), (10, "paused", []))

    def test_readiness_stays_paused_without_worker_restart(self):
        self.invoke("--check-ready", preset=True)
        self.assertIn("local-verify", self.calls)
        self.assertIn("--paused", self.calls)
        self.assertIn("--operator=eis-local@example.invalid", self.calls)
        self.assertNotIn("restart", self.calls)
        self.assertNotIn("process:control", self.calls)
        self.assertEqual(self.state["history"], [])
        self.invoke("--check-ready", *FIRST, fail="operator", ok=False)
        self.assertNotIn("process:control", self.calls)

    def test_first_and_add_another_platform(self):
        self.invoke("--start", "8", *FIRST)
        self.assertEqual(self.state["history"], [[2, KEY, "collecting"]])
        self.assertNotIn("systemctl", self.calls)
        self.seed(scope="enabled", version=9, history=self.state["history"])
        self.invoke("--check-add", *SECOND)
        self.assertEqual(len(self.state["history"]), 1)
        self.invoke("--add", "9", *SECOND)
        self.assertEqual(self.state["history"], [[2, KEY, "collecting"], [3, OTHER, "collecting"]])
        self.assertNotIn("process:control", self.calls)
        self.assertNotIn("systemctl", self.calls)
        self.assertIn("--platform=beta", self.calls)
        self.invoke("--add", "9", *SECOND, ok=False)
        self.invoke("--start", "9", *FIRST, ok=False)
        self.assertEqual(len(self.state["history"]), 2)

    def test_add_rejects_ambiguous_or_conflicting_history(self):
        for history in ([], [[3, KEY, "collecting"]], [[2, OTHER, "complete"]], [[2, KEY, "incomplete"]],
                        [[2, KEY, "complete"], [2, KEY, "collecting"]], [[2, "unknown", "collecting"]]):
            self.seed(scope="enabled", history=history)
            self.invoke("--add", "8", *SECOND, ok=False)
            self.assertNotIn("process:run", self.calls)
            self.assertNotIn("process:control", self.calls)

    def test_no_restart_or_pause_on_failed_add(self):
        for failure in ("verify", "preflight", "allocate", "missing"):
            self.seed(scope="enabled", history=[[2, KEY, "complete"]])
            self.invoke("--add", "8", *SECOND, ok=False, fail=failure)
            self.assertNotIn("process:control", self.calls)
            self.assertEqual(self.state["scope"], "enabled")
            self.assertEqual(len(self.state["history"]), 1)

    def test_stale_or_invalid_input(self):
        for args in (FIRST + ["--profile=2"], FIRST + ["--unexpected=1"], FIRST[1:], FIRST[:-1],
                     plan(2, 6, "beta", KEY), plan(2, 5, "alpha", KEY), plan(2, 6, "x'--", KEY),
                     plan(2, 6, "alpha", "bad"), [arg.replace("2024-02-29", "2024-02-30") for arg in FIRST],
                     [arg.replace("2024-02-29", "2025-02-28") for arg in FIRST]):
            self.invoke("--start", "8", *args, ok=False)
        self.invoke("--start", "7", *FIRST, ok=False)
        self.assertNotIn("process:control", self.calls)
        self.assertNotIn("process:run", self.calls)

    def test_first_run_guard(self):
        for updates in (dict(documents="enabled"), dict(auto="true"), dict(work=True),
                        dict(history=[[2, KEY, "collecting"]])):
            self.seed(**updates)
            self.invoke("--start", "8", *FIRST, ok=False)
            self.assertNotIn("process:control", self.calls)

    def test_refuse_before_resume(self):
        for failure in ("partial", "verify", "operator"):
            self.invoke("--start", "8", *FIRST, fail=failure, ok=False)
        self.invoke("--start", "8", *FIRST, "--browsehub-acks=2", ok=False)
        self.assertNotIn("process:control", self.calls)
        self.assertNotIn("systemctl", self.calls)

    def test_restore_after_failure_including_lost_resume_reply(self):
        for failure in ("reply", "preflight", "allocate", "missing"):
            self.seed()
            self.invoke("--start", "8", *FIRST, fail=failure, ok=False)
            self.assertEqual((self.state["version"], self.state["scope"]), (10, "paused"))
            self.assertEqual(self.state["history"], [])

    def test_no_pause_if_external_revision_won(self):
        self.invoke("--start", "8", *FIRST, fail="raced", ok=False)
        self.assertNotIn("process:control pause", self.calls)
        self.assertEqual(self.state["reason"], "external")
        self.assertEqual(self.state["history"], [])

    def test_local_lock(self):
        with (self.root / "local/test-ag/first-run.lock").open("a") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.invoke("--start", "8", *FIRST, ok=False)
            self.assertNotIn("local-stack", self.calls)


if __name__ == "__main__":
    program = Path(sys.argv[0]).name
    if program in ("docker", "systemctl", "local-stack", "local-verify"):
        sys.exit(mock(program, sys.argv[1:]))
    unittest.main()
