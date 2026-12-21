#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROGRESS_PY="${SCRIPT_DIR}/progress.py"
CODEX_STAGE2="${SUPERVISOR_CODEX_STAGE2_CMD:-${SCRIPT_DIR}/codex-stage2.sh}"
STATE_DIR="${SUPERVISOR_STATE_DIR:-${AGELTO_SUPERVISOR_STATE:-${HOME}/.local/state/agelto-supervisor}}"
MAIN_CHECKOUT="${AGELTO_MAIN_CHECKOUT:-$(git rev-parse --show-toplevel 2>/dev/null || pwd)}"
PLAN_DIR="${SUPERVISOR_PLAN_DIR:-${MAIN_CHECKOUT}/backlog/plans/procurement-intelligence}"
RECEIPTS_DIR="${STATE_DIR}/receipts"
LOGS_DIR="${STATE_DIR}/logs"
REVIEW_INPUTS_DIR="${STATE_DIR}/review-inputs"
PLAN_REL_DIR="backlog/plans/procurement-intelligence"

SLICE=""
WORKTREE=""
ROUND="1"

emit_result() {
  printf 'STATUS=%s\nSLICE=%s\nSHA=%s\nRECEIPT=%s\nNEXT=%s\n' \
    "$1" "$2" "$3" "$4" "$5"
}

write_skip_receipt() {
  local sha="$1"
  local gate="$2"
  local ex_fam="$3"
  python3 - "$RECEIPT_FILE" "$SLICE" "$gate" "$sha" "$ex_fam" <<'PY'
import datetime as dt, json, os, sys, tempfile
path, slice_id, gate, sha, ex_fam = sys.argv[1:]
payload = {
    "slice": slice_id,
    "review_gate": gate,
    "candidate_sha": sha,
    "executor_family": ex_fam,
    "reviewer_family": "supervisor",
    "reviewer_model": "rig-gate",
    "verdict": "APPROVED",
    "blockers": 0,
    "majors": 0,
    "findings": [],
    "skipped": True,
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".rev.", suffix=".tmp", dir=os.path.dirname(path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, path)
PY
}

verify_candidate_sha() {
  local gate_receipt="$1"
  local head_sha="$2"
  if [[ ! -f "$gate_receipt" ]]; then
    echo "missing gate receipt: ${gate_receipt}"
    return 1
  fi
  python3 - "$gate_receipt" "$head_sha" <<'PY'
import json, sys
path, head_sha = sys.argv[1:]
data = json.load(open(path, encoding="utf-8"))
if data.get("status") != "OK":
    raise SystemExit(f"gate receipt status is {data.get('status')!r}, expected OK")
if data.get("candidate_sha") != head_sha:
    raise SystemExit(f"gate candidate_sha {data.get('candidate_sha')} != HEAD {head_sha}")
PY
}

check_write_set_and_forbidden_set() {
  local worktree_abs="$1"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" check-writeset "$SLICE" --worktree "$worktree_abs" --base pi/integration --include-worktree
}

invoke_codex_stage2() {
  local pkg_dir="$1"
  local worktree_abs="$2"
  local model="$3"
  local effort="$4"
  local head_sha="$5"
  local review_gate="$6"
  local ex_fam="$7"
  bash "$CODEX_STAGE2" \
    --slice "$SLICE" \
    --input-dir "$pkg_dir" \
    --worktree "$worktree_abs" \
    --receipt "$RECEIPT_FILE" \
    --model "$model" \
    --effort "$effort" \
    --candidate-sha "$head_sha" \
    --review-gate "$review_gate" \
    --executor-family "$ex_fam"
}

usage() {
  echo "Usage: $0 --slice <id> --worktree <path> [--round 1|2]" >&2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slice) SLICE="${2:-}"; shift 2 ;;
    --worktree) WORKTREE="${2:-}"; shift 2 ;;
    --round) ROUND="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

mkdir -p "$RECEIPTS_DIR" "$LOGS_DIR" "$REVIEW_INPUTS_DIR"
RECEIPT_FILE="${RECEIPTS_DIR}/${SLICE:-unknown}-review-receipt.json"
LOG_FILE="${LOGS_DIR}/${SLICE:-unknown}-review-r${ROUND}.log"
: >"$LOG_FILE"

if [[ -z "$SLICE" || -z "$WORKTREE" ]]; then
  emit_result "BLOCKED" "${SLICE:-unknown}" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: missing --slice or --worktree"
  exit 1
fi

if [[ "$ROUND" != "1" && "$ROUND" != "2" ]]; then
  emit_result "BLOCKED" "$SLICE" "0000000000000000000000000000000000000000" "$RECEIPT_FILE" "STOP: --round must be 1 or 2"
  exit 1
fi

WORKTREE_ABS="$(realpath "$WORKTREE")"
HEAD_SHA="$(git -C "$WORKTREE_ABS" rev-parse HEAD)"

# 1. Verify writeSet and forbiddenSet before review.
if ! check_write_set_and_forbidden_set "$WORKTREE_ABS" >>"$LOG_FILE" 2>&1; then
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: writeSet/forbiddenSet violation, inspect ${LOG_FILE}"
  exit 1
fi

# 2. Verify green gate receipt on exact same candidate_sha.
GATE_RECEIPT="${RECEIPTS_DIR}/${SLICE}-gate-receipt.json"
if ! verify_candidate_sha "$GATE_RECEIPT" "$HEAD_SHA" >>"$LOG_FILE" 2>&1; then
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: gate receipt missing/invalid/stale SHA, inspect ${LOG_FILE}"
  exit 1
fi

REVIEW_GATE="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field review_gate)"
EXECUTOR_FAMILY="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field executor.family)"
EXECUTOR_FAMILY="${EXECUTOR_FAMILY:-gemini}"

if [[ -z "$REVIEW_GATE" || "$REVIEW_GATE" == "auto_gate" ]]; then
  write_skip_receipt "$HEAD_SHA" "auto_gate" "$EXECUTOR_FAMILY"
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" review "$SLICE" --receipt "$RECEIPT_FILE" >>"$LOG_FILE" 2>&1
  emit_result "OK" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "scripts/supervisor/merge-slice.sh --slice ${SLICE} --worktree ${WORKTREE_ABS}"
  exit 0
fi

REVIEWER_MODEL="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field reviewer.model)"
REVIEWER_MODEL="${REVIEWER_MODEL:-gpt-6.3-astra}"
EFFORT="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field reviewer.reasoning_effort)"
EFFORT="${EFFORT:-high}"
if [[ "$ROUND" == "2" ]]; then
  EFFORT="low"
fi

CARD_FILE="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field file)"
PKG_DIR="${REVIEW_INPUTS_DIR}/${SLICE}"
rm -rf "$PKG_DIR"
mkdir -p "$PKG_DIR"

git -C "$WORKTREE_ABS" diff pi/integration...HEAD >"${PKG_DIR}/diff.patch"
git -C "$WORKTREE_ABS" diff --stat pi/integration...HEAD >"${PKG_DIR}/stat.txt"
cp "$GATE_RECEIPT" "${PKG_DIR}/gate-receipt.json"
[[ -f "${WORKTREE_ABS}/AGENTS.md" ]] && cp "${WORKTREE_ABS}/AGENTS.md" "${PKG_DIR}/AGENTS.md"
[[ -f "${PLAN_DIR}/${CARD_FILE}" ]] && cp "${PLAN_DIR}/${CARD_FILE}" "${PKG_DIR}/card.md"
[[ -f "${PLAN_DIR}/specs/14-invariants-and-non-regression.md" ]] && cp "${PLAN_DIR}/specs/14-invariants-and-non-regression.md" "${PKG_DIR}/invariants.md"

python3 - "${PKG_DIR}/meta.json" "$SLICE" "$REVIEW_GATE" "$HEAD_SHA" "$EXECUTOR_FAMILY" "$REVIEWER_MODEL" "$EFFORT" "$ROUND" <<'PY'
import json, sys
path, slice_id, gate, sha, ex_fam, model, effort, round_no = sys.argv[1:]
with open(path, "w", encoding="utf-8") as fh:
    json.dump({
        "slice": slice_id,
        "review_gate": gate,
        "candidate_sha": sha,
        "executor_family": ex_fam,
        "reviewer_model": model,
        "reasoning_effort": effort,
        "round": int(round_no),
        "r2_new_requirements_forbidden": int(round_no) == 2,
    }, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
PY

set +e
invoke_codex_stage2 "$PKG_DIR" "$WORKTREE_ABS" "$REVIEWER_MODEL" "$EFFORT" "$HEAD_SHA" "$REVIEW_GATE" "$EXECUTOR_FAMILY" >>"$LOG_FILE" 2>&1
STAGE2_RC=$?
set -e

if [[ "$STAGE2_RC" -ne 0 || ! -f "$RECEIPT_FILE" ]]; then
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: codex-stage2 failed (rc=${STAGE2_RC}), inspect ${LOG_FILE}"
  exit 1
fi

RC=0
VERDICT_CHECK="$(python3 - "$RECEIPT_FILE" "$HEAD_SHA" "$EXECUTOR_FAMILY" <<'PY'
import json, sys
path, head_sha, ex_fam = sys.argv[1:]
data = json.load(open(path, encoding="utf-8"))
if data.get("candidate_sha") != head_sha:
    print(f"SHA_MISMATCH:{data.get('candidate_sha')}!={head_sha}")
    sys.exit(2)
if not data.get("reviewer_family") or data.get("reviewer_family") == ex_fam:
    print(f"FAMILY_ERROR:{data.get('reviewer_family')}")
    sys.exit(2)
verdict = data.get("verdict")
blockers = int(data.get("blockers", -1))
majors = int(data.get("majors", -1))
if verdict == "APPROVED" and blockers == 0 and majors == 0:
    print("APPROVED")
    sys.exit(0)
print(f"CHANGES_REQUESTED:blockers={blockers},majors={majors}")
sys.exit(3)
PY
)" || RC=$?

if [[ "$RC" -eq 0 ]]; then
  SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
    python3 "$PROGRESS_PY" review "$SLICE" --receipt "$RECEIPT_FILE" >>"$LOG_FILE" 2>&1
  emit_result "OK" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "scripts/supervisor/merge-slice.sh --slice ${SLICE} --worktree ${WORKTREE_ABS}"
  exit 0
elif [[ "$RC" -eq 3 ]]; then
  if [[ "$ROUND" == "1" ]]; then
    emit_result "FAIL" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "scripts/supervisor/run-slice.sh --slice ${SLICE} --slot a --card ${PLAN_REL_DIR}/${CARD_FILE} --executor gemini-4-neon-high --round 2"
  else
    SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
      python3 "$PROGRESS_PY" block "$SLICE" --reason "review rejected on round 2: ${VERDICT_CHECK}" >>"$LOG_FILE" 2>&1 || true
    emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: review rejected on round 2 (${VERDICT_CHECK})"
  fi
  exit 1
else
  emit_result "BLOCKED" "$SLICE" "$HEAD_SHA" "$RECEIPT_FILE" "STOP: invalid review receipt (${VERDICT_CHECK})"
  exit 1
fi
