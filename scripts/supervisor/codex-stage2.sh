#!/usr/bin/env bash
set -euo pipefail

STATE_DIR="${SUPERVISOR_STATE_DIR:-${AGELTO_SUPERVISOR_STATE:-${HOME}/.local/state/agelto-supervisor}}"
CODEX_REVIEW_HOME="${STATE_DIR}/codex-review-home"
LOGS_DIR="${STATE_DIR}/logs"
NO_NET="${AGELTO_REVIEW_NO_NET:-1}"

SLICE=""
INPUT_DIR=""
WORKTREE=""
RECEIPT_FILE=""
MODEL="gpt-6.3-astra"
EFFORT="high"
CANDIDATE_SHA=""
REVIEW_GATE=""
EXECUTOR_FAMILY="gemini"
DRY_RUN="0"

emit_result() {
  printf 'STATUS=%s\nSLICE=%s\nSHA=%s\nRECEIPT=%s\nNEXT=%s\n' \
    "$1" "$2" "$3" "$4" "$5"
}

invoke_astra_readonly_review() {
  local schema_file="$1"
  local out_msg_file="$2"
  local prompt="$3"
  local -a bwrap_args=(
    --ro-bind / /
    --dev /dev
    --proc /proc
    --tmpfs /tmp
    --ro-bind "$INPUT_DIR" /tmp/review
    --bind "$CODEX_REVIEW_HOME" "$CODEX_REVIEW_HOME"
    --bind "$TMP_DIR" "$TMP_DIR"
  )
  if [[ "$NO_NET" == "1" ]]; then
    bwrap_args+=(--unshare-net)
  fi
  if [[ -n "$WORKTREE" && ( -d "${WORKTREE}/.git" || -f "${WORKTREE}/.git" ) ]]; then
    bwrap_args+=(--ro-bind /dev/null "${WORKTREE}/.git")
  fi

  if [[ "$DRY_RUN" == "1" ]]; then
    echo "[DRY-RUN] CODEX_HOME=${CODEX_REVIEW_HOME} bwrap ${bwrap_args[*]} -- codex exec -m ${MODEL} -c model_reasoning_effort=${EFFORT} --skip-git-repo-check --ephemeral -C /tmp/review --output-schema ${schema_file} -o ${out_msg_file}" >"$LOG_FILE"
    return 0
  fi

  CODEX_HOME="$CODEX_REVIEW_HOME" bwrap "${bwrap_args[@]}" -- \
    codex exec \
    -m "$MODEL" \
    -c "model_reasoning_effort=\"${EFFORT}\"" \
    --skip-git-repo-check \
    --ephemeral \
    -C /tmp/review \
    --output-schema "$schema_file" \
    -o "$out_msg_file" \
    "$prompt" >"$LOG_FILE" 2>&1
}

parse_verdict() {
  local out_msg_file="$1"
  python3 - "$out_msg_file" "$RECEIPT_FILE" "$SLICE" "$REVIEW_GATE" "$CANDIDATE_SHA" "$EXECUTOR_FAMILY" "$MODEL" <<'PY'
import datetime as dt, json, os, sys, tempfile
out_path, receipt_path, slice_id, gate, sha, ex_fam, model = sys.argv[1:]
raw = json.load(open(out_path, encoding="utf-8"))
verdict = str(raw["verdict"])
blockers = int(raw["blockers"])
majors = int(raw["majors"])
findings = list(raw.get("findings") or [])
if verdict not in ("APPROVED", "CHANGES_REQUESTED"):
    raise SystemExit(f"invalid verdict: {verdict!r}")
if verdict == "APPROVED" and (blockers > 0 or majors > 0):
    raise SystemExit("APPROVED cannot have blockers or majors")
for f in findings:
    if not str(f.get("acceptance_item", "")).strip():
        raise SystemExit(f"finding missing acceptance_item: {f}")

receipt = {
    "slice": slice_id,
    "review_gate": gate,
    "candidate_sha": sha,
    "executor_family": ex_fam,
    "reviewer_family": "codex",
    "reviewer_model": model,
    "verdict": verdict,
    "blockers": blockers,
    "majors": majors,
    "findings": findings,
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(receipt_path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".rev.", suffix=".tmp", dir=os.path.dirname(receipt_path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(receipt, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, receipt_path)
PY
}

usage() {
  echo "Usage: $0 --slice <id> --input-dir <dir> --receipt <path> --model <model> --effort <effort> --candidate-sha <sha> --review-gate <gate> [--worktree <path>] [--executor-family gemini] [--dry-run]" >&2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slice) SLICE="${2:-}"; shift 2 ;;
    --input-dir) INPUT_DIR="${2:-}"; shift 2 ;;
    --worktree) WORKTREE="${2:-}"; shift 2 ;;
    --receipt) RECEIPT_FILE="${2:-}"; shift 2 ;;
    --model) MODEL="${2:-}"; shift 2 ;;
    --effort) EFFORT="${2:-}"; shift 2 ;;
    --candidate-sha) CANDIDATE_SHA="${2:-}"; shift 2 ;;
    --review-gate) REVIEW_GATE="${2:-}"; shift 2 ;;
    --executor-family) EXECUTOR_FAMILY="${2:-}"; shift 2 ;;
    --dry-run) DRY_RUN="1"; shift ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

mkdir -p "$LOGS_DIR" "$CODEX_REVIEW_HOME"

if [[ -z "$SLICE" || -z "$INPUT_DIR" || -z "$RECEIPT_FILE" || -z "$CANDIDATE_SHA" || -z "$REVIEW_GATE" ]]; then
  emit_result "BLOCKED" "${SLICE:-unknown}" "${CANDIDATE_SHA:-0000000000000000000000000000000000000000}" "${RECEIPT_FILE:-none}" "STOP: missing required arguments"
  exit 1
fi

LOG_FILE="${LOGS_DIR}/${SLICE}-codex-stage2.log"

if [[ -f "${HOME}/.codex/auth.json" && ! -e "${CODEX_REVIEW_HOME}/auth.json" ]]; then
  ln -s "${HOME}/.codex/auth.json" "${CODEX_REVIEW_HOME}/auth.json"
fi
cat >"${CODEX_REVIEW_HOME}/config.toml" <<EOF
model = "${MODEL}"
model_reasoning_effort = "${EFFORT}"
sandbox_mode = "read-only"
approval_policy = "never"
EOF

TMP_DIR="$(mktemp -d)"
cleanup() {
  rm -rf "$TMP_DIR"
}
trap cleanup EXIT

SCHEMA_FILE="${TMP_DIR}/review-schema.json"
OUT_MSG_FILE="${TMP_DIR}/review-output.json"

cat >"$SCHEMA_FILE" <<'JSON'
{
  "type": "object",
  "additionalProperties": false,
  "required": [
    "verdict",
    "blockers",
    "majors",
    "findings"
  ],
  "properties": {
    "verdict": {
      "type": "string",
      "enum": ["APPROVED", "CHANGES_REQUESTED"]
    },
    "blockers": {
      "type": "integer",
      "minimum": 0
    },
    "majors": {
      "type": "integer",
      "minimum": 0
    },
    "findings": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["severity", "acceptance_item", "file", "summary"],
        "properties": {
          "severity": {
            "type": "string",
            "enum": ["P0", "P1", "P2", "P3"]
          },
          "acceptance_item": { "type": "string" },
          "file": { "type": "string" },
          "summary": { "type": "string" }
        }
      }
    }
  }
}
JSON

PROMPT="You are a strict read-only cross-family code reviewer for Agelto slice ${SLICE} (${REVIEW_GATE}, SHA ${CANDIDATE_SHA}).
Inspect files in /tmp/review: diff.patch, stat.txt, card.md, invariants.md (S14), AGENTS.md, gate-receipt.json, meta.json.
Every finding MUST reference an acceptance_item (AC-*, gate, or invariant).
If meta.json has r2_new_requirements_forbidden=true, DO NOT introduce new requirements beyond R1 findings.
If blockers == 0 and majors == 0, set verdict to APPROVED; otherwise CHANGES_REQUESTED.
Return strictly valid JSON matching the output schema."

set +e
invoke_astra_readonly_review "$SCHEMA_FILE" "$OUT_MSG_FILE" "$PROMPT"
RC=$?
set -e

if [[ "$DRY_RUN" == "1" ]]; then
  emit_result "OK" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: dry-run complete"
  exit 0
fi

if [[ "$RC" -ne 0 || ! -s "$OUT_MSG_FILE" ]]; then
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: codex exec failed (rc=${RC}), inspect ${LOG_FILE}"
  exit 1
fi

if ! parse_verdict "$OUT_MSG_FILE" >>"$LOG_FILE" 2>&1; then
  emit_result "BLOCKED" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "STOP: invalid Astra verdict JSON, inspect ${LOG_FILE}"
  exit 1
fi

emit_result "OK" "$SLICE" "$CANDIDATE_SHA" "$RECEIPT_FILE" "scripts/supervisor/merge-slice.sh --slice ${SLICE}"
