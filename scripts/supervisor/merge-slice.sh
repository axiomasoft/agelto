#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROGRESS_PY="${SCRIPT_DIR}/progress.py"
STATE_DIR="${SUPERVISOR_STATE_DIR:-${AGELTO_SUPERVISOR_STATE:-${HOME}/.local/state/agelto-supervisor}}"
MAIN_CHECKOUT="${AGELTO_MAIN_CHECKOUT:-$(git rev-parse --show-toplevel 2>/dev/null || pwd)}"
PLAN_DIR="${SUPERVISOR_PLAN_DIR:-${MAIN_CHECKOUT}/backlog/plans/procurement-intelligence}"
INTEGRATION_DIR="${STATE_DIR}/integration"
WORKTREES_DIR="${STATE_DIR}/worktrees"
RECEIPTS_DIR="${STATE_DIR}/receipts"
LOGS_DIR="${STATE_DIR}/logs"

SLICE=""
WORKTREE=""

emit_result() {
  printf 'STATUS=%s\nSLICE=%s\nSHA=%s\nRECEIPT=%s\nNEXT=%s\n' \
    "$1" "$2" "$3" "$4" "$5"
}

write_merge_receipt() {
  local status="$1"
  local sha="$2"
  local reason="$3"
  python3 - "$RECEIPT_FILE" "$SLICE" "$status" "$sha" "$reason" "$LOG_FILE" <<'PY'
import datetime as dt, json, os, sys, tempfile
path, slice_id, status, sha, reason, log_path = sys.argv[1:]
payload = {
    "slice": slice_id,
    "status": status,
    "merged_sha": sha if status == "OK" else None,
    "candidate_sha": sha,
    "reason": reason,
    "log_path": log_path,
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".merge.", suffix=".tmp", dir=os.path.dirname(path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, path)
PY
}

ff_only_merge_to_pi_integration() {
  local integration_abs="$1"
  local worktree_abs="$2"
  local branch="$3"
  local head_sha="$4"

  # Idempotent: already merged into pi/integration.
  if git -C "$integration_abs" merge-base --is-ancestor "$head_sha" HEAD 2>/dev/null; then
    echo "=== Already merged ${head_sha} into pi/integration (idempotent no-op) ===" >>"$LOG_FILE"
    MERGED_SHA="$(git -C "$integration_abs" rev-parse HEAD)"
    return 0
  fi

  local int_sha
  int_sha="$(git -C "$integration_abs" rev-parse HEAD)"
  if ! git -C "$worktree_abs" merge-base --is-ancestor "$int_sha" HEAD; then
    echo "=== Rebase ${branch} onto pi/integration (${int_sha}) ===" >>"$LOG_FILE"
    if ! git -C "$worktree_abs" rebase pi/integration >>"$LOG_FILE" 2>&1; then
      git -C "$worktree_abs" rebase --abort >>"$LOG_FILE" 2>&1 || true
      write_merge_receipt "BLOCKED" "$head_sha" "rebase conflict onto pi/integration"
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$RECEIPT_FILE" "STOP: rebase conflict, inspect ${LOG_FILE}"
      return 1
    fi
    local new_sha
    new_sha="$(git -C "$worktree_abs" rev-parse HEAD)"
    if [[ "$new_sha" != "$head_sha" ]]; then
      write_merge_receipt "FAIL" "$new_sha" "rebase changed SHA; re-run rig-gate --level l1"
      emit_result "FAIL" "$SLICE" "$new_sha" "$RECEIPT_FILE" "scripts/supervisor/rig-gate.sh --slice ${SLICE} --worktree ${worktree_abs} --level l1"
      return 1
    fi
  fi

  if ! git -C "$integration_abs" merge --ff-only "$branch" >>"$LOG_FILE" 2>&1; then
    write_merge_receipt "BLOCKED" "$head_sha" "ff-only merge failed"
    emit_result "BLOCKED" "$SLICE" "$head_sha" "$RECEIPT_FILE" "STOP: git merge --ff-only ${branch} failed, inspect ${LOG_FILE}"
    return 1
  fi
  MERGED_SHA="$(git -C "$integration_abs" rev-parse HEAD)"
  return 0
}

usage() {
  echo "Usage: $0 --slice <id> --worktree <path>" >&2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slice) SLICE="${2:-}"; shift 2 ;;
    --worktree) WORKTREE="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

mkdir -p "$RECEIPTS_DIR" "$LOGS_DIR"
RECEIPT_FILE="${RECEIPTS_DIR}/${SLICE:-unknown}-merge-receipt.json"
LOG_FILE="${LOGS_DIR}/${SLICE:-unknown}-merge.log"

if [[ -z "$SLICE" || -z "$WORKTREE" ]]; then
  write_merge_receipt "BLOCKED" "0000000000000000000000000000000000000000" "missing --slice or --worktree"
  emit_result "BLOCKED" "${SLICE:-unknown}" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: missing --slice or --worktree"
  exit 1
fi

: >"$LOG_FILE"

WORKTREE_ABS="$(realpath "$WORKTREE")"
MAIN_ABS="$(realpath "$MAIN_CHECKOUT")"
INTEGRATION_ABS="$(realpath "$INTEGRATION_DIR")"
WORKTREES_ABS="$(realpath "$WORKTREES_DIR")"

if [[ "$WORKTREE_ABS" == "$MAIN_ABS" || "$INTEGRATION_ABS" == "$MAIN_ABS" ]]; then
  sha="$(git -C "$WORKTREE_ABS" rev-parse HEAD 2>/dev/null || echo "0000000000000000000000000000000000000000")"
  write_merge_receipt "BLOCKED" "$sha" "refusing to merge in main checkout"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: merge-slice.sh must never touch main checkout"
  exit 1
fi

BRANCH="pi/${SLICE}"
MERGE_LOCK_FILE="${STATE_DIR}/.repo-merge.lock"
touch "$MERGE_LOCK_FILE"
exec 7>"$MERGE_LOCK_FILE"
if ! flock -w 300 7; then
  sha="$(git -C "$WORKTREE_ABS" rev-parse HEAD 2>/dev/null || echo "0000000000000000000000000000000000000000")"
  write_merge_receipt "BLOCKED" "$sha" "merge lock timeout"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: timed out waiting for ${MERGE_LOCK_FILE}"
  exit 1
fi

HEAD_SHA="$(git -C "$WORKTREE_ABS" rev-parse HEAD)"

INT_BRANCH="$(git -C "$INTEGRATION_ABS" symbolic-ref --short HEAD 2>/dev/null || echo "")"
if [[ "$INT_BRANCH" != "pi/integration" ]]; then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "integration worktree not on pi/integration (${INT_BRANCH})"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: integration worktree not on pi/integration"
  exit 1
fi

# Idempotent fast-path: if already merged into pi/integration, confirm receipt and exit 0.
if git -C "$INTEGRATION_ABS" merge-base --is-ancestor "$HEAD_SHA" HEAD 2>/dev/null; then
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" accept "$SLICE" --sha "$HEAD_SHA" >>"$LOG_FILE" 2>&1 || true
  write_merge_receipt "OK" "$HEAD_SHA" "already merged into pi/integration (idempotent)"
  emit_result "OK" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "python3 scripts/supervisor/progress.py next"
  exit 0
fi

# 1. Re-check writeSet & forbiddenSet and ensure clean worktree.
if ! SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" check-writeset "$SLICE" --worktree "$WORKTREE_ABS" --base pi/integration --include-worktree >>"$LOG_FILE" 2>&1; then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "writeSet/forbiddenSet violation"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: writeSet/forbiddenSet violation, inspect ${LOG_FILE}"
  exit 1
fi

DIRTY_STATUS="$(git -C "$WORKTREE_ABS" status --porcelain -uall)"
if [[ -n "$DIRTY_STATUS" ]]; then
  printf 'Dirty worktree before merge:\n%s\n' "$DIRTY_STATUS" >>"$LOG_FILE"
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "dirty worktree before merge"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: uncommitted changes in worktree, inspect ${LOG_FILE}"
  exit 1
fi

# 2. Check migration timestamp collisions for migrations touched by this slice.
if ! python3 - "$WORKTREE_ABS" "pi/integration" >>"$LOG_FILE" 2>&1 <<'PY'
import os, re, subprocess, sys
wt, base = sys.argv[1], sys.argv[2]
changed = set(
    subprocess.check_output(["git", "-C", wt, "diff", "--name-only", f"{base}...HEAD"], text=True).splitlines()
)
pat = re.compile(r"^(\d{4}_\d{2}_\d{2}_\d{6})_")
errors = []
for rel in ("database/migrations", "database/migrations/intel"):
    d = os.path.join(wt, rel)
    if not os.path.isdir(d):
        continue
    seen = {}
    for name in sorted(os.listdir(d)):
        full = os.path.join(d, name)
        if not os.path.isfile(full):
            continue
        m = pat.match(name)
        if not m:
            continue
        ts = m.group(1)
        full_rel = f"{rel}/{name}"
        if ts in seen:
            if full_rel in changed or f"{rel}/{seen[ts]}" in changed:
                errors.append(f"{rel}: timestamp collision {ts} ({seen[ts]} vs {name})")
        else:
            seen[ts] = name
if errors:
    for e in errors:
        print(e)
    sys.exit(1)
PY
then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "migration timestamp collision"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: migration timestamp collision, inspect ${LOG_FILE}"
  exit 1
fi

# 3. Verify gate receipt (status == OK and candidate_sha == HEAD).
GATE_RECEIPT="${RECEIPTS_DIR}/${SLICE}-gate-receipt.json"
if [[ ! -f "$GATE_RECEIPT" ]]; then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "missing gate receipt"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: missing ${GATE_RECEIPT}"
  exit 1
fi
if ! python3 - "$GATE_RECEIPT" "$HEAD_SHA" >>"$LOG_FILE" 2>&1 <<'PY'
import json, sys
path, head_sha = sys.argv[1:]
data = json.load(open(path, encoding="utf-8"))
if data.get("status") != "OK":
    raise SystemExit(f"gate status={data.get('status')!r}")
if data.get("candidate_sha") != head_sha:
    raise SystemExit(f"gate candidate_sha={data.get('candidate_sha')} != HEAD={head_sha}")
PY
then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "invalid or stale gate receipt"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: invalid/stale gate receipt, inspect ${LOG_FILE}"
  exit 1
fi

# 4. Verify review receipt when review_gate != auto_gate.
REVIEW_GATE="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field review_gate)"
if [[ -n "$REVIEW_GATE" && "$REVIEW_GATE" != "auto_gate" ]]; then
  REVIEW_RECEIPT="${RECEIPTS_DIR}/${SLICE}-review-receipt.json"
  if [[ ! -f "$REVIEW_RECEIPT" ]]; then
    write_merge_receipt "BLOCKED" "$HEAD_SHA" "missing review receipt for ${REVIEW_GATE}"
    emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: missing ${REVIEW_RECEIPT}"
    exit 1
  fi
  if ! python3 - "$REVIEW_RECEIPT" "$HEAD_SHA" >>"$LOG_FILE" 2>&1 <<'PY'
import json, sys
path, head_sha = sys.argv[1:]
data = json.load(open(path, encoding="utf-8"))
if data.get("verdict") != "APPROVED":
    raise SystemExit(f"verdict={data.get('verdict')!r}")
if int(data.get("blockers", -1)) != 0 or int(data.get("majors", -1)) != 0:
    raise SystemExit(f"blockers={data.get('blockers')}, majors={data.get('majors')}")
if data.get("candidate_sha") != head_sha:
    raise SystemExit(f"review candidate_sha={data.get('candidate_sha')} != HEAD={head_sha}")
if not data.get("executor_family") or data.get("executor_family") == data.get("reviewer_family"):
    raise SystemExit("executor_family must differ from reviewer_family")
PY
  then
    write_merge_receipt "BLOCKED" "$HEAD_SHA" "invalid or stale review receipt"
    emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: invalid/stale review receipt, inspect ${LOG_FILE}"
    exit 1
  fi
fi

# 5. Check integrationAfter dependencies are accepted.
if ! SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" check-integration-after "$SLICE" >>"$LOG_FILE" 2>&1; then
  write_merge_receipt "BLOCKED" "$HEAD_SHA" "integrationAfter not yet accepted"
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: integrationAfter dependencies not accepted"
  exit 1
fi

MERGED_SHA=""
if ! ff_only_merge_to_pi_integration "$INTEGRATION_ABS" "$WORKTREE_ABS" "$BRANCH" "$HEAD_SHA"; then
  exit 1
fi

SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" accept "$SLICE" --sha "$MERGED_SHA" >>"$LOG_FILE" 2>&1

case "$WORKTREE_ABS" in
  "${WORKTREES_ABS}/"*)
    git -C "$MAIN_ABS" worktree remove "$WORKTREE_ABS" >>"$LOG_FILE" 2>&1 || true
    ;;
esac
git -C "$MAIN_ABS" branch -d "$BRANCH" >>"$LOG_FILE" 2>&1 || true

write_merge_receipt "OK" "$MERGED_SHA" "merged ff-only into pi/integration"
emit_result "OK" "$SLICE" "$MERGED_SHA" "$RECEIPT_FILE" "python3 scripts/supervisor/progress.py next"
