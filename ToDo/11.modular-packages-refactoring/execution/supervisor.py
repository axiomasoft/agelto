#!/usr/bin/env python3
"""Thin supervisor helper for ToDo/11 modular refactoring (AiFina/FlexCRM pattern).

Spawns independent `agy --print` worker sessions with stdout/stderr redirected to
$AGELTO_SUPERVISOR_STATE_DIR/logs/, returning only a compact <= 15-line summary
to keep the Supervisor-Orchestrator (`Neon Low`) context ultra-thin.
"""

from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time


EXEC_DIR = Path(__file__).resolve().parent
PLAN_DIR = EXEC_DIR.parent
AGELTO_DIR = PLAN_DIR.parent.parent
PACKAGES_DIR = Path(
    os.environ.get("AGELTO_PACKAGES_DIR", str(AGELTO_DIR.parent.parent / "packages"))
).resolve()
STATE_FILE = EXEC_DIR / "STATE.md"
STATE_DIR = Path(
    os.environ.get(
        "AGELTO_SUPERVISOR_STATE_DIR",
        os.path.join(
            os.environ.get("XDG_STATE_HOME", str(Path.home() / ".local" / "state")),
            "agelto-modular-supervisor",
        ),
    )
).resolve()

REPOS = {
    "agelto": AGELTO_DIR,
    "packman": PACKAGES_DIR / "packman",
    "proxyma": PACKAGES_DIR / "proxyma",
    "agenthub": PACKAGES_DIR / "agenthub",
    "controllm": PACKAGES_DIR / "controllm",
    "browsehub": PACKAGES_DIR / "browsehub",
}

REQUIRED_TOOLS = (
    "agy",
    "git",
    "gh",
    "php",
    "composer",
    "cargo",
    "rustc",
    "python3",
    "node",
    "docker",
)


def _git_status_summary(path: Path) -> dict[str, object]:
    if not path.exists():
        return {"exists": False, "path": str(path)}
    try:
        head = subprocess.check_output(
            ["git", "-C", str(path), "rev-parse", "--short", "HEAD"],
            text=True,
            stderr=subprocess.DEVNULL,
        ).strip()
    except subprocess.CalledProcessError:
        head = None
    try:
        branch = subprocess.check_output(
            ["git", "-C", str(path), "rev-parse", "--abbrev-ref", "HEAD"],
            text=True,
            stderr=subprocess.DEVNULL,
        ).strip()
    except subprocess.CalledProcessError:
        branch = None
    try:
        dirty_lines = subprocess.check_output(
            ["git", "-C", str(path), "status", "--porcelain"],
            text=True,
            stderr=subprocess.DEVNULL,
        ).splitlines()
        dirty = len(dirty_lines)
    except subprocess.CalledProcessError:
        dirty = -1
    return {
        "exists": True,
        "path": str(path),
        "branch": branch,
        "head": head,
        "dirty_files": dirty,
    }


def cmd_preflight(_args: argparse.Namespace) -> int:
    (STATE_DIR / "logs").mkdir(parents=True, exist_ok=True)
    (STATE_DIR / "diffs").mkdir(parents=True, exist_ok=True)
    tools = {t: shutil.which(t) for t in REQUIRED_TOOLS}
    optional = {"codex": shutil.which("codex"), "bwrap": shutil.which("bwrap")}
    repos = {name: _git_status_summary(path) for name, path in REPOS.items()}

    gh_ok = False
    try:
        res = subprocess.run(
            ["gh", "auth", "status"],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            timeout=10,
            check=False,
        )
        gh_ok = res.returncode == 0
    except OSError:
        gh_ok = False

    payload = {
        "state_dir": str(STATE_DIR),
        "state_file": str(STATE_FILE),
        "gh_authenticated": gh_ok,
        "tools": tools,
        "optional_tools": optional,
        "repos": repos,
    }
    print(json.dumps(payload, ensure_ascii=False, indent=2))
    missing = [k for k, v in tools.items() if not v]
    return 1 if (missing or not gh_ok) else 0


def cmd_next(_args: argparse.Namespace) -> int:
    if not STATE_FILE.exists():
        print(f"ERROR: missing {STATE_FILE}", file=sys.stderr)
        return 1
    pending: list[str] = []
    done_count = 0
    for line in STATE_FILE.read_text(encoding="utf-8").splitlines():
        if not line.startswith("|") or line.startswith("| ---") or line.startswith("| :---"):
            continue
        cols = [c.strip() for c in line.strip("|").split("|")]
        if len(cols) < 4:
            continue
        status = cols[3].strip("` ")
        if status == "DONE":
            done_count += 1
        elif status in ("PENDING", "IN_PROGRESS", "BLOCKED"):
            pending.append(f"{cols[0].strip('* ')} | {cols[1]} | repo={cols[2]} | status={status}")
    print(f"DONE={done_count} PENDING={len(pending)}")
    for row in pending[:5]:
        print("  " + row)
    return 0


def cmd_run_worker(args: argparse.Namespace) -> int:
    logs_dir = STATE_DIR / "logs"
    logs_dir.mkdir(parents=True, exist_ok=True)

    if args.prompt_file:
        prompt_text = Path(args.prompt_file).read_text(encoding="utf-8")
    elif args.prompt is not None:
        prompt_text = args.prompt
    else:
        prompt_text = sys.stdin.read()

    if not prompt_text.strip():
        print("ERROR: empty prompt", file=sys.stderr)
        return 2

    safe_wp = re.sub(r"[^A-Za-z0-9._-]+", "_", args.wp)
    safe_stage = re.sub(r"[^A-Za-z0-9._-]+", "_", args.stage)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    log_path = logs_dir / f"{safe_wp}-{safe_stage}-r{args.round}-{stamp}.log"
    err_path = logs_dir / f"{safe_wp}-{safe_stage}-r{args.round}-{stamp}.err"
    summary_path = logs_dir / f"{safe_wp}-{safe_stage}-r{args.round}.summary.txt"

    # Inject explicit summary contract reminder only if not already present
    final_prompt = (
        prompt_text.rstrip()
        + "\n\n---\n"
        + f"FINAL OUTPUT RULE: End your response with a compact block (max 8 lines) starting with `SUMMARY_START` and ending with `SUMMARY_END` containing:\n"
        + "STATUS | REPO | BRANCH | COMMIT_SHA | CHECK_EXIT | NOTES\n"
    )

    cmd = [
        "agy",
        "--model",
        args.model,
        "--effort",
        args.effort,
        "--mode",
        args.mode,
        "--output-format",
        "text",
        "--dangerously-skip-permissions",
        "--print-timeout",
        args.timeout,
    ]
    for extra_dir in args.add_dir or []:
        cmd.extend(["--add-dir", extra_dir])
    cmd.extend(["--print", final_prompt])

    started = time.monotonic()
    with log_path.open("w", encoding="utf-8") as fout, err_path.open("w", encoding="utf-8") as ferr:
        proc = subprocess.run(
            cmd,
            cwd=args.cwd,
            stdout=fout,
            stderr=ferr,
            check=False,
        )
    elapsed = int(time.monotonic() - started)

    raw_out = log_path.read_text(encoding="utf-8", errors="replace")
    m = re.search(r"SUMMARY_START\s*(.*?)\s*SUMMARY_END", raw_out, re.DOTALL)
    if m:
        summary_lines = [ln.rstrip() for ln in m.group(1).splitlines() if ln.strip()][:10]
    else:
        non_empty = [ln.rstrip() for ln in raw_out.splitlines() if ln.strip()]
        summary_lines = non_empty[-10:] if non_empty else ["<empty stdout>"]

    summary_path.write_text("\n".join(summary_lines) + "\n", encoding="utf-8")

    print(
        f"WORKER_DONE wp={args.wp} stage={args.stage} round={args.round} "
        f"model={args.model} exit={proc.returncode} sec={elapsed}"
    )
    print(f"LOG={log_path}")
    if err_path.stat().st_size > 0:
        err_tail = [
            ln.rstrip()
            for ln in err_path.read_text(encoding="utf-8", errors="replace").splitlines()
            if ln.strip()
        ][-3:]
        print(f"ERR={err_path} (tail: {' | '.join(err_tail)[:200]})")
    print("--- SUMMARY ---")
    for ln in summary_lines:
        print(ln[:240])
    return proc.returncode


def cmd_diff_bundle(args: argparse.Namespace) -> int:
    diffs_dir = STATE_DIR / "diffs"
    diffs_dir.mkdir(parents=True, exist_ok=True)
    safe_name = re.sub(r"[^A-Za-z0-9._-]+", "_", args.name)
    out_diff = diffs_dir / f"{safe_name}.diff"
    out_stat = diffs_dir / f"{safe_name}.stat.txt"

    stat = subprocess.check_output(
        ["git", "-C", args.repo, "diff", "--stat", f"{args.base}..{args.head}"],
        text=True,
    )
    diff = subprocess.check_output(
        ["git", "-C", args.repo, "diff", f"{args.base}..{args.head}"],
        text=True,
    )
    out_stat.write_text(stat, encoding="utf-8")
    out_diff.write_text(diff, encoding="utf-8")
    print(f"DIFF_BUNDLE stat={out_stat} diff={out_diff} bytes={len(diff)}")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="cmd", required=True)

    sub.add_parser("preflight", help="check tools, gh auth, and live git status of all 6 repos")
    sub.add_parser("next", help="show next pending work-packets from execution/STATE.md")

    rw = sub.add_parser("run-worker", help="run an independent `agy --print` worker session")
    rw.add_argument("--wp", required=True, help="work-packet id, e.g. WP-1.1")
    rw.add_argument("--stage", required=True, help="scout | build | ci | review | audit")
    rw.add_argument("--round", type=int, default=1)
    rw.add_argument("--model", required=True, help="exact model id from `agy models`")
    rw.add_argument("--effort", required=True, choices=("none", "low", "medium", "high"))
    rw.add_argument("--mode", required=True, choices=("plan", "accept-edits", "auto"))
    rw.add_argument("--cwd", required=True, help="working directory for the worker")
    rw.add_argument("--add-dir", action="append", default=[], help="extra workspace dirs")
    rw.add_argument("--timeout", default="3600s", help="agy --print-timeout duration")
    rw.add_argument("--prompt-file", help="path to prompt file (recommended)")
    rw.add_argument("--prompt", help="inline prompt string")

    db = sub.add_parser("diff-bundle", help="save git diff + stat for an independent reviewer")
    db.add_argument("--name", required=True)
    db.add_argument("--repo", required=True)
    db.add_argument("--base", required=True)
    db.add_argument("--head", default="HEAD")

    args = parser.parse_args()
    if args.cmd == "preflight":
        return cmd_preflight(args)
    if args.cmd == "next":
        return cmd_next(args)
    if args.cmd == "run-worker":
        return cmd_run_worker(args)
    if args.cmd == "diff-bundle":
        return cmd_diff_bundle(args)
    return 2


if __name__ == "__main__":
    sys.exit(main())
