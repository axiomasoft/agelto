#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROGRESS_PY="${SCRIPT_DIR}/progress.py"
STATE_DIR="${SUPERVISOR_STATE_DIR:-${AGELTO_SUPERVISOR_STATE:-${HOME}/.local/state/agelto-supervisor}}"
MAIN_CHECKOUT="${AGELTO_MAIN_CHECKOUT:-$(git rev-parse --show-toplevel 2>/dev/null || pwd)}"
PLAN_DIR="${SUPERVISOR_PLAN_DIR:-${MAIN_CHECKOUT}/backlog/plans/procurement-intelligence}"
RECEIPTS_DIR="${STATE_DIR}/receipts"
LOGS_DIR="${STATE_DIR}/logs"

# Export global rig lock so rig.py serializes isolated test runs across worktrees.
export CORE_TEST_GLOBAL_LOCK="${STATE_DIR}/.rig.lock"

SLICE=""
WORKTREE=""
LEVEL="l0"
ROUND="1"

emit_result() {
  printf 'STATUS=%s\nSLICE=%s\nSHA=%s\nRECEIPT=%s\nNEXT=%s\n' \
    "$1" "$2" "$3" "$4" "$5"
}

write_gate_receipt() {
  local status="$1"
  local sha="$2"
  local cmds_json="$3"
  local codes_json="$4"
  local durs_json="$5"
  local junits_json="$6"
  local reason="$7"
  local end_ts dur
  end_ts="$(date +%s)"
  dur="$((end_ts - START_TS))"
  python3 - "$RECEIPT_FILE" "$SLICE" "$LEVEL" "$ROUND" "$status" "$sha" "$cmds_json" "$codes_json" "$durs_json" "$junits_json" "$dur" "$LOG_FILE" "$reason" "$CORE_TEST_GLOBAL_LOCK" <<'PY'
import datetime as dt, json, os, sys, tempfile
(
    path, slice_id, level, round_no, status, sha,
    cmds_raw, codes_raw, durs_raw, junits_raw, dur, log_path, reason, rig_lock
) = sys.argv[1:]
payload = {
    "slice": slice_id,
    "level": level,
    "round": int(round_no),
    "status": status,
    "worker_status": status,
    "process_exit_code": 0 if status == "OK" else 1,
    "candidate_sha": sha,
    "commands": json.loads(cmds_raw),
    "exit_codes": json.loads(codes_raw),
    "durations_sec": json.loads(durs_raw),
    "junit_paths": json.loads(junits_raw),
    "duration_sec": int(dur),
    "core_test_global_lock": rig_lock,
    "log_path": log_path,
    "reason": reason,
    "impact_inventory": "",
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".gate.", suffix=".tmp", dir=os.path.dirname(path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, path)
PY
}

run_gate_commands() {
  local cmds_json="$1"
  local failed="0"
  local cmd rc t0 t1
  while IFS= read -r cmd; do
    [[ -z "$cmd" ]] && continue
    echo "=== CMD: ${cmd} ===" >>"$LOG_FILE"
    t0="$(date +%s)"
    set +e
    (cd "$TOPLEVEL_ABS" && bash -lc "$cmd") >>"$LOG_FILE" 2>&1
    rc=$?
    set -e
    t1="$(date +%s)"
    echo "=== RC: ${rc} (${t1} - ${t0} = $((t1 - t0))s) ===" >>"$LOG_FILE"
    EXEC_CMDS+=("$cmd")
    EXEC_CODES+=("$rc")
    EXEC_DURS+=("$((t1 - t0))")
    if [[ "$rc" -ne 0 ]]; then
      failed="1"
      break
    fi
  done < <(python3 -c 'import json,sys; [print(c) for c in json.loads(sys.argv[1] or "[]")]' "$cmds_json")
  return "$failed"
}

run_one_cmd() {
  local cmd="$1"
  local rc t0 t1
  echo "=== CMD: ${cmd} ===" >>"$LOG_FILE"
  t0="$(date +%s)"
  set +e
  (cd "$TOPLEVEL_ABS" && bash -lc "$cmd") >>"$LOG_FILE" 2>&1
  rc=$?
  set -e
  t1="$(date +%s)"
  echo "=== RC: ${rc} ($((t1 - t0))s) ===" >>"$LOG_FILE"
  EXEC_CMDS+=("$cmd")
  EXEC_CODES+=("$rc")
  EXEC_DURS+=("$((t1 - t0))")
  return "$rc"
}

usage() {
  echo "Usage: $0 --slice <id> --worktree <path> [--level l0|l1] [--round 1|2]" >&2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slice) SLICE="${2:-}"; shift 2 ;;
    --worktree) WORKTREE="${2:-}"; shift 2 ;;
    --level) LEVEL="${2:-}"; shift 2 ;;
    --round) ROUND="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

mkdir -p "$RECEIPTS_DIR" "$LOGS_DIR"
RECEIPT_FILE="${RECEIPTS_DIR}/${SLICE:-unknown}-gate-receipt.json"
LOG_FILE="${LOGS_DIR}/${SLICE:-unknown}-gate-${LEVEL}.log"
START_TS="$(date +%s)"

if [[ -z "$SLICE" || -z "$WORKTREE" ]]; then
  write_gate_receipt "BLOCKED" "0000000000000000000000000000000000000000" "[]" "[]" "[]" "[]" "missing --slice or --worktree"
  emit_result "BLOCKED" "${SLICE:-unknown}" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: missing --slice or --worktree"
  exit 1
fi

if [[ "$LEVEL" != "l0" && "$LEVEL" != "l1" ]]; then
  write_gate_receipt "BLOCKED" "0000000000000000000000000000000000000000" "[]" "[]" "[]" "[]" "invalid --level: $LEVEL"
  emit_result "BLOCKED" "$SLICE" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: --level must be l0 or l1"
  exit 1
fi

WORKTREE_ABS="$(realpath "$WORKTREE")"
MAIN_ABS="$(realpath "$MAIN_CHECKOUT")"
TOPLEVEL="$(git -C "$WORKTREE_ABS" rev-parse --show-toplevel 2>/dev/null || echo "")"
if [[ -z "$TOPLEVEL" ]]; then
  write_gate_receipt "BLOCKED" "0000000000000000000000000000000000000000" "[]" "[]" "[]" "[]" "not a git worktree: $WORKTREE_ABS"
  emit_result "BLOCKED" "$SLICE" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: invalid git worktree"
  exit 1
fi
TOPLEVEL_ABS="$(realpath "$TOPLEVEL")"
if [[ "$TOPLEVEL_ABS" == "$MAIN_ABS" ]]; then
  sha="$(git -C "$TOPLEVEL_ABS" rev-parse HEAD 2>/dev/null || echo "0000000000000000000000000000000000000000")"
  write_gate_receipt "BLOCKED" "$sha" "[]" "[]" "[]" "[]" "refusing to run rig-gate in main checkout"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: rig-gate.sh cannot run in main checkout ${MAIN_ABS}"
  exit 1
fi

CANDIDATE_SHA="$(git -C "$TOPLEVEL_ABS" rev-parse HEAD)"
: >"$LOG_FILE"

# 1. Require clean worktree and verify writeSet/forbiddenSet against pi/integration.
if ! SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" check-writeset "$SLICE" --worktree "$TOPLEVEL_ABS" --base pi/integration --include-worktree >>"$LOG_FILE" 2>&1; then
  write_gate_receipt "BLOCKED" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "writeSet or forbiddenSet violation"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status BLOCKED >>"$LOG_FILE" 2>&1 || true
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: writeSet/forbiddenSet violation, inspect ${LOG_FILE}"
  exit 1
fi

DIRTY_STATUS="$(git -C "$TOPLEVEL_ABS" status --porcelain -uall)"
if [[ -n "$DIRTY_STATUS" ]]; then
  printf 'Dirty worktree before rig-gate:\n%s\n' "$DIRTY_STATUS" >>"$LOG_FILE"
  write_gate_receipt "BLOCKED" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "dirty worktree before rig-gate"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status BLOCKED >>"$LOG_FILE" 2>&1 || true
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: uncommitted changes in worktree, inspect ${LOG_FILE}"
  exit 1
fi

# 2. Check new_test_files BEFORE running any gate commands.
set +e
SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" check-new-tests "$SLICE" --worktree "$TOPLEVEL_ABS" >>"$LOG_FILE" 2>&1
NT_RC=$?
set -e
if [[ "$NT_RC" -eq 2 ]]; then
  write_gate_receipt "WAITING_FOR_CARD" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "missing planned new_test_files"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status WAITING_FOR_CARD >>"$LOG_FILE" 2>&1 || true
  emit_result "WAITING_FOR_CARD" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: missing new_test_files on candidate worktree"
  exit 2
elif [[ "$NT_RC" -ne 0 ]]; then
  write_gate_receipt "BLOCKED" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "check-new-tests error"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status BLOCKED >>"$LOG_FILE" 2>&1 || true
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: check-new-tests error, inspect ${LOG_FILE}"
  exit 1
fi

GATE_CMDS_JSON="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field gate_commands)"
REQUIRES_RIG="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field requires_rig)"
REQUIRES_RIG="${REQUIRES_RIG:-false}"
REVIEW_GATE="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field review_gate)"
REVIEW_GATE="${REVIEW_GATE:-auto_gate}"

# 3. Reject forbidden long suites on card-level gates.
FORBIDDEN_CHECK="$(python3 - "$GATE_CMDS_JSON" <<'PY'
import json, sys
forbidden = (
    "core-test-regression",
    "core-test-load",
    "core-test-faults",
    "core-test-e2e",
    "core-test-documents",
    "core-test-platforms",
    "core-test-ai",
    "core-quality",
)
for cmd in json.loads(sys.argv[1] or "[]"):
    for tok in forbidden:
        if tok in cmd:
            print(f"{tok} in: {cmd}")
            sys.exit(1)
PY
)" || {
  write_gate_receipt "BLOCKED" "$CANDIDATE_SHA" "$GATE_CMDS_JSON" "[]" "[]" "[]" "forbidden long suite on ${LEVEL}: ${FORBIDDEN_CHECK}"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status BLOCKED >>"$LOG_FILE" 2>&1 || true
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: forbidden long suite in gate_commands"
  exit 1
}

# 4. Require shellcheck explicitly if shellcheck is referenced (never silently skip).
NEEDS_SHELLCHECK="$(python3 - "$GATE_CMDS_JSON" <<'PY'
import json, sys
cmds = json.loads(sys.argv[1] or "[]")
print("1" if any("shellcheck" in c for c in cmds) else "0")
PY
)"
if [[ "$NEEDS_SHELLCHECK" == "1" ]] && ! command -v shellcheck >/dev/null 2>&1; then
  write_gate_receipt "ENVIRONMENT" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "missing required binary: shellcheck"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status ENVIRONMENT >>"$LOG_FILE" 2>&1 || true
  emit_result "ENVIRONMENT" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: install shellcheck on host before re-running gate"
  exit 3
fi

EXEC_CMDS=()
EXEC_CODES=()
EXEC_DURS=()
STATIC_FAILED="0"

# 5. Fast static checks on changed files.
while IFS= read -r rel_file; do
  [[ -z "$rel_file" ]] && continue
  [[ -f "${TOPLEVEL_ABS}/${rel_file}" ]] || continue
  case "$rel_file" in
    *.php)
      run_one_cmd "php -l $(printf '%q' "$rel_file")" || STATIC_FAILED="1"
      ;;
    *.sh)
      run_one_cmd "bash -n $(printf '%q' "$rel_file")" || STATIC_FAILED="1"
      if ! command -v shellcheck >/dev/null 2>&1; then
        write_gate_receipt "ENVIRONMENT" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "missing required binary: shellcheck for ${rel_file}"
        SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
          python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status ENVIRONMENT >>"$LOG_FILE" 2>&1 || true
        emit_result "ENVIRONMENT" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: shellcheck missing for ${rel_file}"
        exit 3
      fi
      run_one_cmd "shellcheck $(printf '%q' "$rel_file")" || STATIC_FAILED="1"
      ;;
    *.py)
      run_one_cmd "python3 -m py_compile $(printf '%q' "$rel_file")" || STATIC_FAILED="1"
      ;;
  esac
done < <(git -C "$TOPLEVEL_ABS" diff --name-only --diff-filter=ACMR pi/integration...HEAD)

# 6. Execute card gate_commands sequentially (separate outer lock avoids deadlock with rig.py CORE_TEST_GLOBAL_LOCK).
GATE_FAILED="$STATIC_FAILED"
if [[ "$GATE_FAILED" == "0" ]]; then
  if [[ "$REQUIRES_RIG" == "true" ]]; then
    RIG_GATE_LOCK_FILE="${STATE_DIR}/.rig-gate.lock"
    touch "$CORE_TEST_GLOBAL_LOCK" "$RIG_GATE_LOCK_FILE"
    exec 9>"$RIG_GATE_LOCK_FILE"
    if ! flock -w 600 9; then
      write_gate_receipt "ENVIRONMENT" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "rig lock timeout (${RIG_GATE_LOCK_FILE})"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status ENVIRONMENT >>"$LOG_FILE" 2>&1 || true
      emit_result "ENVIRONMENT" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: timed out waiting for rig lock"
      exit 3
    fi
    RIG_PY="${TOPLEVEL_ABS}/docker/tests/process-core/rig.py"
    if [[ ! -f "$RIG_PY" ]] || ! grep -q 'PROJECT = "agelto_core_test"' "$RIG_PY"; then
      write_gate_receipt "ENVIRONMENT" "$CANDIDATE_SHA" "[]" "[]" "[]" "[]" "rig.py PROJECT != agelto_core_test"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status ENVIRONMENT >>"$LOG_FILE" 2>&1 || true
      emit_result "ENVIRONMENT" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: rig.py missing PROJECT=agelto_core_test"
      exit 3
    fi
  fi

  if ! run_gate_commands "$GATE_CMDS_JSON"; then
    GATE_FAILED="1"
  fi
fi

JUNITS_JSON="$(python3 - "$TOPLEVEL_ABS" <<'PY'
import glob, json, os, sys
wt = sys.argv[1]
found = set()
for pat in ("storage/logs/*junit*.xml", "build/*junit*.xml", "junit*.xml"):
    for p in glob.glob(os.path.join(wt, pat)):
        found.add(os.path.abspath(p))
print(json.dumps(sorted(found)))
PY
)"

CMDS_JSON="$(python3 -c 'import json,sys; print(json.dumps(sys.argv[1:]))' "${EXEC_CMDS[@]+"${EXEC_CMDS[@]}"}")"
CODES_JSON="$(python3 -c 'import json,sys; print(json.dumps([int(x) for x in sys.argv[1:]]))' "${EXEC_CODES[@]+"${EXEC_CODES[@]}"}")"
DURS_JSON="$(python3 -c 'import json,sys; print(json.dumps([int(x) for x in sys.argv[1:]]))' "${EXEC_DURS[@]+"${EXEC_DURS[@]}"}")"

if [[ "$GATE_FAILED" != "0" ]]; then
  write_gate_receipt "FAIL" "$CANDIDATE_SHA" "$CMDS_JSON" "$CODES_JSON" "$DURS_JSON" "$JUNITS_JSON" "one or more gate checks failed"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status FAIL >>"$LOG_FILE" 2>&1 || true
  emit_result "FAIL" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: gate failed, inspect ${LOG_FILE}"
  exit 1
fi

write_gate_receipt "OK" "$CANDIDATE_SHA" "$CMDS_JSON" "$CODES_JSON" "$DURS_JSON" "$JUNITS_JSON" "all checks passed"
SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
  python3 "$PROGRESS_PY" gate "$SLICE" --receipt "$RECEIPT_FILE" --status OK >>"$LOG_FILE" 2>&1 || true

if [[ "$REVIEW_GATE" == "auto_gate" ]]; then
  NEXT_CMD="scripts/supervisor/merge-slice.sh --slice ${SLICE} --worktree ${TOPLEVEL_ABS}"
else
  NEXT_CMD="scripts/supervisor/run-review.sh --slice ${SLICE} --worktree ${TOPLEVEL_ABS}"
fi
emit_result "OK" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "$NEXT_CMD"
