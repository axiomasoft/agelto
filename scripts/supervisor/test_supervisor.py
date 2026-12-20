#!/usr/bin/env python3
"""Contract, negative, concurrency, and migration tests for scripts/supervisor/."""

from __future__ import annotations

import concurrent.futures
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

SUPERVISOR_DIR = Path(__file__).resolve().parent
REPO_ROOT = SUPERVISOR_DIR.parents[1]
PROGRESS_PY = SUPERVISOR_DIR / "progress.py"
RUN_SLICE_SH = SUPERVISOR_DIR / "run-slice.sh"
RIG_GATE_SH = SUPERVISOR_DIR / "rig-gate.sh"
RUN_REVIEW_SH = SUPERVISOR_DIR / "run-review.sh"
CODEX_STAGE2_SH = SUPERVISOR_DIR / "codex-stage2.sh"
MERGE_SLICE_SH = SUPERVISOR_DIR / "merge-slice.sh"


def _git(cwd: Path, *args: str) -> str:
    res = subprocess.run(
        ["git", "-C", str(cwd), *args],
        check=True,
        capture_output=True,
        text=True,
    )
    return res.stdout.strip()


def _init_repo(path: Path) -> str:
    path.mkdir(parents=True, exist_ok=True)
    _git(path, "init", "-b", "main")
    _git(path, "config", "user.email", "test@agelto.local")
    _git(path, "config", "user.name", "Agelto Test")
    (path / "README.md").write_text("root\n", encoding="utf-8")
    (path / "AGENTS.md").write_text("# agents\n", encoding="utf-8")
    _git(path, "add", ".")
    _git(path, "commit", "-m", "initial")
    return _git(path, "rev-parse", "HEAD")


def _write_json(path: Path, data: object) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def _make_task(
    tid: str,
    *,
    wave: int = 1,
    after: list[str] | None = None,
    integration_after: list[str] | None = None,
    write_set: list[str] | None = None,
    new_test_files: list[str] | None = None,
    gate_commands: list[str] | None = None,
    touches_migrations: bool = False,
    requires_rig: bool = False,
    review_gate: str = "auto_gate",
    inv_status: str = "GREEN",
) -> tuple[dict[str, object], dict[str, object]]:
    ws = write_set or [f"src/{tid}.txt", f"tests/{tid}_test.txt"]
    nt = new_test_files if new_test_files is not None else [f"tests/{tid}_test.txt"]
    gc = gate_commands or [f"test -f tests/{tid}_test.txt"]
    reviewer = (
        {"mode": "rig-gate", "family": "supervisor", "model": "rig-gate"}
        if review_gate == "auto_gate"
        else {"mode": review_gate, "family": "codex", "model": "gpt-6.3-astra"}
    )
    task: dict[str, object] = {
        "id": tid,
        "wave": wave,
        "phase": "01",
        "title": f"Task {tid}",
        "file": f"cards/{tid}.md",
        "after": after or [],
        "integrationAfter": integration_after or [],
        "executor": {"model": "gemini-4-neon-high", "family": "gemini"},
        "review_gate": review_gate,
        "touches_migrations": touches_migrations,
        "requires_rig": requires_rig,
        "writeSet": ws,
        "new_test_files": nt,
        "existing_regression_files": [],
        "gate_commands": gc,
        "phase_file": "EXECUTION.md",
        "materials": ["EXECUTION.md"],
        "card_contract": {
            "self_contained": True,
            "mechanical_scope": True,
            "max_fix_rounds": 2,
            "semantic_blocked_terminal": True,
            "review_same_candidate_sha": True,
            "review_findings_must_reference_acceptance_item": True,
            "r2_new_requirements_forbidden": True,
        },
        "forbiddenSet": [".env", "vendor/**", "resources/proxies/list.json", "*.pem", "*.crx"],
        "reviewer": reviewer,
        "impact_inventory_required": False,
        "preflight_required": True,
        "context_inventory": f"context-inventory/{tid}.json",
        "context_scout_required": True,
    }
    inv: dict[str, object] = {
        "id": tid,
        "status": inv_status,
        "open_questions": ["need fixture"] if inv_status != "GREEN" else [],
    }
    return task, inv


class SupervisorContractTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp(prefix="agelto-sup-test-"))
        self.repo = self.tmp / "repo"
        self.state = self.tmp / "state"
        self.state.mkdir(parents=True, exist_ok=True)
        self.base_sha = _init_repo(self.repo)
        self.plan_dir = self.repo / "backlog/plans/procurement-intelligence"
        (self.plan_dir / "cards").mkdir(parents=True, exist_ok=True)
        (self.plan_dir / "context-inventory").mkdir(parents=True, exist_ok=True)
        (self.plan_dir / "specs").mkdir(parents=True, exist_ok=True)
        (self.plan_dir / "EXECUTION.md").write_text("# exec\n", encoding="utf-8")
        (self.plan_dir / "specs/14-invariants-and-non-regression.md").write_text("# s14\n", encoding="utf-8")
        self.integration = self.state / "integration"
        _git(self.repo, "worktree", "add", "-b", "pi/integration", str(self.integration), self.base_sha)

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp, ignore_errors=True)

    def _env(self, **extra: str) -> dict[str, str]:
        env = os.environ.copy()
        env.update(
            {
                "SUPERVISOR_STATE_DIR": str(self.state),
                "SUPERVISOR_REPO_ROOT": str(self.repo),
                "AGELTO_MAIN_CHECKOUT": str(self.repo),
                "SUPERVISOR_PLAN_DIR": str(self.plan_dir),
            }
        )
        env.update(extra)
        return env

    def _write_plan(
        self,
        items: list[tuple[dict[str, object], dict[str, object]]],
        *,
        allow_execution: bool = True,
        audit_marker: str = "GREEN",
    ) -> None:
        tasks = [t for t, _ in items]
        _write_json(self.plan_dir / "tasks.json", tasks)
        for task, inv in items:
            tid = str(task["id"])
            card_meta = {
                k: task[k]
                for k in (
                    "id",
                    "after",
                    "integrationAfter",
                    "writeSet",
                    "new_test_files",
                    "gate_commands",
                    "context_inventory",
                )
            }
            (self.plan_dir / "cards" / f"{tid}.md").write_text(
                f"# {tid}\n<!-- CARD-META\n{json.dumps(card_meta)}\nCARD-META -->\n",
                encoding="utf-8",
            )
            _write_json(self.plan_dir / "context-inventory" / f"{tid}.json", inv)
        _write_json(
            self.plan_dir / "PLAN_STATE.json",
            {
                "plan": "procurement-intelligence",
                "status": "GREEN" if allow_execution else "PLAN_GAP",
                "allow_execution": allow_execution,
                "audit_report": "NEON-PLAN-AUDIT.md",
                "required_green_marker": "PLAN_AUDIT=GREEN",
            },
        )
        (self.plan_dir / "NEON-PLAN-AUDIT.md").write_text(
            f"# Audit\n\nPLAN_AUDIT={audit_marker}\n",
            encoding="utf-8",
        )
        _git(self.repo, "add", "backlog")
        _git(self.repo, "commit", "-m", "add plan")
        _git(self.integration, "merge", "--ff-only", "main")

    def _run_py(self, *args: str, **env_extra: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, str(PROGRESS_PY), *args],
            cwd=str(self.repo),
            env=self._env(**env_extra),
            capture_output=True,
            text=True,
        )

    def _run_sh(self, script: Path, *args: str, **env_extra: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["bash", str(script), *args],
            cwd=str(self.repo),
            env=self._env(**env_extra),
            capture_output=True,
            text=True,
        )

    def _create_path_without(self, excluded_bin: str) -> str:
        fake_bin = self.tmp / f"bin-no-{excluded_bin}"
        fake_bin.mkdir(parents=True, exist_ok=True)
        for directory in os.environ.get("PATH", "").split(":"):
            d = Path(directory)
            if not d.is_dir():
                continue
            for entry in d.iterdir():
                if entry.name == excluded_bin:
                    continue
                target = fake_bin / entry.name
                if not target.exists():
                    try:
                        target.symlink_to(entry)
                    except OSError:
                        pass
        return str(fake_bin)

    def test_progress_refuses_state_inside_git_repo(self) -> None:
        self._write_plan([_make_task("T1")])
        res = subprocess.run(
            [sys.executable, str(PROGRESS_PY), "init"],
            cwd=str(self.repo),
            env=self._env(SUPERVISOR_STATE_DIR=str(self.repo / "bad-state")),
            capture_output=True,
            text=True,
        )
        self.assertNotEqual(res.returncode, 0)
        self.assertIn("outside git repo", res.stderr)

    def test_plan_state_blocks_next_and_run_slice_without_worktree(self) -> None:
        self._write_plan([_make_task("T1")], allow_execution=False, audit_marker="PLAN_GAP")
        nxt = self._run_py("next", "--strict")
        self.assertEqual(nxt.returncode, 2)
        self.assertIn("ALLOW_EXECUTION=false", nxt.stdout)

        run = self._run_sh(
            RUN_SLICE_SH,
            "--slice", "T1",
            "--slot", "a",
            "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
            "--executor", "gemini-4-neon-high",
        )
        self.assertNotEqual(run.returncode, 0)
        self.assertIn("STATUS=PLAN_GAP", run.stdout)
        self.assertFalse((self.state / "worktrees/a").exists())

        # Also block when allow_execution=true but PLAN_AUDIT marker is not GREEN.
        self._write_plan([_make_task("T1")], allow_execution=True, audit_marker="PLAN_GAP")
        clm = self._run_py(
            "claim", "T1", "--slot", "a", "--branch", "pi/T1", "--worktree", str(self.state / "worktrees/a")
        )
        self.assertEqual(clm.returncode, 2)
        self.assertIn("PLAN_AUDIT=PLAN_GAP", clm.stderr)

    def test_plan_gap_inventory_and_descendant_parked_without_worker(self) -> None:
        self._write_plan(
            [
                _make_task("G1", wave=1, inv_status="PLAN_GAP"),
                _make_task("G2", wave=2, after=["G1"], inv_status="GREEN"),
                _make_task("OK1", wave=1, inv_status="GREEN"),
            ]
        )
        nxt = self._run_py("next", "--verbose")
        self.assertEqual(nxt.returncode, 0)
        self.assertIn("PARKED_PLAN_GAP=2", nxt.stdout)
        self.assertIn("--slice OK1", nxt.stdout)
        self.assertNotIn("--slice G1", nxt.stdout)
        self.assertNotIn("--slice G2", nxt.stdout)

        marker = self.tmp / "worker-called"
        for tid in ("G1", "G2"):
            res = self._run_sh(
                RUN_SLICE_SH,
                "--slice", tid,
                "--slot", "a",
                "--card", f"backlog/plans/procurement-intelligence/cards/{tid}.md",
                "--executor", "gemini-4-neon-high",
                SUPERVISOR_WORKER_CMD=f"touch {marker}; echo STATUS=OK",
            )
            self.assertEqual(res.returncode, 2)
            self.assertIn("STATUS=PLAN_GAP", res.stdout)
        self.assertFalse(marker.exists())
        self.assertFalse((self.state / "worktrees/a").exists())

    def test_semantic_status_overrides_exit_code_zero_and_no_r2_for_gap_or_env(self) -> None:
        self._write_plan([_make_task("T1")])
        counter_file = self.tmp / "calls.txt"
        cases = [
            ("STATUS=BLOCKED", "BLOCKED", "IMPLEMENTATION"),
            ("STATUS=PLAN_GAP", "PLAN_GAP", "SPEC_OR_PLAN_GAP"),
            ("STATUS=ENVIRONMENT", "ENVIRONMENT", "ENVIRONMENT"),
            ("no status line at all", "BLOCKED", "IMPLEMENTATION"),
        ]
        for out_line, expected_status, expected_rca in cases:
            counter_file.write_text("", encoding="utf-8")
            # Remove slot worktree between cases so each starts fresh.
            wt = self.state / "worktrees/a"
            if wt.exists():
                _git(self.repo, "worktree", "remove", "--force", str(wt))
                _git(self.repo, "branch", "-D", "pi/T1")
            res = self._run_sh(
                RUN_SLICE_SH,
                "--slice", "T1",
                "--slot", "a",
                "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
                "--executor", "gemini-4-neon-high",
                SUPERVISOR_WORKER_CMD=f"echo r$SUPERVISOR_ROUND >> {counter_file}; echo '{out_line}'; exit 0",
            )
            self.assertNotEqual(res.returncode, 0, msg=f"case={out_line}")
            self.assertIn(f"STATUS={expected_status}", res.stdout, msg=f"case={out_line}: {res.stdout}")
            self.assertEqual(counter_file.read_text().splitlines(), ["r1"], msg="must not run R2")
            rca = json.loads((self.state / "receipts/T1-rca.json").read_text())
            self.assertEqual(rca["rca_class"], expected_rca)
            self.assertEqual(rca["process_exit_code"], 0)

    def test_ok_without_new_commit_rejected(self) -> None:
        self._write_plan([_make_task("T1")])
        res = self._run_sh(
            RUN_SLICE_SH,
            "--slice", "T1",
            "--slot", "a",
            "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
            "--executor", "gemini-4-neon-high",
            SUPERVISOR_WORKER_CMD="echo STATUS=OK; exit 0",
        )
        self.assertNotEqual(res.returncode, 0)
        self.assertIn("STATUS=BLOCKED", res.stdout)
        prog = json.loads((self.state / "progress.json").read_text())
        self.assertEqual(prog["tasks"]["T1"]["status"], "BLOCKED")

    def test_writeset_and_forbidden_set_rejected(self) -> None:
        self._write_plan([_make_task("T1")])
        for bad_file in ("outside.txt", ".env", "vendor/pkg/bad.php"):
            wt = self.state / "worktrees/a"
            if wt.exists():
                _git(self.repo, "worktree", "remove", "--force", str(wt))
                _git(self.repo, "branch", "-D", "pi/T1")
            cmd = (
                f"mkdir -p $(dirname '{bad_file}') && echo bad > '{bad_file}' "
                "&& git add -f . && git commit -m bad && echo STATUS=OK"
            )
            res = self._run_sh(
                RUN_SLICE_SH,
                "--slice", "T1",
                "--slot", "a",
                "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
                "--executor", "gemini-4-neon-high",
                SUPERVISOR_WORKER_CMD=cmd,
            )
            self.assertNotEqual(res.returncode, 0, msg=bad_file)
            self.assertIn("STATUS=BLOCKED", res.stdout, msg=bad_file)

    def test_missing_new_test_file_returns_waiting_for_card(self) -> None:
        self._write_plan([_make_task("T1", gate_commands=["echo SHOULD_NOT_RUN; exit 9"])])
        wt = self.state / "worktrees/a"
        _git(self.repo, "worktree", "add", "-b", "pi/T1", str(wt), "pi/integration")
        (wt / "src").mkdir(parents=True, exist_ok=True)
        (wt / "src/T1.txt").write_text("code only\n", encoding="utf-8")
        _git(wt, "add", ".")
        _git(wt, "commit", "-m", "missing test")

        res = self._run_sh(RIG_GATE_SH, "--slice", "T1", "--worktree", str(wt), "--level", "l0")
        self.assertEqual(res.returncode, 2)
        self.assertIn("STATUS=WAITING_FOR_CARD", res.stdout)
        receipt = json.loads((self.state / "receipts/T1-gate-receipt.json").read_text())
        self.assertEqual(receipt["status"], "WAITING_FOR_CARD")
        self.assertEqual(receipt["commands"], [])

    def test_missing_shellcheck_returns_environment(self) -> None:
        self._write_plan([_make_task("T1", gate_commands=["shellcheck --version"])])
        no_sc_path = self._create_path_without("shellcheck")

        run = self._run_sh(
            RUN_SLICE_SH,
            "--slice", "T1",
            "--slot", "a",
            "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
            "--executor", "gemini-4-neon-high",
            PATH=no_sc_path,
        )
        self.assertEqual(run.returncode, 3)
        self.assertIn("STATUS=ENVIRONMENT", run.stdout)

        wt = self.state / "worktrees/a"
        _git(self.repo, "worktree", "add", "-b", "pi/T1", str(wt), "pi/integration")
        (wt / "tests").mkdir(parents=True, exist_ok=True)
        (wt / "tests/T1_test.txt").write_text("ok\n", encoding="utf-8")
        _git(wt, "add", ".")
        _git(wt, "commit", "-m", "add test")
        gate = self._run_sh(RIG_GATE_SH, "--slice", "T1", "--worktree", str(wt), PATH=no_sc_path)
        self.assertEqual(gate.returncode, 3)
        self.assertIn("STATUS=ENVIRONMENT", gate.stdout)

    def test_bounded_r1_r2_loop_stops_after_two_rounds_with_rca(self) -> None:
        self._write_plan([_make_task("T1", gate_commands=["grep -q FIXED src/T1.txt"])])
        rounds_log = self.tmp / "rounds.log"
        worker_cmd = (
            f"echo r=$SUPERVISOR_ROUND:prev=$SUPERVISOR_PREV_RECEIPT >> {rounds_log}; "
            "mkdir -p src tests; "
            "echo attempt-$SUPERVISOR_ROUND > src/T1.txt; "
            "echo ok > tests/T1_test.txt; "
            "git add src/T1.txt tests/T1_test.txt; "
            "git commit -m attempt-$SUPERVISOR_ROUND; "
            "echo STATUS=OK"
        )
        res = self._run_sh(
            RUN_SLICE_SH,
            "--slice", "T1",
            "--slot", "a",
            "--card", "backlog/plans/procurement-intelligence/cards/T1.md",
            "--executor", "gemini-4-neon-high",
            SUPERVISOR_WORKER_CMD=worker_cmd,
        )
        self.assertNotEqual(res.returncode, 0)
        self.assertIn("STATUS=BLOCKED", res.stdout)
        lines = rounds_log.read_text().splitlines()
        self.assertEqual(len(lines), 2)
        self.assertTrue(lines[0].startswith("r=1:prev="))
        self.assertIn("T1-gate-receipt.json", lines[1])
        rca = json.loads((self.state / "receipts/T1-rca.json").read_text())
        self.assertEqual(rca["rca_class"], "IMPLEMENTATION")
        self.assertEqual(rca["round"], 2)

    def test_rig_gate_exports_global_lock_and_writes_receipt(self) -> None:
        self._write_plan(
            [
                _make_task(
                    "T1",
                    gate_commands=["test \"$CORE_TEST_GLOBAL_LOCK\" = \"$SUPERVISOR_STATE_DIR/.rig.lock\""],
                )
            ]
        )
        wt = self.state / "worktrees/a"
        _git(self.repo, "worktree", "add", "-b", "pi/T1", str(wt), "pi/integration")
        (wt / "src").mkdir(parents=True, exist_ok=True)
        (wt / "tests").mkdir(parents=True, exist_ok=True)
        (wt / "src/T1.txt").write_text("ok\n", encoding="utf-8")
        (wt / "tests/T1_test.txt").write_text("ok\n", encoding="utf-8")
        _git(wt, "add", ".")
        _git(wt, "commit", "-m", "impl")
        sha = _git(wt, "rev-parse", "HEAD")

        res = self._run_sh(RIG_GATE_SH, "--slice", "T1", "--worktree", str(wt))
        self.assertEqual(res.returncode, 0, msg=res.stdout + res.stderr)
        self.assertIn("STATUS=OK", res.stdout)
        receipt = json.loads((self.state / "receipts/T1-gate-receipt.json").read_text())
        self.assertEqual(receipt["candidate_sha"], sha)
        self.assertEqual(receipt["exit_codes"], [0])
        self.assertEqual(receipt["core_test_global_lock"], str(self.state / ".rig.lock"))
        self.assertEqual(len(receipt["durations_sec"]), 1)

    def test_migrate_real_56_dag_valid_and_idempotent(self) -> None:
        real_plan = REPO_ROOT / "backlog/plans/procurement-intelligence"
        sha = "a" * 40
        _write_json(
            self.state / "progress.json",
            {
                "schema_version": 1,
                "integration_branch": "pi/integration",
                "tasks": {
                    "S0": {"status": "accepted", "merged_sha": sha, "notes": []},
                    "01.1": {"status": "accepted", "merged_sha": sha, "notes": []},
                    "I0": {"status": "accepted", "merged_sha": sha, "notes": []},
                    "M1": {"status": "blocked", "blocked_reason": "old composite", "notes": []},
                    "M2": {"status": "blocked", "blocked_reason": "old composite", "notes": []},
                    "M3": {"status": "blocked", "blocked_reason": "old composite", "notes": []},
                },
            },
        )
        (self.state / "receipts").mkdir(parents=True, exist_ok=True)
        (self.state / "receipts/legacy.json").write_text("{}\n", encoding="utf-8")

        res = self._run_py("migrate", SUPERVISOR_PLAN_DIR=str(real_plan), AGELTO_MAIN_CHECKOUT=str(REPO_ROOT), SUPERVISOR_REPO_ROOT=str(REPO_ROOT))
        self.assertEqual(res.returncode, 0, msg=res.stdout + res.stderr)
        prog = json.loads((self.state / "progress.json").read_text())
        self.assertEqual(prog["schema_version"], 2)
        self.assertEqual(len(prog["tasks"]), 56)
        self.assertEqual(prog["tasks"]["S0"]["status"], "ACCEPTED")
        self.assertEqual(prog["tasks"]["01.1"]["status"], "ACCEPTED")
        self.assertEqual(prog["tasks"]["H0"]["status"], "PLAN_GAP")
        self.assertEqual(prog["tasks"]["M1.5b"]["status"], "PLAN_GAP")
        self.assertIn("M1", prog["legacy_history"])
        self.assertIn("I0", prog["legacy_history"])
        self.assertIn("M2", prog["legacy_history"])
        self.assertIn("M3", prog["legacy_history"])
        self.assertTrue(any((self.state / "archive").glob("*-progress.json")))

        # Idempotent second run.
        res2 = self._run_py("migrate", SUPERVISOR_PLAN_DIR=str(real_plan), AGELTO_MAIN_CHECKOUT=str(REPO_ROOT), SUPERVISOR_REPO_ROOT=str(REPO_ROOT))
        self.assertEqual(res2.returncode, 0)
        self.assertIn("already migrated", res2.stdout)

    def test_migrate_ambiguous_returns_plan_gap_without_corruption(self) -> None:
        real_plan = REPO_ROOT / "backlog/plans/procurement-intelligence"
        orig = {
            "schema_version": 1,
            "tasks": {
                "MYSTERY_OLD_ID": {"status": "blocked"},
                "S0": {"status": "accepted", "merged_sha": "not-a-sha"},
            },
        }
        prog_path = self.state / "progress.json"
        _write_json(prog_path, orig)
        before = prog_path.read_text(encoding="utf-8")

        res = self._run_py("migrate", SUPERVISOR_PLAN_DIR=str(real_plan), AGELTO_MAIN_CHECKOUT=str(REPO_ROOT), SUPERVISOR_REPO_ROOT=str(REPO_ROOT))
        self.assertEqual(res.returncode, 2)
        self.assertIn("STATUS=PLAN_GAP", res.stderr)
        self.assertEqual(prog_path.read_text(encoding="utf-8"), before)
        self.assertTrue(any((self.state / "archive").glob("*-progress.json")))

    def test_concurrent_claims_respect_slot_migration_and_writeset_locks(self) -> None:
        self._write_plan(
            [
                _make_task("A1", write_set=["a/**"], touches_migrations=True, new_test_files=[]),
                _make_task("A2", write_set=["b/**"], touches_migrations=True, new_test_files=[]),
                _make_task("B1", write_set=["c/**"], new_test_files=[]),
                _make_task("B2", write_set=["d/**"], new_test_files=[]),
            ]
        )
        # Parallel claim of two migration tasks: exactly one may win.
        def claim(tid: str, slot: str) -> int:
            return self._run_py(
                "claim", tid, "--slot", slot, "--branch", f"pi/{tid}", "--worktree", str(self.state / f"worktrees/{slot}")
            ).returncode

        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            rcs = sorted([f.result() for f in [pool.submit(claim, "A1", "a"), pool.submit(claim, "A2", "b")]])
        self.assertEqual(rcs, [0, 1])

        # Determine which migration task won and which slot remains free.
        prog_after_mig = json.loads((self.state / "progress.json").read_text())
        winner = "A1" if prog_after_mig["tasks"].get("A1", {}).get("status") == "RUNNING" else "A2"
        used_slot = prog_after_mig["tasks"][winner]["slot"]
        free_slot = "b" if used_slot == "a" else "a"

        # Second non-migration task B1 may occupy the free slot, third B2 must be blocked by 2-slot cap.
        self.assertEqual(claim("B1", free_slot), 0)
        self.assertEqual(claim("B2", used_slot), 1)

        # Parallel records must never corrupt progress.json.
        def rec(i: int) -> int:
            tid = winner if i % 2 == 0 else "B1"
            return self._run_py("note", tid, "--text", f"msg-{i}").returncode

        with concurrent.futures.ThreadPoolExecutor(max_workers=6) as pool:
            self.assertEqual(sum(pool.map(rec, range(6))), 0)
        prog = json.loads((self.state / "progress.json").read_text())
        self.assertEqual(len(prog["tasks"][winner]["notes"]) + len(prog["tasks"]["B1"]["notes"]), 6)

    def test_merge_slice_ff_only_and_idempotent(self) -> None:
        self._write_plan([_make_task("T1")])
        main_before = _git(self.repo, "rev-parse", "HEAD")
        wt = self.state / "worktrees/a"
        _git(self.repo, "worktree", "add", "-b", "pi/T1", str(wt), "pi/integration")
        (wt / "src").mkdir(parents=True, exist_ok=True)
        (wt / "tests").mkdir(parents=True, exist_ok=True)
        (wt / "src/T1.txt").write_text("merged\n", encoding="utf-8")
        (wt / "tests/T1_test.txt").write_text("merged\n", encoding="utf-8")
        _git(wt, "add", ".")
        _git(wt, "commit", "-m", "impl T1")
        sha = _git(wt, "rev-parse", "HEAD")

        gate = self._run_sh(RIG_GATE_SH, "--slice", "T1", "--worktree", str(wt))
        self.assertEqual(gate.returncode, 0, msg=gate.stdout + gate.stderr)

        m1 = self._run_sh(MERGE_SLICE_SH, "--slice", "T1", "--worktree", str(wt))
        self.assertEqual(m1.returncode, 0, msg=m1.stdout + m1.stderr)
        self.assertIn("STATUS=OK", m1.stdout)
        self.assertEqual(_git(self.integration, "rev-parse", "HEAD"), sha)
        self.assertEqual(_git(self.repo, "rev-parse", "HEAD"), main_before)

        # Idempotent repeat on the same merged SHA using integration worktree.
        m2 = self._run_sh(MERGE_SLICE_SH, "--slice", "T1", "--worktree", str(self.integration))
        self.assertEqual(m2.returncode, 0, msg=m2.stdout + m2.stderr)
        self.assertIn("STATUS=OK", m2.stdout)

    def test_run_review_checks_sha_and_acceptance_item(self) -> None:
        self._write_plan([_make_task("T1", review_gate="astra_r1")])
        wt = self.state / "worktrees/a"
        _git(self.repo, "worktree", "add", "-b", "pi/T1", str(wt), "pi/integration")
        (wt / "src").mkdir(parents=True, exist_ok=True)
        (wt / "tests").mkdir(parents=True, exist_ok=True)
        (wt / "src/T1.txt").write_text("ok\n", encoding="utf-8")
        (wt / "tests/T1_test.txt").write_text("ok\n", encoding="utf-8")
        _git(wt, "add", ".")
        _git(wt, "commit", "-m", "impl T1")
        sha = _git(wt, "rev-parse", "HEAD")

        # Stale SHA gate receipt must block review.
        _write_json(
            self.state / "receipts/T1-gate-receipt.json",
            {"status": "OK", "candidate_sha": "0" * 40},
        )
        r_stale = self._run_sh(RUN_REVIEW_SH, "--slice", "T1", "--worktree", str(wt))
        self.assertNotEqual(r_stale.returncode, 0)
        self.assertIn("STATUS=BLOCKED", r_stale.stdout)

        # Valid gate receipt + stubbed codex-stage2 returning APPROVED passes.
        _write_json(
            self.state / "receipts/T1-gate-receipt.json",
            {"status": "OK", "candidate_sha": sha},
        )
        stub = self.tmp / "stub-codex.sh"
        stub.write_text(
            "#!/usr/bin/env bash\n"
            "set -euo pipefail\n"
            "RECEIPT=''; SHA=''\n"
            "while [[ $# -gt 0 ]]; do\n"
            "  case \"$1\" in\n"
            "    --receipt) RECEIPT=\"$2\"; shift 2 ;;\n"
            "    --candidate-sha) SHA=\"$2\"; shift 2 ;;\n"
            "    *) shift ;;\n"
            "  esac\n"
            "done\n"
            "cat >\"$RECEIPT\" <<EOF\n"
            "{\"slice\":\"T1\",\"candidate_sha\":\"${SHA}\",\"executor_family\":\"gemini\",\"reviewer_family\":\"codex\",\"verdict\":\"APPROVED\",\"blockers\":0,\"majors\":0,\"findings\":[]}\n"
            "EOF\n",
            encoding="utf-8",
        )
        stub.chmod(0o755)
        r_ok = self._run_sh(RUN_REVIEW_SH, "--slice", "T1", "--worktree", str(wt), SUPERVISOR_CODEX_STAGE2_CMD=str(stub))
        self.assertEqual(r_ok.returncode, 0, msg=r_ok.stdout + r_ok.stderr)
        self.assertIn("STATUS=OK", r_ok.stdout)

        # validate codex-stage2.sh dry-run succeeds.
        pkg = self.state / "review-inputs/T1"
        pkg.mkdir(parents=True, exist_ok=True)
        c_dry = self._run_sh(
            CODEX_STAGE2_SH,
            "--slice", "T1",
            "--input-dir", str(pkg),
            "--receipt", str(self.state / "receipts/T1-dry-rev.json"),
            "--model", "gpt-6.3-astra",
            "--effort", "high",
            "--candidate-sha", sha,
            "--review-gate", "astra_r1",
            "--dry-run",
        )
        self.assertEqual(c_dry.returncode, 0, msg=c_dry.stdout + c_dry.stderr)

    def test_claim_rejects_overlapping_writeset(self) -> None:
        self._write_plan(
            [
                _make_task("W1", write_set=["shared/**"], new_test_files=[]),
                _make_task("W2", write_set=["shared/sub/**"], new_test_files=[]),
            ]
        )
        self.assertEqual(
            self._run_py("claim", "W1", "--slot", "a", "--branch", "pi/W1", "--worktree", str(self.state / "worktrees/a")).returncode,
            0,
        )
        res = self._run_py("claim", "W2", "--slot", "b", "--branch", "pi/W2", "--worktree", str(self.state / "worktrees/b"))
        self.assertEqual(res.returncode, 1)
        self.assertIn("writeSet overlap", res.stderr)

    def test_dry_run_real_plan_01_1_exit_zero_and_no_repo_mutation(self) -> None:
        env = os.environ.copy()
        env["SUPERVISOR_STATE_DIR"] = str(self.state)
        res = subprocess.run(
            [
                "bash", str(RUN_SLICE_SH),
                "--dry-run",
                "--slice", "01.1",
                "--slot", "a",
                "--card", "backlog/plans/procurement-intelligence/cards/01.1.md",
                "--executor", "gemini-4-neon-high",
            ],
            cwd=str(REPO_ROOT),
            env=env,
            capture_output=True,
            text=True,
        )
        self.assertEqual(res.returncode, 0, msg=res.stdout + res.stderr)
        self.assertIn("STATUS=OK", res.stdout)
        self.assertFalse((REPO_ROOT / "backlog/plans/procurement-intelligence/progress.json").exists())


if __name__ == "__main__":
    unittest.main()
