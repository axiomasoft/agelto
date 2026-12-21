#!/usr/bin/env python3
"""Deterministic state-machine, DAG validator, and migrator for Agelto supervisor."""

from __future__ import annotations

import argparse
import contextlib
import datetime as dt
import fcntl
import fnmatch
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from collections import defaultdict, deque
from pathlib import Path
from typing import Any, Iterator

ALLOWED_EXECUTOR_MODELS = {
    "gemini-4-neon-high",
    "gemini-4-neon-medium",
    "gemini-helium-high",
    "gemini-helium-medium",
}

EXECUTOR_ALIAS_TO_MODEL = {
    "neon-high": "gemini-4-neon-high",
    "neon-medium": "gemini-4-neon-medium",
    "helium-high": "gemini-helium-high",
    "helium-medium": "gemini-helium-medium",
}

VALID_STATUSES = {
    "QUEUED",
    "READY",
    "RUNNING",
    "WAITING_FOR_CARD",
    "GATE_FAILED",
    "REVIEW",
    "ACCEPTED",
    "BLOCKED",
    "PLAN_GAP",
    "ENVIRONMENT",
}

LEGACY_STATUS_MAP = {
    "queued": "QUEUED",
    "ready": "READY",
    "running": "RUNNING",
    "waiting_for_card": "WAITING_FOR_CARD",
    "gated": "REVIEW",
    "gate_failed": "GATE_FAILED",
    "review": "REVIEW",
    "accepted": "ACCEPTED",
    "blocked": "BLOCKED",
    "plan_gap": "PLAN_GAP",
    "environment": "ENVIRONMENT",
}

TERMINAL_BLOCK_STATUSES = {"BLOCKED", "PLAN_GAP", "ENVIRONMENT"}
ACTIVE_STATUSES = {"RUNNING", "WAITING_FOR_CARD", "GATE_FAILED", "REVIEW"}
VALID_RCA_CLASSES = {"SPEC_OR_PLAN_GAP", "IMPLEMENTATION", "ENVIRONMENT"}

FORBIDDEN_LONG_SUITES = (
    "core-quality",
    "core-test-regression",
    "core-test-e2e",
    "core-test-load",
    "core-test-faults",
    "core-test-documents",
    "core-test-platforms",
    "core-test-ai",
)

# Exact composite ID mapping from STATE-MIGRATION.md (27/37 -> 56 cards).
LEGACY_COMPOSITE_MAP: dict[str, list[str]] = {
    "M1": ["M1.1", "M1.2", "M1.3", "M1.4a", "M1.4b", "M1.5a", "M1.6", "M1.7", "M1.5b", "M1.5c"],
    "I0": ["I0.1", "I0.2"],
    "IR0": ["IR0.1", "IR0.2"],
    "M1.4": ["M1.4a", "M1.4b"],
    "M1.5": ["M1.5a", "M1.5b", "M1.5c"],
    "M2": ["M2.0", "M2.1", "M2.4", "M2.2", "M2.3"],
    "M3": ["M3.1", "M3.2"],
    "H2a": ["H2a.1", "H2a.2"],
    "H2c": ["H2c.1", "H2c.2"],
    "H1a": ["H1a.1", "H1a.2"],
    "H1b": ["H1b.1", "H1b.2"],
    "02.2": ["02.2a", "02.2b"],
    "03.1": ["03.1a", "03.1b"],
    "05.2": ["05.2a", "05.2b", "05.2c"],
    "06.1": ["06.1a", "06.1b"],
}

PLAN_REL_DIR = Path("backlog/plans/procurement-intelligence")
DEFAULT_MAIN_CHECKOUT = Path("/home/vostrikov/projects/agelto/agelto")
SCHEMA_VERSION = 2
MAX_SLOTS = 2
SHA_RE = re.compile(r"^[0-9a-f]{40}$")
CARD_META_RE = re.compile(r"<!-- CARD-META\s*\n(.*?)\nCARD-META -->", re.S)
PLAN_AUDIT_RE = re.compile(r"^PLAN_AUDIT=([A-Z_]+)\s*$", re.M)


def utc_now_iso() -> str:
    return dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")


def utc_stamp() -> str:
    return dt.datetime.now(dt.timezone.utc).strftime("%Y%m%dT%H%M%SZ")


def get_state_dir() -> Path:
    raw = os.environ.get("SUPERVISOR_STATE_DIR") or os.environ.get("AGELTO_SUPERVISOR_STATE")
    if raw:
        return Path(raw).expanduser().resolve()
    return (Path.home() / ".local" / "state" / "agelto-supervisor").resolve()


def detect_repo_root() -> Path:
    env_repo = os.environ.get("SUPERVISOR_REPO_ROOT")
    if env_repo:
        return Path(env_repo).expanduser().resolve()
    try:
        out = subprocess.check_output(
            ["git", "rev-parse", "--show-toplevel"],
            stderr=subprocess.DEVNULL,
            text=True,
        ).strip()
        if out:
            return Path(out).resolve()
    except (OSError, subprocess.CalledProcessError):
        pass
    return Path(__file__).resolve().parents[2]


def detect_main_checkout(repo_root: Path) -> Path:
    env_main = os.environ.get("AGELTO_MAIN_CHECKOUT")
    if env_main:
        return Path(env_main).expanduser().resolve()
    try:
        out = subprocess.check_output(
            ["git", "-C", str(repo_root), "worktree", "list", "--porcelain"],
            stderr=subprocess.DEVNULL,
            text=True,
        )
        for line in out.splitlines():
            if line.startswith("worktree "):
                return Path(line.split(" ", 1)[1].strip()).resolve()
    except (OSError, subprocess.CalledProcessError):
        pass
    return DEFAULT_MAIN_CHECKOUT


def resolve_plan_dir(repo_root: Path, main_checkout: Path) -> Path:
    env_plan = os.environ.get("SUPERVISOR_PLAN_DIR") or os.environ.get("AGELTO_PLAN_DIR")
    if env_plan:
        return Path(env_plan).expanduser().resolve()
    env_tasks = os.environ.get("AGELTO_TASKS_FILE")
    if env_tasks:
        return Path(env_tasks).expanduser().resolve().parent
    local_plan = repo_root / PLAN_REL_DIR
    if (local_plan / "tasks.json").is_file():
        return local_plan
    main_plan = main_checkout / PLAN_REL_DIR
    if (main_plan / "tasks.json").is_file():
        return main_plan
    return local_plan


def resolve_tasks_file(plan_dir: Path) -> Path:
    env_tasks = os.environ.get("AGELTO_TASKS_FILE")
    if env_tasks:
        return Path(env_tasks).expanduser().resolve()
    return plan_dir / "tasks.json"


def _is_inside(child: Path, parent: Path) -> bool:
    try:
        child.resolve().relative_to(parent.resolve())
        return True
    except ValueError:
        return False


def resolve_progress_file(state_dir: Path, repo_root: Path, main_checkout: Path) -> Path:
    """Live progress.json must always stay outside any git checkout."""
    progress_file = (state_dir / "progress.json").resolve()
    if _is_inside(progress_file, repo_root) or _is_inside(progress_file, main_checkout):
        raise ValueError(
            f"SUPERVISOR_STATE_DIR/progress.json must stay outside git repo: {progress_file}"
        )
    return progress_file


@contextlib.contextmanager
def state_lock(state_dir: Path) -> Iterator[None]:
    """Serialize all progress.json reads/writes under $STATE_DIR/.supervisor.lock."""
    state_dir.mkdir(parents=True, exist_ok=True)
    lock_path = state_dir / ".supervisor.lock"
    fd = os.open(lock_path, os.O_CREAT | os.O_RDWR, 0o600)
    with os.fdopen(fd, "a+") as handle:
        fcntl.flock(handle.fileno(), fcntl.LOCK_EX)
        try:
            yield
        finally:
            fcntl.flock(handle.fileno(), fcntl.LOCK_UN)


def load_json(path: Path) -> Any:
    with path.open("r", encoding="utf-8") as fh:
        return json.load(fh)


def atomic_write_json(path: Path, data: Any) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=f".{path.name}.", suffix=".tmp", dir=str(path.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(data, fh, ensure_ascii=False, indent=2)
            fh.write("\n")
            fh.flush()
            os.fsync(fh.fileno())
        os.replace(tmp_name, path)
    except Exception:
        with contextlib.suppress(OSError):
            os.unlink(tmp_name)
        raise


def load_tasks(tasks_file: Path) -> list[dict[str, Any]]:
    if not tasks_file.is_file():
        raise FileNotFoundError(f"tasks.json not found: {tasks_file}")
    data = load_json(tasks_file)
    if not isinstance(data, list) or not data:
        raise ValueError("tasks.json must be a non-empty JSON array")
    return data


def normalize_status(raw: Any, default: str = "QUEUED") -> str:
    if not isinstance(raw, str) or not raw.strip():
        return default
    up = raw.strip().upper()
    if up in VALID_STATUSES:
        return up
    low = raw.strip().lower()
    if low in LEGACY_STATUS_MAP:
        return LEGACY_STATUS_MAP[low]
    return default


def normalize_executor(raw: str) -> str:
    if raw in ALLOWED_EXECUTOR_MODELS:
        return raw
    if raw in EXECUTOR_ALIAS_TO_MODEL:
        return EXECUTOR_ALIAS_TO_MODEL[raw]
    raise ValueError(
        f"disallowed executor {raw!r}; expected one of "
        f"{sorted(ALLOWED_EXECUTOR_MODELS | set(EXECUTOR_ALIAS_TO_MODEL))}"
    )


def load_progress(progress_file: Path) -> dict[str, Any]:
    if not progress_file.is_file():
        return {
            "schema_version": SCHEMA_VERSION,
            "integration_branch": "pi/integration",
            "updated_at": utc_now_iso(),
            "tasks": {},
            "legacy_history": {},
        }
    data = load_json(progress_file)
    if not isinstance(data, dict):
        raise ValueError(f"progress.json root must be an object: {progress_file}")
    data.setdefault("schema_version", 1)
    data.setdefault("integration_branch", "pi/integration")
    data.setdefault("tasks", {})
    data.setdefault("legacy_history", {})
    return data


def save_progress(progress_file: Path, progress: dict[str, Any]) -> None:
    progress["updated_at"] = utc_now_iso()
    atomic_write_json(progress_file, progress)


def normalize_pattern(pattern: str) -> str:
    p = pattern.strip().replace("\\", "/")
    while p.startswith("./"):
        p = p[2:]
    return p


def glob_to_regex(pattern: str) -> re.Pattern[str]:
    p = normalize_pattern(pattern)
    i = 0
    out: list[str] = ["^"]
    n = len(p)
    while i < n:
        c = p[i]
        if c == "*":
            if i + 1 < n and p[i + 1] == "*":
                if i + 2 < n and p[i + 2] == "/":
                    out.append("(?:.*/)?")
                    i += 3
                else:
                    out.append(".*")
                    i += 2
            else:
                out.append("[^/]*")
                i += 1
        elif c == "?":
            out.append("[^/]")
            i += 1
        else:
            out.append(re.escape(c))
            i += 1
    out.append("$")
    return re.compile("".join(out))


def path_matches_pattern(rel_path: str, pattern: str) -> bool:
    p = normalize_pattern(rel_path)
    pat = normalize_pattern(pattern)
    if pat.endswith("/**"):
        return p.startswith(pat[:-3].rstrip("/") + "/")
    if pat.endswith("/"):
        return p.startswith(pat)
    if "*" in pat or "?" in pat:
        return bool(glob_to_regex(pat).match(p))
    return p == pat


def _segment_might_match(a: str, b: str) -> bool:
    if a == "**" or b == "**" or a == b:
        return True
    if ("*" in a or "?" in a) and glob_to_regex(a).match(b):
        return True
    if ("*" in b or "?" in b) and glob_to_regex(b).match(a):
        return True
    if ("*" in a or "?" in a) and ("*" in b or "?" in b):
        a_pre = re.split(r"[*?]", a, maxsplit=1)[0]
        b_pre = re.split(r"[*?]", b, maxsplit=1)[0]
        if a_pre and b_pre:
            m = min(len(a_pre), len(b_pre))
            if a_pre[:m] != b_pre[:m]:
                return False
        a_suf = re.split(r"[*?]", a)[-1]
        b_suf = re.split(r"[*?]", b)[-1]
        if a_suf and b_suf:
            m = min(len(a_suf), len(b_suf))
            if a_suf[-m:] != b_suf[-m:]:
                return False
        return True
    return False


def patterns_overlap(pat_a: str, pat_b: str) -> bool:
    a = normalize_pattern(pat_a).rstrip("/")
    b = normalize_pattern(pat_b).rstrip("/")
    if a == b:
        return True
    sa, sb = a.split("/"), b.split("/")
    i = 0
    while i < len(sa) and i < len(sb):
        if sa[i] == "**" or sb[i] == "**":
            return True
        if not _segment_might_match(sa[i], sb[i]):
            return False
        i += 1
    return i == len(sa) and i == len(sb)


def writesets_overlap(ws_a: list[str], ws_b: list[str]) -> tuple[bool, str | None]:
    for pa in ws_a:
        for pb in ws_b:
            if patterns_overlap(pa, pb):
                return True, f"{pa} <-> {pb}"
    return False, None


def is_forbidden_path(rel_path: str, extra_forbidden: list[str] | None = None) -> bool:
    p = normalize_pattern(rel_path)
    name = p.rsplit("/", 1)[-1]
    if p == ".env" or name == ".env" or name.startswith(".env.docker"):
        return True
    if p == "vendor" or p.startswith("vendor/"):
        return True
    if p == "local/vendors" or p.startswith("local/vendors/"):
        return True
    if p == "resources/proxies/list.json":
        return True
    if name.endswith(".pem") or name.endswith(".crx"):
        return True
    for pat in extra_forbidden or []:
        if path_matches_pattern(p, pat):
            return True
    return False


def is_docker_path_allowed(rel_path: str, write_set: list[str]) -> bool:
    p = normalize_pattern(rel_path)
    if not (p == "docker" or p.startswith("docker/")):
        return True
    return any(
        (normalize_pattern(pat) == "docker" or normalize_pattern(pat).startswith("docker/"))
        and path_matches_pattern(p, pat)
        for pat in write_set
    )


def load_plan_state(plan_dir: Path) -> dict[str, Any]:
    path = plan_dir / "PLAN_STATE.json"
    if not path.is_file():
        return {"allow_execution": False, "status": "MISSING", "reason": f"missing {path}"}
    data = load_json(path)
    if not isinstance(data, dict):
        return {"allow_execution": False, "status": "INVALID", "reason": f"invalid {path}"}
    return data


def read_plan_audit_marker(plan_dir: Path, plan_state: dict[str, Any]) -> tuple[bool, str, str]:
    audit_rel = str(plan_state.get("audit_report") or "NEON-PLAN-AUDIT.md")
    required = str(plan_state.get("required_green_marker") or "PLAN_AUDIT=GREEN")
    audit_path = plan_dir / audit_rel
    if not audit_path.is_file():
        return False, "MISSING", f"missing audit report {audit_path}"
    text = audit_path.read_text(encoding="utf-8")
    matches = PLAN_AUDIT_RE.findall(text)
    if not matches:
        return False, "MISSING_MARKER", f"missing {required} in {audit_path}"
    marker_value = matches[0]
    if f"PLAN_AUDIT={marker_value}" == required and marker_value == "GREEN":
        return True, marker_value, "ok"
    return False, marker_value, f"{audit_rel} reports PLAN_AUDIT={marker_value} (need {required})"


def check_plan_gate(plan_dir: Path) -> tuple[bool, str, dict[str, Any]]:
    ps = load_plan_state(plan_dir)
    allow = bool(ps.get("allow_execution") is True)
    marker_ok, marker_val, marker_reason = read_plan_audit_marker(plan_dir, ps)
    info = {
        "allow_execution": allow,
        "plan_state_status": ps.get("status", "UNKNOWN"),
        "plan_audit_marker": marker_val,
        "reason": ps.get("reason", ""),
        "open_gaps": ps.get("open_gaps"),
    }
    if not allow:
        return False, f"PLAN_STATE.json allow_execution=false (status={ps.get('status')})", info
    if not marker_ok:
        return False, marker_reason, info
    return True, "ok", info


def load_inventory(plan_dir: Path, task: dict[str, Any]) -> dict[str, Any] | None:
    rel = task.get("context_inventory")
    if not rel:
        return None
    path = plan_dir / rel
    if not path.is_file():
        return None
    data = load_json(path)
    return data if isinstance(data, dict) else None


def compute_inventory_gap_map(
    plan_dir: Path, tasks: list[dict[str, Any]]
) -> tuple[dict[str, str], dict[str, list[str]], dict[str, str]]:
    """Return direct gap reasons, open_questions per task, and propagated after-ancestors."""
    direct_gaps: dict[str, str] = {}
    open_qs: dict[str, list[str]] = {}
    children: dict[str, list[str]] = defaultdict(list)
    for t in tasks:
        tid = t["id"]
        inv = load_inventory(plan_dir, t)
        if inv is None:
            direct_gaps[tid] = f"missing context-inventory: {t.get('context_inventory')}"
        else:
            st = str(inv.get("status", "")).upper()
            if st != "GREEN":
                qs = [str(q) for q in (inv.get("open_questions") or [])]
                open_qs[tid] = qs
                direct_gaps[tid] = f"context-inventory status={st or 'MISSING'}"
        for dep in t.get("after") or []:
            children[dep].append(tid)

    propagated: dict[str, str] = {}
    queue: deque[str] = deque(sorted(direct_gaps))
    while queue:
        cur = queue.popleft()
        root_gap = cur if cur in direct_gaps else propagated[cur]
        for ch in sorted(children.get(cur, [])):
            if ch not in direct_gaps and ch not in propagated:
                propagated[ch] = root_gap
                queue.append(ch)
    return direct_gaps, open_qs, propagated


def validate_tasks_data(tasks: list[dict[str, Any]], plan_dir: Path, check_files: bool = True) -> list[str]:
    errors: list[str] = []
    repo_root = plan_dir.parent.parent.parent if check_files else None
    ids = [t.get("id") for t in tasks]
    if any(not isinstance(i, str) or not i.strip() for i in ids):
        errors.append("task without valid id")
    if len(ids) != len(set(ids)):
        errors.append("duplicate task IDs")
    by_id: dict[str, dict[str, Any]] = {t["id"]: t for t in tasks if isinstance(t.get("id"), str)}
    planned_tests = {x for t in tasks for x in (t.get("new_test_files") or [])}

    adj: dict[str, list[str]] = defaultdict(list)
    indeg: dict[str, int] = {tid: 0 for tid in by_id}

    for tid, t in by_id.items():
        if not str(t.get("file", "")).startswith("cards/"):
            errors.append(f"{tid}: file must be under cards/")
        elif check_files:
            fp = plan_dir / t["file"]
            if not fp.is_file():
                errors.append(f"{tid}: missing card {t['file']}")
            else:
                text = fp.read_text(encoding="utf-8")
                m = CARD_META_RE.search(text)
                if not m:
                    errors.append(f"{tid}: missing CARD-META in {t['file']}")
                else:
                    try:
                        meta = json.loads(m.group(1))
                        if meta.get("id") != tid:
                            errors.append(f"{tid}: CARD-META id mismatch")
                        for k in ("after", "integrationAfter", "writeSet", "new_test_files", "gate_commands", "context_inventory"):
                            if meta.get(k) != t.get(k):
                                errors.append(f"{tid}: CARD-META mismatch for {k}")
                    except json.JSONDecodeError as exc:
                        errors.append(f"{tid}: invalid CARD-META JSON: {exc}")

        if check_files:
            phase_file = t.get("phase_file")
            if not phase_file or not (plan_dir / phase_file).exists():
                errors.append(f"{tid}: missing phase_file {phase_file}")
            for mat in t.get("materials") or []:
                if not (plan_dir / mat).exists():
                    errors.append(f"{tid}: missing material {mat}")
            if not t.get("context_scout_required") or not t.get("context_inventory"):
                errors.append(f"{tid}: context inventory is required")
            elif not (plan_dir / t["context_inventory"]).is_file():
                errors.append(f"{tid}: missing context inventory {t['context_inventory']}")

        ws = t.get("writeSet") or []
        if not isinstance(ws, list) or not ws:
            errors.append(f"{tid}: empty writeSet")
            ws = []
        for nf in t.get("new_test_files") or []:
            if not any(path_matches_pattern(nf, pat) for pat in ws):
                errors.append(f"{tid}: new test not covered by writeSet: {nf}")

        if check_files and repo_root is not None:
            for rf in t.get("existing_regression_files") or []:
                if not (repo_root / rf).exists() and rf not in planned_tests:
                    errors.append(f"{tid}: missing regression file {rf}")

        gcmds = t.get("gate_commands") or []
        if not gcmds:
            errors.append(f"{tid}: empty gate_commands")
        for cmd in gcmds:
            if any(long_tok in cmd for long_tok in FORBIDDEN_LONG_SUITES):
                errors.append(f"{tid}: long suite forbidden in card gate: {cmd}")

        if t.get("card_contract", {}).get("max_fix_rounds") != 2:
            errors.append(f"{tid}: card_contract.max_fix_rounds must be 2")
        if t.get("reviewer") is None:
            errors.append(f"{tid}: reviewer is missing")

        executor = t.get("executor")
        if not isinstance(executor, dict) or executor.get("model") not in ALLOWED_EXECUTOR_MODELS:
            errors.append(f"{tid}: invalid executor model {executor!r}")

        for dep in t.get("after") or []:
            if dep not in by_id:
                errors.append(f"{tid}: unknown after dependency {dep}")
            else:
                adj[dep].append(tid)
                indeg[tid] += 1
        for dep in t.get("integrationAfter") or []:
            if dep not in by_id:
                errors.append(f"{tid}: unknown integrationAfter dependency {dep}")

    q: deque[str] = deque(sorted(i for i, d in indeg.items() if d == 0))
    seen = 0
    while q:
        x = q.popleft()
        seen += 1
        for y in adj[x]:
            indeg[y] -= 1
            if indeg[y] == 0:
                q.append(y)
    if seen != len(by_id):
        errors.append("dependency graph contains a cycle")

    # Same-wave writeSet collisions are prohibited unless transitively sequential via after.
    def reachable(start: str, target: str) -> bool:
        todo = [start]
        visited: set[str] = set()
        while todo:
            x = todo.pop()
            if x == target:
                return True
            if x in visited:
                continue
            visited.add(x)
            todo.extend(adj[x])
        return False

    def coarse(p: str) -> str:
        return p.replace("/**", "").replace("/*", "").rstrip("*")

    for wave in sorted({t["wave"] for t in tasks if isinstance(t.get("wave"), int)}):
        group = [t for t in tasks if t.get("wave") == wave]
        for i in range(len(group)):
            for j in range(i + 1, len(group)):
                a, b = group[i], group[j]
                if reachable(a["id"], b["id"]) or reachable(b["id"], a["id"]):
                    continue
                for pa in a.get("writeSet") or []:
                    hit = False
                    for pb in b.get("writeSet") or []:
                        if pa == pb or (
                            coarse(pa) and (coarse(pa).startswith(coarse(pb)) or coarse(pb).startswith(coarse(pa)))
                        ):
                            errors.append(f"wave {wave}: writeSet collision {a['id']}:{pa} vs {b['id']}:{pb}")
                            hit = True
                            break
                    if hit:
                        break
    return errors


def task_status(progress: dict[str, Any], tid: str) -> str:
    entry = (progress.get("tasks") or {}).get(tid)
    if not isinstance(entry, dict):
        return "QUEUED"
    return normalize_status(entry.get("status"), default="QUEUED")


def ensure_entry(progress: dict[str, Any], tid: str) -> dict[str, Any]:
    tasks_map = progress.setdefault("tasks", {})
    if tid not in tasks_map or not isinstance(tasks_map[tid], dict):
        tasks_map[tid] = {"status": "QUEUED", "notes": []}
    tasks_map[tid].setdefault("notes", [])
    return tasks_map[tid]


def check_migration_lock_busy(state_dir: Path) -> bool:
    lock_path = state_dir / ".migration.lock"
    if not lock_path.exists():
        return False
    try:
        with lock_path.open("r+") as fh:
            try:
                fcntl.flock(fh.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
                fcntl.flock(fh.fileno(), fcntl.LOCK_UN)
                return False
            except BlockingIOError:
                return True
    except OSError:
        return False


def count_active_worktrees(state_dir: Path) -> list[str]:
    wt_dir = state_dir / "worktrees"
    if not wt_dir.is_dir():
        return []
    return [e.name for e in sorted(wt_dir.iterdir()) if not e.name.startswith(".") and e.is_dir()]


def _build_initial_tasks_map(
    tasks: list[dict[str, Any]],
    direct_gaps: dict[str, str],
    open_qs: dict[str, list[str]],
    propagated_gaps: dict[str, str],
    preserved_accepted: dict[str, dict[str, Any]] | None = None,
) -> dict[str, dict[str, Any]]:
    preserved = preserved_accepted or {}
    out: dict[str, dict[str, Any]] = {}
    for t in tasks:
        tid = t["id"]
        if tid in preserved:
            out[tid] = preserved[tid]
            continue
        if tid in direct_gaps:
            out[tid] = {
                "status": "PLAN_GAP",
                "reason": direct_gaps[tid],
                "open_questions": open_qs.get(tid, []),
                "migration_lane": False,
                "notes": [],
            }
        elif tid in propagated_gaps:
            out[tid] = {
                "status": "PLAN_GAP",
                "reason": f"blocked by PLAN_GAP ancestor {propagated_gaps[tid]}",
                "blocked_by": propagated_gaps[tid],
                "migration_lane": False,
                "notes": [],
            }
        else:
            deps_ok = all(d in preserved for d in (t.get("after") or []))
            out[tid] = {
                "status": "READY" if deps_ok else "QUEUED",
                "migration_lane": False,
                "notes": [],
            }
    return out


def cmd_init(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = load_tasks(ctx["tasks_file"])
    direct_gaps, open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)

    with state_lock(state_dir):
        if progress_file.is_file() and not args.force:
            existing = load_progress(progress_file)
            ex_ids = set((existing.get("tasks") or {}).keys())
            new_ids = {t["id"] for t in tasks}
            if ex_ids == new_ids and existing.get("schema_version") == SCHEMA_VERSION:
                print(f"OK: already initialized ({len(new_ids)} cards) at {progress_file}")
                return 0
            print(
                f"STATUS=PLAN_GAP\nREASON=existing progress.json differs from tasks.json "
                f"(existing={len(ex_ids)}, expected={len(new_ids)}); run 'progress.py migrate'",
                file=sys.stderr,
            )
            return 2

        progress = {
            "schema_version": SCHEMA_VERSION,
            "plan": plan_dir.name,
            "total_cards": len(tasks),
            "integration_branch": "pi/integration",
            "updated_at": utc_now_iso(),
            "tasks": _build_initial_tasks_map(tasks, direct_gaps, open_qs, prop_gaps),
            "legacy_history": {},
        }
        save_progress(progress_file, progress)
    print(f"OK: initialized {len(tasks)} cards at {progress_file} (plan_gap={len(direct_gaps) + len(prop_gaps)})")
    return 0


def _archive_old_state(state_dir: Path, progress_file: Path, archive_receipts: bool) -> Path:
    archive_dir = state_dir / "archive"
    archive_dir.mkdir(parents=True, exist_ok=True)
    stamp = utc_stamp()
    archived_prog = archive_dir / f"{stamp}-progress.json"
    counter = 1
    while archived_prog.exists():
        archived_prog = archive_dir / f"{stamp}-{counter}-progress.json"
        counter += 1
    shutil.copy2(progress_file, archived_prog)
    if archive_receipts:
        receipts_dir = state_dir / "receipts"
        if receipts_dir.is_dir() and any(receipts_dir.iterdir()):
            archived_rec = archive_dir / f"{stamp}-receipts"
            shutil.copytree(receipts_dir, archived_rec, dirs_exist_ok=True)
    return archived_prog


def cmd_migrate(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = load_tasks(ctx["tasks_file"])
    new_ids = {t["id"] for t in tasks}
    direct_gaps, open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)

    with state_lock(state_dir):
        if not progress_file.is_file():
            progress = {
                "schema_version": SCHEMA_VERSION,
                "plan": plan_dir.name,
                "total_cards": len(tasks),
                "integration_branch": "pi/integration",
                "updated_at": utc_now_iso(),
                "tasks": _build_initial_tasks_map(tasks, direct_gaps, open_qs, prop_gaps),
                "legacy_history": {},
            }
            save_progress(progress_file, progress)
            print(f"OK: no legacy progress.json; initialized {len(tasks)} cards at {progress_file}")
            return 0

        old_raw = load_progress(progress_file)
        old_tasks = old_raw.get("tasks")
        if not isinstance(old_tasks, dict):
            archived = _archive_old_state(state_dir, progress_file, args.archive_receipts)
            print(f"STATUS=PLAN_GAP\nREASON=invalid tasks map in progress.json\nARCHIVE={archived}", file=sys.stderr)
            return 2

        # Idempotent fast-path when already on the exact new schema & ID set.
        if old_raw.get("schema_version") == SCHEMA_VERSION and set(old_tasks.keys()) == new_ids:
            print(f"OK: already migrated ({len(new_ids)} cards) at {progress_file}")
            return 0

        archived = _archive_old_state(state_dir, progress_file, args.archive_receipts)

        unknown_ids: list[str] = []
        ambiguous_reasons: list[str] = []
        preserved_accepted: dict[str, dict[str, Any]] = {}
        legacy_history: dict[str, Any] = dict(old_raw.get("legacy_history") or {})

        for old_id, old_entry in old_tasks.items():
            if not isinstance(old_entry, dict):
                ambiguous_reasons.append(f"{old_id}: entry is not an object")
                continue
            norm_st = normalize_status(old_entry.get("status"), default="UNKNOWN")
            if old_id in new_ids:
                if norm_st == "ACCEPTED":
                    sha = str(old_entry.get("merged_sha") or old_entry.get("candidate_sha") or "")
                    if not SHA_RE.match(sha):
                        ambiguous_reasons.append(f"{old_id}: ACCEPTED without valid 40-char SHA ({sha!r})")
                        continue
                    if old_id in direct_gaps or old_id in prop_gaps:
                        ambiguous_reasons.append(f"{old_id}: ACCEPTED in legacy state but PLAN_GAP in new inventory")
                        continue
                    preserved_accepted[old_id] = {
                        "status": "ACCEPTED",
                        "merged_sha": sha,
                        "candidate_sha": sha,
                        "accepted_at": old_entry.get("accepted_at") or utc_now_iso(),
                        "migrated_from": str(archived),
                        "migration_lane": False,
                        "notes": list(old_entry.get("notes") or []),
                    }
                else:
                    legacy_history[old_id] = {
                        "archived_at": utc_now_iso(),
                        "legacy_status": norm_st,
                        "archive_file": str(archived),
                        "entry": old_entry,
                    }
            elif old_id in LEGACY_COMPOSITE_MAP:
                mapped_targets = [m for m in LEGACY_COMPOSITE_MAP[old_id] if m in new_ids]
                if not mapped_targets:
                    ambiguous_reasons.append(f"{old_id}: composite map resolved to zero IDs in tasks.json")
                    continue
                legacy_history[old_id] = {
                    "archived_at": utc_now_iso(),
                    "legacy_status": norm_st,
                    "replaced_by": mapped_targets,
                    "archive_file": str(archived),
                    "entry": old_entry,
                }
            else:
                unknown_ids.append(old_id)

        if unknown_ids or ambiguous_reasons:
            details = []
            if unknown_ids:
                details.append(f"unknown legacy IDs: {', '.join(sorted(unknown_ids))}")
            details.extend(ambiguous_reasons)
            print(
                f"STATUS=PLAN_GAP\nREASON={'; '.join(details)}\nARCHIVE={archived}\n"
                "NOTE=original progress.json left intact",
                file=sys.stderr,
            )
            return 2

        new_tasks_map = _build_initial_tasks_map(
            tasks, direct_gaps, open_qs, prop_gaps, preserved_accepted=preserved_accepted
        )
        new_progress = {
            "schema_version": SCHEMA_VERSION,
            "plan": plan_dir.name,
            "total_cards": len(tasks),
            "integration_branch": old_raw.get("integration_branch", "pi/integration"),
            "migrated_at": utc_now_iso(),
            "archived_from": str(archived),
            "updated_at": utc_now_iso(),
            "tasks": new_tasks_map,
            "legacy_history": legacy_history,
        }
        save_progress(progress_file, new_progress)

    print(
        f"OK: migrated {len(old_tasks)} -> {len(new_tasks_map)} cards "
        f"(preserved_accepted={len(preserved_accepted)}, archived_legacy={len(legacy_history)}, "
        f"archive={archived})"
    )
    return 0


def cmd_validate(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = load_tasks(ctx["tasks_file"])
    errors = validate_tasks_data(tasks, plan_dir, check_files=True)

    gate_ok, gate_reason, gate_info = check_plan_gate(plan_dir)
    direct_gaps, _open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)

    if errors:
        print(f"VALIDATION FAILED ({len(errors)} error(s)):", file=sys.stderr)
        for err in errors:
            print(f"  - {err}", file=sys.stderr)
        return 1

    prog_msg = "ABSENT"
    if progress_file.is_file():
        prog = load_progress(progress_file)
        prog_ids = set((prog.get("tasks") or {}).keys())
        task_ids = {t["id"] for t in tasks}
        if prog_ids == task_ids:
            prog_msg = f"OK({len(prog_ids)})"
        else:
            extra = sorted(prog_ids - task_ids)
            missing = sorted(task_ids - prog_ids)
            prog_msg = f"MIGRATION_REQUIRED(extra={len(extra)},missing={len(missing)})"
            if args.strict_progress:
                print(
                    f"VALIDATION FAILED: progress.json mismatch extra={extra} missing={missing}",
                    file=sys.stderr,
                )
                return 1

    waves = sorted({t["wave"] for t in tasks})
    migrations = sum(1 for t in tasks if t.get("touches_migrations"))
    astra = sum(1 for t in tasks if t.get("review_gate") != "auto_gate")
    print(
        f"OK: {len(tasks)} tasks, {len(waves)} waves ({waves[0]}..{waves[-1]}), "
        f"{migrations} migration tasks, {astra} astra review gates, "
        f"green_cards={len(tasks) - len(direct_gaps)}, direct_plan_gaps={len(direct_gaps)}, "
        f"propagated_gaps={len(prop_gaps)}, "
        f"PLAN_AUDIT={gate_info['plan_audit_marker']}, "
        f"ALLOW_EXECUTION={'true' if gate_ok else 'false'}, "
        f"PROGRESS_FILE={progress_file}, PROGRESS_STATE={prog_msg}"
    )
    if not gate_ok:
        print(f"NOTE: execution gate closed: {gate_reason}")
    return 0


def cmd_next(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = load_tasks(ctx["tasks_file"])
    errors = validate_tasks_data(tasks, plan_dir, check_files=False)
    if errors:
        print(f"ERROR: tasks.json invalid ({len(errors)} errors). Run 'progress.py validate'.", file=sys.stderr)
        return 1

    gate_ok, gate_reason, gate_info = check_plan_gate(plan_dir)
    progress = load_progress(progress_file)
    direct_gaps, open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)

    active_wts = count_active_worktrees(state_dir)
    mig_lock_busy = check_migration_lock_busy(state_dir)
    running_tasks = [
        t for t in tasks if task_status(progress, t["id"]) in ACTIVE_STATUSES
    ]
    active_mig_owners = [
        t["id"]
        for t in running_tasks
        if bool((progress.get("tasks") or {}).get(t["id"], {}).get("migration_lane"))
        or bool(t.get("touches_migrations"))
    ]
    blocked_tasks = [
        t["id"] for t in tasks if task_status(progress, t["id"]) in ("BLOCKED", "ENVIRONMENT")
    ]

    print(f"STATE_DIR={state_dir}")
    print(f"PROGRESS_FILE={progress_file}")
    print(f"PLAN_AUDIT={gate_info['plan_audit_marker']}")
    print(f"ALLOW_EXECUTION={'true' if gate_ok else 'false'}")
    print(f"ACTIVE_WORKTREES={len(active_wts)}/{MAX_SLOTS} ({','.join(active_wts) if active_wts else 'none'})")
    print(
        f"MIGRATION_LOCK={'BUSY' if (mig_lock_busy or active_mig_owners) else 'FREE'}"
        + (f" ({','.join(active_mig_owners)})" if active_mig_owners else "")
    )
    print(f"PARKED_PLAN_GAP={len(direct_gaps) + len(prop_gaps)} (direct={len(direct_gaps)}, descendants={len(prop_gaps)})")

    if not gate_ok:
        print(f"STOP=PLAN_AUDIT_NOT_GREEN ({gate_reason})")
        if args.strict:
            return 2
        return 0

    if blocked_tasks:
        print(f"STOP=BLOCKED_TASKS:{','.join(sorted(blocked_tasks))}")
        for tid in sorted(blocked_tasks):
            entry = progress["tasks"].get(tid, {})
            print(f"  {task_status(progress, tid)} {tid}: {entry.get('reason') or entry.get('blocked_reason', '')}")

    in_flight = [t for t in tasks if task_status(progress, t["id"]) in ACTIVE_STATUSES]
    if in_flight:
        print("IN_FLIGHT:")
        for t in in_flight:
            tid = t["id"]
            st = task_status(progress, tid)
            entry = progress["tasks"].get(tid, {})
            wt = entry.get("worktree") or str(state_dir / "worktrees" / (entry.get("slot") or tid))
            print(f"  [{tid}] {st} worktree={wt}")

    unaccepted = [t for t in tasks if task_status(progress, t["id"]) != "ACCEPTED"]
    if not unaccepted:
        print("NEXT=ALL_ACCEPTED")
        return 0

    active_slot_names = {
        str((progress.get("tasks") or {}).get(t["id"], {}).get("slot", ""))
        for t in running_tasks
        if (progress.get("tasks") or {}).get(t["id"], {}).get("slot")
    }
    used_slots = len(set(active_wts) | active_slot_names)
    free_slots = max(0, MAX_SLOTS - used_slots)
    available_slots = [s for s in ("a", "b") if s not in active_slot_names]
    active_write_sets: list[tuple[str, list[str]]] = [
        (t["id"], list(t.get("writeSet") or [])) for t in running_tasks
    ]

    ready_cmds: list[str] = []
    waiting_reasons: list[str] = []
    parked_lines: list[str] = []

    for t in sorted(unaccepted, key=lambda x: (x["wave"], x["id"])):
        tid = t["id"]
        st = task_status(progress, tid)
        if st in ACTIVE_STATUSES or st in ("BLOCKED", "ENVIRONMENT"):
            continue
        if tid in direct_gaps:
            qs = "; ".join(open_qs.get(tid, [])[:2])
            parked_lines.append(f"  {tid}: PLAN_GAP ({direct_gaps[tid]}{' | ' + qs if qs else ''})")
            continue
        if tid in prop_gaps:
            parked_lines.append(f"  {tid}: PLAN_GAP (ancestor {prop_gaps[tid]})")
            continue
        if st == "PLAN_GAP":
            parked_lines.append(f"  {tid}: PLAN_GAP (state)")
            continue
        missing_after = [d for d in (t.get("after") or []) if task_status(progress, d) != "ACCEPTED"]
        if missing_after:
            waiting_reasons.append(f"{tid}: waiting for after={','.join(missing_after)}")
            continue
        missing_int = [d for d in (t.get("integrationAfter") or []) if task_status(progress, d) != "ACCEPTED"]
        if missing_int:
            waiting_reasons.append(f"{tid}: integrationAfter pending={','.join(missing_int)}")
            continue
        if t.get("touches_migrations") and (mig_lock_busy or active_mig_owners):
            waiting_reasons.append(f"{tid}: migration lane busy")
            continue
        ws = list(t.get("writeSet") or [])
        conflict = None
        for other_id, other_ws in active_write_sets:
            ov, detail = writesets_overlap(ws, other_ws)
            if ov:
                conflict = f"{other_id} ({detail})"
                break
        if conflict:
            waiting_reasons.append(f"{tid}: writeSet conflict with {conflict}")
            continue
        if free_slots <= 0 or not available_slots:
            waiting_reasons.append(f"{tid}: slot limit {MAX_SLOTS}/{MAX_SLOTS} reached")
            continue

        slot = available_slots.pop(0)
        free_slots -= 1
        active_write_sets.append((tid, ws))
        if t.get("touches_migrations"):
            mig_lock_busy = True
            active_mig_owners.append(tid)
        card_path = str(PLAN_REL_DIR / t["file"])
        exec_model = t["executor"]["model"]
        ready_cmds.append(
            f"scripts/supervisor/run-slice.sh --slice {tid} --slot {slot} "
            f"--card {card_path} --executor {exec_model}"
        )

    if ready_cmds:
        print("READY:")
        for cmd in ready_cmds:
            print(f"  {cmd}")
    if waiting_reasons and args.verbose:
        print("WAITING:")
        for r in waiting_reasons:
            print(f"  {r}")
    if parked_lines and args.verbose:
        print("PARKED:")
        for p in parked_lines:
            print(p)
    if not ready_cmds and not in_flight:
        print("NEXT=WAIT" if waiting_reasons else "NEXT=ALL_PARKED_OR_BLOCKED")
    return 0


def cmd_claim(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = load_tasks(ctx["tasks_file"])
    by_id = {t["id"]: t for t in tasks}
    if args.id not in by_id:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    task = by_id[args.id]

    gate_ok, gate_reason, _ = check_plan_gate(plan_dir)
    if not gate_ok:
        print(f"STATUS=PLAN_GAP\nREASON={gate_reason}", file=sys.stderr)
        return 2

    direct_gaps, _open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)
    if args.id in direct_gaps:
        print(f"STATUS=PLAN_GAP\nREASON={direct_gaps[args.id]}", file=sys.stderr)
        return 2
    if args.id in prop_gaps:
        print(f"STATUS=PLAN_GAP\nREASON=blocked by PLAN_GAP ancestor {prop_gaps[args.id]}", file=sys.stderr)
        return 2

    with state_lock(state_dir):
        progress = load_progress(progress_file)
        cur_status = task_status(progress, args.id)
        if cur_status in TERMINAL_BLOCK_STATUSES and not args.allow_retry:
            print(f"STATUS={cur_status}\nREASON={args.id} is already terminally {cur_status}", file=sys.stderr)
            return 2

        missing_after = [d for d in (task.get("after") or []) if task_status(progress, d) != "ACCEPTED"]
        if missing_after:
            print(f"STATUS=BLOCKED\nREASON=unmet after dependencies: {','.join(missing_after)}", file=sys.stderr)
            return 1

        active = [
            t for t in tasks
            if t["id"] != args.id and task_status(progress, t["id"]) in ACTIVE_STATUSES
        ]
        if len(active) >= MAX_SLOTS:
            print(f"STATUS=BLOCKED\nREASON=slot limit {MAX_SLOTS}/{MAX_SLOTS} reached", file=sys.stderr)
            return 1

        used_slots = {
            str(progress["tasks"].get(t["id"], {}).get("slot", ""))
            for t in active
        }
        if args.slot in used_slots:
            print(f"STATUS=BLOCKED\nREASON=slot {args.slot} already in use", file=sys.stderr)
            return 1

        if task.get("touches_migrations"):
            for other in active:
                if other.get("touches_migrations"):
                    print(f"STATUS=BLOCKED\nREASON=migration lane busy by {other['id']}", file=sys.stderr)
                    return 1

        ws = list(task.get("writeSet") or [])
        for other in active:
            ov, detail = writesets_overlap(ws, list(other.get("writeSet") or []))
            if ov:
                print(
                    f"STATUS=BLOCKED\nREASON=writeSet overlap with active {other['id']} ({detail})",
                    file=sys.stderr,
                )
                return 1

        entry = ensure_entry(progress, args.id)
        entry.update(
            {
                "status": "RUNNING",
                "slot": args.slot,
                "branch": args.branch,
                "worktree": args.worktree,
                "round": args.round,
                "pid": args.pid,
                "started_at": utc_now_iso(),
                "migration_lane": bool(task.get("touches_migrations")),
            }
        )
        entry.pop("reason", None)
        entry.pop("blocked_reason", None)
        save_progress(progress_file, progress)

    print(f"OK: claimed {args.id} slot={args.slot} round={args.round}")
    return 0


def resolve_effective_status(
    worker_status: str | None,
    process_exit_code: int,
    base_sha: str | None,
    candidate_sha: str | None,
    gate_status: str | None,
) -> tuple[str, str]:
    """Semantic STATUS always overrides process exit code."""
    raw = (worker_status or "").strip().upper()
    if not raw:
        return "BLOCKED", f"missing semantic STATUS (process_exit_code={process_exit_code})"
    if raw in TERMINAL_BLOCK_STATUSES:
        return raw, f"worker semantic STATUS={raw} (process_exit_code={process_exit_code})"
    if raw == "WAITING_FOR_CARD":
        return "WAITING_FOR_CARD", "missing new_test_files on candidate worktree"
    if raw == "OK":
        if process_exit_code != 0:
            return "BLOCKED", f"STATUS=OK contradicted by process_exit_code={process_exit_code}"
        if not candidate_sha or not SHA_RE.match(candidate_sha):
            return "BLOCKED", f"STATUS=OK requires valid 40-char candidate_sha, got {candidate_sha!r}"
        if base_sha and candidate_sha == base_sha:
            return "BLOCKED", "STATUS=OK without a new commit (candidate_sha == base_sha)"
        if gate_status is not None and gate_status.upper() != "OK":
            return "GATE_FAILED", f"gate_status={gate_status}"
        return "REVIEW", "worker STATUS=OK with new commit"
    return "BLOCKED", f"unknown semantic STATUS={raw!r}"


def cmd_record(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1

    eff_status, eff_reason = resolve_effective_status(
        worker_status=args.worker_status,
        process_exit_code=args.exit_code,
        base_sha=args.base_sha,
        candidate_sha=args.candidate_sha,
        gate_status=args.gate_status,
    )
    if args.status_override:
        ov = normalize_status(args.status_override)
        # Never allow overriding a semantic block/gap/environment into OK/ACCEPTED/REVIEW.
        if eff_status in TERMINAL_BLOCK_STATUSES and ov not in TERMINAL_BLOCK_STATUSES:
            print(
                f"ERROR: refusing to override semantic {eff_status} with {ov}",
                file=sys.stderr,
            )
            return 1
        eff_status = ov

    reason = args.reason or eff_reason
    record_item = {
        "at": utc_now_iso(),
        "worker_status": args.worker_status or "",
        "process_exit_code": args.exit_code,
        "effective_status": eff_status,
        "candidate_sha": args.candidate_sha or "",
        "base_sha": args.base_sha or "",
        "round": args.round,
        "reason": reason,
        "rca_class": args.rca_class or "",
        "impact_inventory": args.impact_inventory or "",
        "receipt": args.receipt or "",
    }

    with state_lock(state_dir):
        progress = load_progress(progress_file)
        entry = ensure_entry(progress, args.id)
        entry["status"] = eff_status
        entry["worker_status"] = record_item["worker_status"]
        entry["process_exit_code"] = record_item["process_exit_code"]
        entry["round"] = args.round
        entry["reason"] = reason
        if args.candidate_sha:
            entry["candidate_sha"] = args.candidate_sha
        if args.rca_class:
            entry["rca_class"] = args.rca_class
        if args.impact_inventory:
            entry["impact_inventory"] = args.impact_inventory
        if args.receipt:
            entry["receipt"] = args.receipt
        if eff_status in TERMINAL_BLOCK_STATUSES:
            entry["blocked_reason"] = reason
            entry["blocked_at"] = utc_now_iso()
            entry["migration_lane"] = False
            entry.pop("slot", None)
            entry.pop("pid", None)
        entry.setdefault("history", []).append(record_item)
        save_progress(progress_file, progress)

    print(f"OK: recorded {args.id} status={eff_status} round={args.round}")
    return 0


def cmd_set_state(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    state_dir: Path = ctx["state_dir"]
    progress_file: Path = ctx["progress_file"]
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    new_status = normalize_status(args.status, default="")
    if new_status not in VALID_STATUSES:
        print(f"ERROR: invalid status {args.status!r}", file=sys.stderr)
        return 1
    if args.rca_class and args.rca_class not in VALID_RCA_CLASSES:
        print(f"ERROR: invalid rca-class {args.rca_class!r}", file=sys.stderr)
        return 1

    with state_lock(state_dir):
        progress = load_progress(progress_file)
        entry = ensure_entry(progress, args.id)
        entry["status"] = new_status
        entry["updated_at"] = utc_now_iso()
        if args.reason is not None:
            entry["reason"] = args.reason
            if new_status in TERMINAL_BLOCK_STATUSES:
                entry["blocked_reason"] = args.reason
        if args.sha:
            if not SHA_RE.match(args.sha):
                print(f"ERROR: --sha must be 40-char hex, got {args.sha!r}", file=sys.stderr)
                return 1
            entry["candidate_sha"] = args.sha
            if new_status == "ACCEPTED":
                entry["merged_sha"] = args.sha
                entry["accepted_at"] = utc_now_iso()
        if args.round is not None:
            entry["round"] = args.round
        if args.rca_class:
            entry["rca_class"] = args.rca_class
        if new_status in ("ACCEPTED", *TERMINAL_BLOCK_STATUSES):
            entry["migration_lane"] = False
            entry.pop("slot", None)
            entry.pop("pid", None)
        save_progress(progress_file, progress)

    print(f"OK: {args.id} -> {new_status}")
    return 0


def cmd_check_preflight(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    plan_dir: Path = ctx["plan_dir"]
    tasks = load_tasks(ctx["tasks_file"])
    by_id = {t["id"]: t for t in tasks}
    if args.id not in by_id:
        print(f"STATUS=PLAN_GAP\nREASON=unknown slice id {args.id}", file=sys.stderr)
        return 2
    task = by_id[args.id]

    if not args.skip_plan_gate:
        gate_ok, gate_reason, _ = check_plan_gate(plan_dir)
        if not gate_ok:
            print(f"STATUS=PLAN_GAP\nREASON={gate_reason}", file=sys.stderr)
            return 2

    direct_gaps, open_qs, prop_gaps = compute_inventory_gap_map(plan_dir, tasks)
    if args.id in direct_gaps:
        qs = "; ".join(open_qs.get(args.id, []))
        print(f"STATUS=PLAN_GAP\nREASON={direct_gaps[args.id]}{' | ' + qs if qs else ''}", file=sys.stderr)
        return 2
    if args.id in prop_gaps:
        print(f"STATUS=PLAN_GAP\nREASON=blocked by PLAN_GAP ancestor {prop_gaps[args.id]}", file=sys.stderr)
        return 2

    card_path = plan_dir / task["file"]
    if not card_path.is_file():
        print(f"STATUS=PLAN_GAP\nREASON=missing card {card_path}", file=sys.stderr)
        return 2
    for mat in task.get("materials") or []:
        if not (plan_dir / mat).exists():
            print(f"STATUS=PLAN_GAP\nREASON=missing material {mat}", file=sys.stderr)
            return 2
    print(f"OK: preflight GREEN for {args.id}")
    return 0


def cmd_start(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    task = tasks[args.id]
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry.update(
            {
                "status": "RUNNING",
                "slot": args.slot,
                "branch": args.branch,
                "worktree": args.worktree,
                "started_at": utc_now_iso(),
                "pid": args.pid,
                "round": args.round,
                "migration_lane": bool(task.get("touches_migrations")),
            }
        )
        entry.pop("blocked_reason", None)
        save_progress(ctx["progress_file"], progress)
    print(f"OK: {args.id} -> RUNNING (slot={args.slot}, migration_lane={entry['migration_lane']})")
    return 0


def cmd_gate(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    receipt_path = Path(args.receipt).expanduser().resolve()
    if not receipt_path.is_file():
        print(f"ERROR: receipt file not found: {receipt_path}", file=sys.stderr)
        return 1
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry["gate_receipt"] = str(receipt_path)
        entry["gate_status"] = args.status
        entry["gated_at"] = utc_now_iso()
        if args.status == "OK":
            entry["status"] = "REVIEW"
        elif args.status == "WAITING_FOR_CARD":
            entry["status"] = "WAITING_FOR_CARD"
        elif args.status == "FAIL":
            entry["status"] = "GATE_FAILED"
        elif args.status in ("PLAN_GAP", "ENVIRONMENT", "BLOCKED"):
            entry["status"] = args.status
            entry["blocked_reason"] = f"gate status={args.status}"
            entry["migration_lane"] = False
            entry.pop("slot", None)
            entry.pop("pid", None)
        save_progress(ctx["progress_file"], progress)
    print(f"OK: {args.id} gate={args.status} status={entry['status']}")
    return 0


def cmd_review(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    receipt_path = Path(args.receipt).expanduser().resolve()
    if not receipt_path.is_file():
        print(f"ERROR: review receipt not found: {receipt_path}", file=sys.stderr)
        return 1
    receipt = load_json(receipt_path)
    errors: list[str] = []
    if receipt.get("verdict") != "APPROVED":
        errors.append(f"verdict={receipt.get('verdict')!r}")
    if receipt.get("blockers") != 0 or receipt.get("majors") != 0:
        errors.append(f"blockers={receipt.get('blockers')!r}, majors={receipt.get('majors')!r}")
    if not SHA_RE.match(str(receipt.get("candidate_sha", ""))):
        errors.append(f"invalid candidate_sha={receipt.get('candidate_sha')!r}")
    if not receipt.get("executor_family") or receipt.get("executor_family") == receipt.get("reviewer_family"):
        errors.append("executor_family must differ from reviewer_family")
    if errors:
        print(f"ERROR: review receipt rejected for {args.id}: " + "; ".join(errors), file=sys.stderr)
        return 1
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry["review_receipt"] = str(receipt_path)
        entry["review_candidate_sha"] = receipt["candidate_sha"]
        entry["reviewed_at"] = utc_now_iso()
        entry["status"] = "REVIEW"
        save_progress(ctx["progress_file"], progress)
    print(f"OK: {args.id} -> REVIEW (APPROVED, sha={receipt['candidate_sha']})")
    return 0


def cmd_accept(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    if not SHA_RE.match(args.sha):
        print(f"ERROR: --sha must be 40-char hex commit SHA, got {args.sha!r}", file=sys.stderr)
        return 1
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry["status"] = "ACCEPTED"
        entry["merged_sha"] = args.sha
        entry["candidate_sha"] = args.sha
        entry["accepted_at"] = utc_now_iso()
        entry["migration_lane"] = False
        entry.pop("pid", None)
        entry.pop("slot", None)
        entry.pop("blocked_reason", None)
        save_progress(ctx["progress_file"], progress)
    print(f"OK: {args.id} -> ACCEPTED (sha={args.sha})")
    return 0


def cmd_block(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    target_status = normalize_status(args.status, default="BLOCKED")
    if target_status not in TERMINAL_BLOCK_STATUSES:
        target_status = "BLOCKED"
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry["status"] = target_status
        entry["reason"] = args.reason
        entry["blocked_reason"] = args.reason
        entry["blocked_at"] = utc_now_iso()
        entry["migration_lane"] = False
        entry.pop("slot", None)
        entry.pop("pid", None)
        save_progress(ctx["progress_file"], progress)
    print(f"OK: {args.id} -> {target_status} ({args.reason})")
    return 0


def cmd_note(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    with state_lock(ctx["state_dir"]):
        progress = load_progress(ctx["progress_file"])
        entry = ensure_entry(progress, args.id)
        entry.setdefault("notes", []).append({"at": utc_now_iso(), "text": args.text})
        save_progress(ctx["progress_file"], progress)
    print(f"OK: note recorded for {args.id}")
    return 0


def cmd_get(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    value: Any = tasks[args.id]
    if args.field:
        for part in args.field.split("."):
            if isinstance(value, dict) and part in value:
                value = value[part]
            else:
                value = None
                break
    if value is None:
        return 0
    if isinstance(value, bool):
        print("true" if value else "false")
    elif isinstance(value, (int, float, str)):
        print(value)
    else:
        print(json.dumps(value, ensure_ascii=False))
    return 0


def collect_changed_files(worktree: Path, base: str, include_worktree: bool) -> list[str]:
    files: set[str] = set()
    out = subprocess.check_output(
        ["git", "-C", str(worktree), "diff", "--name-only", f"{base}...HEAD"],
        text=True,
    )
    for line in out.splitlines():
        if line.strip():
            files.add(normalize_pattern(line))
    if include_worktree:
        st = subprocess.check_output(
            ["git", "-C", str(worktree), "status", "--porcelain", "-uall"],
            text=True,
        )
        for line in st.splitlines():
            if len(line) >= 4:
                path_part = line[3:].strip()
                if " -> " in path_part:
                    path_part = path_part.split(" -> ", 1)[1].strip()
                if path_part:
                    files.add(normalize_pattern(path_part))
    return sorted(files)


def cmd_check_writeset(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    task = tasks[args.id]
    write_set: list[str] = list(task.get("writeSet") or [])
    forbidden_set: list[str] = list(task.get("forbiddenSet") or [])
    worktree = Path(args.worktree).expanduser().resolve()
    changed = collect_changed_files(worktree, args.base, args.include_worktree)

    violations: list[str] = []
    for rel in changed:
        if is_forbidden_path(rel, forbidden_set):
            violations.append(f"FORBIDDEN_PATH: {rel}")
            continue
        if not is_docker_path_allowed(rel, write_set):
            violations.append(f"FORBIDDEN_DOCKER: {rel}")
            continue
        if not any(path_matches_pattern(rel, pat) for pat in write_set):
            violations.append(f"OUT_OF_WRITESET: {rel}")

    if violations:
        print(f"WRITESET VIOLATION for {args.id}:", file=sys.stderr)
        for v in violations:
            print(f"  - {v}", file=sys.stderr)
        return 1
    print(f"OK: {len(changed)} changed file(s) within writeSet for {args.id}")
    return 0


def cmd_check_new_tests(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    worktree = Path(args.worktree).expanduser().resolve()
    missing: list[str] = []
    for rel in tasks[args.id].get("new_test_files") or []:
        rel_norm = normalize_pattern(rel)
        rc = subprocess.run(
            ["git", "-C", str(worktree), "cat-file", "-e", f"HEAD:{rel_norm}"],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            check=False,
        ).returncode
        if rc != 0:
            missing.append(rel)
    if missing:
        print("MISSING_NEW_TEST_FILES:", file=sys.stderr)
        for rel in missing:
            print(f"  - {rel}", file=sys.stderr)
        return 2
    print("OK: all new_test_files present")
    return 0


def cmd_check_integration_after(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = {t["id"]: t for t in load_tasks(ctx["tasks_file"])}
    if args.id not in tasks:
        print(f"ERROR: unknown slice id {args.id}", file=sys.stderr)
        return 1
    progress = load_progress(ctx["progress_file"])
    missing = [
        dep for dep in (tasks[args.id].get("integrationAfter") or [])
        if task_status(progress, dep) != "ACCEPTED"
    ]
    if missing:
        print(f"MISSING_INTEGRATION_AFTER: {', '.join(missing)}", file=sys.stderr)
        return 1
    print("OK: integrationAfter satisfied")
    return 0


def cmd_status(args: argparse.Namespace, ctx: dict[str, Any]) -> int:
    tasks = load_tasks(ctx["tasks_file"])
    progress = load_progress(ctx["progress_file"])
    counts: dict[str, int] = {}
    for t in tasks:
        st = task_status(progress, t["id"])
        counts[st] = counts.get(st, 0) + 1
    summary = " ".join(f"{k}={counts[k]}" for k in sorted(counts))
    print(f"TOTAL={len(tasks)} {summary}")
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description="Agelto procurement-intelligence supervisor state machine")
    sub = parser.add_subparsers(dest="command", required=True)

    p_init = sub.add_parser("init", help="Initialize progress.json outside git repo")
    p_init.add_argument("--force", action="store_true")

    p_mig = sub.add_parser("migrate", help="Archive legacy 27/37-card progress.json and migrate to 56-card DAG")
    p_mig.add_argument("--archive-receipts", action="store_true", default=True)

    p_val = sub.add_parser("validate", help="Validate tasks.json DAG, cards, inventories, and writeSet collisions")
    p_val.add_argument("--strict-progress", action="store_true")

    p_next = sub.add_parser("next", help="Show next runnable GREEN slices respecting PLAN_STATE, slots, and lanes")
    p_next.add_argument("--strict", action="store_true")
    p_next.add_argument("--verbose", action="store_true")

    p_claim = sub.add_parser("claim", help="Atomically claim a GREEN slice and slot under flock")
    p_claim.add_argument("id")
    p_claim.add_argument("--slot", choices=("a", "b"), required=True)
    p_claim.add_argument("--branch", required=True)
    p_claim.add_argument("--worktree", required=True)
    p_claim.add_argument("--round", type=int, choices=(1, 2), default=1)
    p_claim.add_argument("--pid", type=int, default=None)
    p_claim.add_argument("--allow-retry", action="store_true")

    p_rec = sub.add_parser("record", help="Atomically record worker result with semantic STATUS priority")
    p_rec.add_argument("id")
    p_rec.add_argument("--worker-status", default="")
    p_rec.add_argument("--exit-code", type=int, required=True)
    p_rec.add_argument("--base-sha", default="")
    p_rec.add_argument("--candidate-sha", default="")
    p_rec.add_argument("--gate-status", default=None)
    p_rec.add_argument("--status-override", default=None)
    p_rec.add_argument("--round", type=int, choices=(1, 2), default=1)
    p_rec.add_argument("--reason", default="")
    p_rec.add_argument("--rca-class", choices=sorted(VALID_RCA_CLASSES), default=None)
    p_rec.add_argument("--impact-inventory", default="")
    p_rec.add_argument("--receipt", default="")

    p_set = sub.add_parser("set-state", help="Atomically set task state under flock")
    p_set.add_argument("id")
    p_set.add_argument("--status", required=True)
    p_set.add_argument("--reason", default=None)
    p_set.add_argument("--sha", default=None)
    p_set.add_argument("--round", type=int, choices=(1, 2), default=None)
    p_set.add_argument("--rca-class", choices=sorted(VALID_RCA_CLASSES), default=None)

    sub.add_parser("status", help="Show compact status counts")

    p_pf = sub.add_parser("check-preflight", help="Verify PLAN_STATE, PLAN_AUDIT=GREEN, and GREEN inventory")
    p_pf.add_argument("id")
    p_pf.add_argument("--skip-plan-gate", action="store_true")

    p_start = sub.add_parser("start", help="Mark task as RUNNING with slot lease")
    p_start.add_argument("id")
    p_start.add_argument("--slot", choices=("a", "b"), required=True)
    p_start.add_argument("--branch", required=True)
    p_start.add_argument("--worktree", required=True)
    p_start.add_argument("--pid", type=int, default=None)
    p_start.add_argument("--round", type=int, choices=(1, 2), default=1)

    p_gate = sub.add_parser("gate", help="Record rig-gate receipt and status")
    p_gate.add_argument("id")
    p_gate.add_argument("--receipt", required=True)
    p_gate.add_argument(
        "--status",
        choices=("OK", "WAITING_FOR_CARD", "FAIL", "BLOCKED", "PLAN_GAP", "ENVIRONMENT"),
        required=True,
    )

    p_review = sub.add_parser("review", help="Validate and record cross-family review receipt")
    p_review.add_argument("id")
    p_review.add_argument("--receipt", required=True)

    p_accept = sub.add_parser("accept", help="Mark task as ACCEPTED on pi/integration")
    p_accept.add_argument("id")
    p_accept.add_argument("--sha", required=True)

    p_block = sub.add_parser("block", help="Mark task terminally BLOCKED/PLAN_GAP/ENVIRONMENT")
    p_block.add_argument("id")
    p_block.add_argument("--reason", required=True)
    p_block.add_argument("--status", choices=sorted(TERMINAL_BLOCK_STATUSES), default="BLOCKED")

    p_note = sub.add_parser("note", help="Append note to task")
    p_note.add_argument("id")
    p_note.add_argument("--text", required=True)

    p_get = sub.add_parser("get", help="Read task JSON or dotted field from tasks.json")
    p_get.add_argument("id")
    p_get.add_argument("--field", default=None)

    p_ws = sub.add_parser("check-writeset", help="Verify git diff matches writeSet and forbiddenSet")
    p_ws.add_argument("id")
    p_ws.add_argument("--worktree", required=True)
    p_ws.add_argument("--base", default="pi/integration")
    p_ws.add_argument("--include-worktree", action="store_true")

    p_nt = sub.add_parser("check-new-tests", help="Verify all new_test_files exist in worktree")
    p_nt.add_argument("id")
    p_nt.add_argument("--worktree", required=True)

    p_ia = sub.add_parser("check-integration-after", help="Verify integrationAfter dependencies are accepted")
    p_ia.add_argument("id")

    return parser


def main(argv: list[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)

    repo_root = detect_repo_root()
    main_checkout = detect_main_checkout(repo_root)
    state_dir = get_state_dir()
    plan_dir = resolve_plan_dir(repo_root, main_checkout)
    tasks_file = resolve_tasks_file(plan_dir)
    progress_file = resolve_progress_file(state_dir, repo_root, main_checkout)

    ctx = {
        "repo_root": repo_root,
        "main_checkout": main_checkout,
        "state_dir": state_dir,
        "plan_dir": plan_dir,
        "tasks_file": tasks_file,
        "progress_file": progress_file,
    }

    dispatch = {
        "init": cmd_init,
        "migrate": cmd_migrate,
        "validate": cmd_validate,
        "next": cmd_next,
        "claim": cmd_claim,
        "record": cmd_record,
        "set-state": cmd_set_state,
        "status": cmd_status,
        "check-preflight": cmd_check_preflight,
        "start": cmd_start,
        "gate": cmd_gate,
        "review": cmd_review,
        "accept": cmd_accept,
        "block": cmd_block,
        "note": cmd_note,
        "get": cmd_get,
        "check-writeset": cmd_check_writeset,
        "check-new-tests": cmd_check_new_tests,
        "check-integration-after": cmd_check_integration_after,
    }
    try:
        return dispatch[args.command](args, ctx)
    except Exception as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
