#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROGRESS_PY="${SCRIPT_DIR}/progress.py"
RIG_GATE_SH="${SUPERVISOR_RIG_GATE_CMD:-${SCRIPT_DIR}/rig-gate.sh}"
STATE_DIR="${SUPERVISOR_STATE_DIR:-${AGELTO_SUPERVISOR_STATE:-${HOME}/.local/state/agelto-supervisor}}"
MAIN_CHECKOUT="${AGELTO_MAIN_CHECKOUT:-$(git rev-parse --show-toplevel 2>/dev/null || pwd)}"
INTEGRATION_DIR="${STATE_DIR}/integration"
WORKTREES_DIR="${STATE_DIR}/worktrees"
RECEIPTS_DIR="${STATE_DIR}/receipts"
LOGS_DIR="${STATE_DIR}/logs"
VENDOR_CACHE_DIR="${STATE_DIR}/vendor-cache"
PLAN_REL_DIR="backlog/plans/procurement-intelligence"
PLAN_DIR="${SUPERVISOR_PLAN_DIR:-${MAIN_CHECKOUT}/${PLAN_REL_DIR}}"

SLICE=""
SLOT=""
CARD=""
EXECUTOR=""
ROUND="1"
MAX_ROUNDS="2"
DRY_RUN="0"
ENFORCE_PLAN_GATE="0"
AUTO_R2="1"

emit_result() {
  local status="$1"
  local slice="$2"
  local sha="$3"
  local receipt="$4"
  local next="$5"
  printf 'STATUS=%s\nSLICE=%s\nSHA=%s\nRECEIPT=%s\nNEXT=%s\n' \
    "$status" "$slice" "$sha" "$receipt" "$next"
}

current_sha() {
  local repo="${1:-$MAIN_CHECKOUT}"
  git -C "$repo" rev-parse HEAD 2>/dev/null || echo "0000000000000000000000000000000000000000"
}

normalize_executor_model() {
  case "$1" in
    neon-high|gemini-4-neon-high) echo "gemini-4-neon-high" ;;
    neon-medium|gemini-4-neon-medium) echo "gemini-4-neon-medium" ;;
    helium-high|gemini-helium-high) echo "gemini-helium-high" ;;
    helium-medium|gemini-helium-medium) echo "gemini-helium-medium" ;;
    *) return 1 ;;
  esac
}

write_meta_receipt() {
  local receipt_path="$1"
  local status="$2"
  local worker_status="$3"
  local proc_rc="$4"
  local sha="$5"
  local round_no="$6"
  local reason="$7"
  local log_path="$8"
  local model="$9"
  local touches_mig="${10}"
  local impact_inv="${11:-}"
  python3 - "$receipt_path" "$SLICE" "$SLOT" "$round_no" "$DRY_RUN" "$status" "$worker_status" "$proc_rc" "$sha" "$model" "$CARD" "$touches_mig" "$log_path" "$reason" "$impact_inv" <<'PY'
import datetime as dt, json, os, sys, tempfile
(
    path, slice_id, slot, round_no, dry_run, status, worker_status, proc_rc,
    sha, model, card, touches_mig, log_path, reason, impact_inv
) = sys.argv[1:]
payload = {
    "slice": slice_id,
    "slot": slot,
    "round": int(round_no),
    "dry_run": dry_run == "1",
    "status": status,
    "worker_status": worker_status,
    "process_exit_code": int(proc_rc),
    "candidate_sha": sha,
    "executor_model": model,
    "card": card,
    "touches_migrations": touches_mig == "true",
    "impact_inventory": impact_inv,
    "log_path": log_path,
    "reason": reason,
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".meta.", suffix=".tmp", dir=os.path.dirname(path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, path)
PY
}

write_rca() {
  local rca_class="$1"
  local status="$2"
  local worker_status="$3"
  local proc_rc="$4"
  local sha="$5"
  local round_no="$6"
  local reason="$7"
  local log_path="$8"
  local rca_file="${RECEIPTS_DIR}/${SLICE}-rca.json"
  python3 - "$rca_file" "$SLICE" "$rca_class" "$status" "$worker_status" "$proc_rc" "$sha" "$round_no" "$reason" "$log_path" <<'PY'
import datetime as dt, json, os, sys, tempfile
path, slice_id, rca_class, status, worker_status, proc_rc, sha, round_no, reason, log_path = sys.argv[1:]
payload = {
    "slice": slice_id,
    "rca_class": rca_class,
    "status": status,
    "worker_status": worker_status,
    "process_exit_code": int(proc_rc),
    "candidate_sha": sha,
    "round": int(round_no),
    "reason": reason,
    "log_path": log_path,
    "created_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
}
os.makedirs(os.path.dirname(path), exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix=".rca.", suffix=".tmp", dir=os.path.dirname(path))
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
os.replace(tmp, path)
PY
  printf '%s\n' "$rca_file"
}

parse_semantic_status() {
  local log_file="$1"
  python3 - "$log_file" <<'PY'
import re, sys
from pathlib import Path
text = Path(sys.argv[1]).read_text(encoding="utf-8", errors="replace") if Path(sys.argv[1]).is_file() else ""
matches = re.findall(r"(?m)^\s*STATUS[=:]\s*(OK|BLOCKED|PLAN_GAP|ENVIRONMENT|WAITING_FOR_CARD)\b", text)
if not matches:
    matches = re.findall(r"\bSTATUS[=:]\s*(OK|BLOCKED|PLAN_GAP|ENVIRONMENT|WAITING_FOR_CARD)\b", text)
print(matches[-1] if matches else "")
PY
}

preflight_plan_state() {
  local skip_gate="$1"
  if ! command -v shellcheck >/dev/null 2>&1; then
    PREFLIGHT_STATUS="ENVIRONMENT"
    PREFLIGHT_REASON="missing required binary: shellcheck"
    return 1
  fi

  local validator="${PLAN_DIR}/validate-plan.py"
  if [[ -f "$validator" ]]; then
    if ! python3 "$validator" >/dev/null 2>&1; then
      PREFLIGHT_STATUS="PLAN_GAP"
      PREFLIGHT_REASON="validate-plan.py failed"
      return 1
    fi
  fi

  local pf_args=("check-preflight" "$SLICE")
  if [[ "$skip_gate" == "1" ]]; then
    pf_args+=("--skip-plan-gate")
  fi
  local pf_out
  if ! pf_out="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" "${pf_args[@]}" 2>&1)"; then
    PREFLIGHT_STATUS="PLAN_GAP"
    PREFLIGHT_REASON="$(printf '%s' "$pf_out" | tr '\n' ' ' | sed -E 's/[[:space:]]+/ /g')"
    return 1
  fi

  PREFLIGHT_STATUS="OK"
  PREFLIGHT_REASON="ok"
  return 0
}

create_worktree() {
  local wt="$1"
  local br="$2"
  local round_no="$3"
  local log_file="$4"
  local int_sha
  int_sha="$(current_sha "$INTEGRATION_DIR")"

  if [[ "$round_no" == "1" ]]; then
    if [[ -d "$wt" ]]; then
      local wt_branch
      wt_branch="$(git -C "$wt" symbolic-ref --short HEAD 2>/dev/null || echo "")"
      if [[ "$wt_branch" != "$br" ]]; then
        echo "existing worktree $wt on wrong branch: $wt_branch (expected $br)" >>"$log_file"
        return 1
      fi
    else
      if git -C "$MAIN_CHECKOUT" show-ref --verify --quiet "refs/heads/${br}"; then
        git -C "$MAIN_CHECKOUT" worktree add "$wt" "$br" >>"$log_file" 2>&1
      else
        git -C "$MAIN_CHECKOUT" worktree add -b "$br" "$wt" pi/integration >>"$log_file" 2>&1
      fi
    fi
  else
    if [[ ! -d "$wt" ]]; then
      echo "round 2 requires existing worktree: $wt" >>"$log_file"
      return 1
    fi
  fi

  # Seed vendor cache by composer.lock SHA-256 without mutating main checkout.
  if [[ -f "${wt}/composer.lock" && -d "${MAIN_CHECKOUT}/vendor" && ! -d "${wt}/vendor" ]]; then
    local lock_sha cache_entry tmp_cache
    lock_sha="$(sha256sum "${wt}/composer.lock" | awk '{print $1}')"
    cache_entry="${VENDOR_CACHE_DIR}/${lock_sha}"
    if [[ ! -d "$cache_entry" ]]; then
      tmp_cache="${cache_entry}.tmp.$$"
      rm -rf "$tmp_cache"
      cp -a --reflink=auto "${MAIN_CHECKOUT}/vendor" "$tmp_cache"
      mv "$tmp_cache" "$cache_entry"
    fi
    cp -a --reflink=auto "$cache_entry" "${wt}/vendor"
  fi
  echo "worktree ready: $wt (branch=$br, base=$int_sha)" >>"$log_file"
  return 0
}

bounded_r1_r2_loop() {
  local worktree="$1"
  local branch="$2"
  local mapped_model="$3"
  local touches_mig="$4"
  local writeset_json="$5"
  local new_tests_json="$6"
  local task_title="$7"
  local card_abs="$8"
  local inv_abs="$9"
  local invariants_abs="${10}"
  local impact_inv_req="${11}"

  local round_no="$ROUND"
  local prev_receipt=""
  local prev_findings=""
  local start_sha head_sha log_file meta_receipt rca_file
  local worker_rc worker_status gate_rc gate_status rca_class reason

  while [[ "$round_no" -le "$MAX_ROUNDS" ]]; do
    log_file="${LOGS_DIR}/${SLICE}-r${round_no}.log"
    meta_receipt="${RECEIPTS_DIR}/${SLICE}-r${round_no}-meta.json"
    : >"$log_file"

    if ! SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
      python3 "$PROGRESS_PY" claim "$SLICE" --slot "$SLOT" --branch "$branch" --worktree "$worktree" --round "$round_no" --pid "$$" --allow-retry >>"$log_file" 2>&1; then
      head_sha="$(current_sha "$INTEGRATION_DIR")"
      reason="failed to claim slice ${SLICE} (slot=${SLOT}, round=${round_no})"
      rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "BLOCKED" "1" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "BLOCKED" "BLOCKED" "1" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: claim failed, inspect ${log_file}"
      return 1
    fi

    if ! create_worktree "$worktree" "$branch" "$round_no" "$log_file"; then
      head_sha="$(current_sha "$INTEGRATION_DIR")"
      rca_file="$(write_rca "ENVIRONMENT" "BLOCKED" "BLOCKED" "1" "$head_sha" "$round_no" "failed to prepare worktree" "$log_file")"
      write_meta_receipt "$meta_receipt" "BLOCKED" "BLOCKED" "1" "$head_sha" "$round_no" "failed to prepare worktree" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status BLOCKED --exit-code 1 --candidate-sha "$head_sha" --round "$round_no" --rca-class ENVIRONMENT --reason "failed to prepare worktree" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: worktree setup failed, inspect ${log_file}"
      return 1
    fi

    local prompt
    if [[ "$round_no" == "1" ]]; then
      prompt="Выполни карточку ${SLICE}: ${task_title}
Раунд: 1
Карточка: ${card_abs}
Контекстный инвентарь: ${inv_abs}
Инварианты S14: ${invariants_abs}
Рабочий каталог (worktree, ветка ${branch}): ${worktree}
writeSet (строго): ${writeset_json}
new_test_files: ${new_tests_json}
impact_inventory_required: ${impact_inv_req}
Верни строгий STATUS=OK|BLOCKED|PLAN_GAP|ENVIRONMENT. При STATUS=OK обязан быть новый commit."
    else
      prompt="Delta Round 2 для карточки ${SLICE} (новые требования запрещены!).
Исправляй ТОЛЬКО замечания из Round 1 receipt: ${prev_receipt}
Замечания Round 1: ${prev_findings}
Рабочий каталог (ветка ${branch}): ${worktree}
writeSet (строго): ${writeset_json}
Верни строгий STATUS=OK|BLOCKED|PLAN_GAP|ENVIRONMENT. При STATUS=OK обязан быть новый commit."
    fi

    start_sha="$(current_sha "$worktree")"
    set +e
    (
      cd "$worktree"
      if [[ -n "${SUPERVISOR_WORKER_CMD:-}" ]]; then
        SUPERVISOR_SLICE="$SLICE" \
        SUPERVISOR_ROUND="$round_no" \
        SUPERVISOR_WORKTREE="$worktree" \
        SUPERVISOR_BRANCH="$branch" \
        SUPERVISOR_PROMPT="$prompt" \
        SUPERVISOR_PREV_RECEIPT="$prev_receipt" \
        bash -lc "$SUPERVISOR_WORKER_CMD"
      else
        systemd-run --user --scope -p MemoryMax=6G -p RuntimeMaxSec=2400 -- \
          agy --model "$mapped_model" --mode accept-edits --disable-slash-commands --print "$prompt"
      fi
    ) >>"$log_file" 2>&1
    worker_rc=$?
    set -e

    head_sha="$(current_sha "$worktree")"
    worker_status="$(parse_semantic_status "$log_file")"

    # Semantic status always overrides process exit code.
    if [[ -z "$worker_status" ]]; then
      reason="missing semantic STATUS (process_exit_code=${worker_rc})"
      rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "BLOCKED" "" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: missing semantic STATUS, inspect ${log_file}"
      return 1
    fi

    if [[ "$worker_status" == "PLAN_GAP" || "$worker_status" == "ENVIRONMENT" || "$worker_status" == "BLOCKED" ]]; then
      case "$worker_status" in
        PLAN_GAP) rca_class="SPEC_OR_PLAN_GAP" ;;
        ENVIRONMENT) rca_class="ENVIRONMENT" ;;
        *) rca_class="IMPLEMENTATION" ;;
      esac
      reason="worker semantic STATUS=${worker_status} (process_exit_code=${worker_rc})"
      rca_file="$(write_rca "$rca_class" "$worker_status" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "$worker_status" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --round "$round_no" --rca-class "$rca_class" --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      # Never retry R2 for PLAN_GAP, ENVIRONMENT, or terminal BLOCKED.
      emit_result "$worker_status" "$SLICE" "$head_sha" "$meta_receipt" "STOP: semantic ${worker_status} (no R2 retry), rca=${rca_file}"
      return 1
    fi

    if [[ "$worker_rc" -ne 0 ]]; then
      reason="worker exited with code ${worker_rc} (reported STATUS=${worker_status})"
      rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: worker exit_code=${worker_rc}, inspect ${log_file}"
      return 1
    fi

    if [[ "$worker_status" == "OK" ]]; then
      local cur_branch
      cur_branch="$(git -C "$worktree" symbolic-ref --short HEAD 2>/dev/null || echo "")"
      if [[ "$cur_branch" != "$branch" ]]; then
        reason="HEAD on unexpected branch ${cur_branch} (expected ${branch})"
        rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
        write_meta_receipt "$meta_receipt" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
        SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
          python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --status-override BLOCKED --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
        emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: unexpected branch ${cur_branch}"
        return 1
      fi
      if [[ "$head_sha" == "$start_sha" ]]; then
        reason="worker returned STATUS=OK without a new commit (candidate_sha==base_sha)"
        rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
        write_meta_receipt "$meta_receipt" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
        SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
          python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
        emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: STATUS=OK without new commit"
        return 1
      fi
      if ! SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" check-writeset "$SLICE" --worktree "$worktree" --base pi/integration --include-worktree >>"$log_file" 2>&1; then
        reason="writeSet or forbiddenSet violation after worker round ${round_no}"
        rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
        write_meta_receipt "$meta_receipt" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
        SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
          python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --status-override BLOCKED --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
        emit_result "BLOCKED" "$SLICE" "$head_sha" "$meta_receipt" "STOP: writeSet/forbiddenSet violation"
        return 1
      fi
    fi

    # Run rig-gate on the candidate commit.
    local gate_receipt="${RECEIPTS_DIR}/${SLICE}-gate-receipt.json"
    local gate_out
    set +e
    gate_out="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
      bash "$RIG_GATE_SH" --slice "$SLICE" --worktree "$worktree" --level l0 --round "$round_no" 2>&1)"
    gate_rc=$?
    set -e
    printf '%s\n' "$gate_out" >>"$log_file"
    gate_status="$(printf '%s\n' "$gate_out" | grep -E '^STATUS=' | tail -n 1 | cut -d= -f2 || true)"
    gate_status="${gate_status:-FAIL}"

    if [[ "$gate_status" == "OK" && "$gate_rc" -eq 0 ]]; then
      write_meta_receipt "$meta_receipt" "OK" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "worker and gate passed" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$worker_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --gate-status OK --round "$round_no" --receipt "$gate_receipt" >>"$log_file" 2>&1 || true
      emit_result "OK" "$SLICE" "$head_sha" "$gate_receipt" "scripts/supervisor/run-review.sh --slice ${SLICE} --worktree ${worktree}"
      return 0
    fi

    if [[ "$gate_status" == "PLAN_GAP" || "$gate_status" == "ENVIRONMENT" ]]; then
      case "$gate_status" in
        PLAN_GAP) rca_class="SPEC_OR_PLAN_GAP" ;;
        *) rca_class="ENVIRONMENT" ;;
      esac
      reason="rig-gate returned ${gate_status}"
      rca_file="$(write_rca "$rca_class" "$gate_status" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "$gate_status" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$gate_status" --exit-code "$gate_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --gate-status "$gate_status" --round "$round_no" --rca-class "$rca_class" --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      emit_result "$gate_status" "$SLICE" "$head_sha" "$gate_receipt" "STOP: gate ${gate_status} (no R2 retry), rca=${rca_file}"
      return 1
    fi

    if [[ "$gate_status" == "WAITING_FOR_CARD" && "$round_no" -ge "$MAX_ROUNDS" ]]; then
      reason="missing new_test_files after round ${round_no}"
      rca_file="$(write_rca "IMPLEMENTATION" "WAITING_FOR_CARD" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "WAITING_FOR_CARD" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      emit_result "WAITING_FOR_CARD" "$SLICE" "$head_sha" "$gate_receipt" "STOP: missing new_test_files after R${round_no}, rca=${rca_file}"
      return 1
    fi

    if [[ "$AUTO_R2" != "1" || "$round_no" -ge "$MAX_ROUNDS" ]]; then
      reason="gate status=${gate_status} after round ${round_no}"
      rca_file="$(write_rca "IMPLEMENTATION" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file")"
      write_meta_receipt "$meta_receipt" "BLOCKED" "$worker_status" "$worker_rc" "$head_sha" "$round_no" "$reason" "$log_file" "$mapped_model" "$touches_mig"
      SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" \
        python3 "$PROGRESS_PY" record "$SLICE" --worker-status "$worker_status" --exit-code "$gate_rc" --base-sha "$start_sha" --candidate-sha "$head_sha" --gate-status "$gate_status" --status-override BLOCKED --round "$round_no" --rca-class IMPLEMENTATION --reason "$reason" --receipt "$rca_file" >>"$log_file" 2>&1 || true
      emit_result "BLOCKED" "$SLICE" "$head_sha" "$gate_receipt" "STOP: bounded R1/R2 exhausted, rca=${rca_file}"
      return 1
    fi

    prev_receipt="$gate_receipt"
    prev_findings="gate_status=${gate_status} receipt=${gate_receipt}"
    round_no=$((round_no + 1))
  done
  return 1
}

usage() {
  echo "Usage: $0 --slice <ID> --slot <a|b> --card <path> --executor <model> [--round 1|2] [--max-rounds 1|2] [--dry-run] [--enforce-plan-gate]" >&2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slice) SLICE="${2:-}"; shift 2 ;;
    --slot) SLOT="${2:-}"; shift 2 ;;
    --card|--spec) CARD="${2:-}"; shift 2 ;;
    --executor) EXECUTOR="${2:-}"; shift 2 ;;
    --round) ROUND="${2:-}"; shift 2 ;;
    --max-rounds) MAX_ROUNDS="${2:-}"; shift 2 ;;
    --dry-run) DRY_RUN="1"; shift ;;
    --enforce-plan-gate) ENFORCE_PLAN_GATE="1"; shift ;;
    --no-auto-r2) AUTO_R2="0"; shift ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

mkdir -p "$RECEIPTS_DIR" "$LOGS_DIR" "$WORKTREES_DIR" "$VENDOR_CACHE_DIR"
RUN_TAG="${SLICE:-unknown}-r${ROUND}"
if [[ "$DRY_RUN" == "1" ]]; then
  LOG_FILE="${LOGS_DIR}/${RUN_TAG}-dry-run.log"
  RECEIPT_FILE="${RECEIPTS_DIR}/${RUN_TAG}-dry-run.json"
else
  LOG_FILE="${LOGS_DIR}/${RUN_TAG}.log"
  RECEIPT_FILE="${RECEIPTS_DIR}/${RUN_TAG}-meta.json"
fi

if [[ -z "$SLICE" || -z "$SLOT" || -z "$CARD" || -z "$EXECUTOR" ]]; then
  sha="$(current_sha)"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "" "1" "$sha" "$ROUND" "missing required flags" "$LOG_FILE" "" "false"
  emit_result "BLOCKED" "${SLICE:-unknown}" "$sha" "$RECEIPT_FILE" "STOP: missing --slice/--slot/--card/--executor"
  exit 1
fi

if [[ "$SLOT" != "a" && "$SLOT" != "b" ]]; then
  sha="$(current_sha)"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "" "1" "$sha" "$ROUND" "invalid slot: $SLOT" "$LOG_FILE" "" "false"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: --slot must be a or b"
  exit 1
fi

if [[ "$ROUND" != "1" && "$ROUND" != "2" ]] || [[ "$MAX_ROUNDS" != "1" && "$MAX_ROUNDS" != "2" ]]; then
  sha="$(current_sha)"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "" "1" "$sha" "$ROUND" "invalid round bounds" "$LOG_FILE" "" "false"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: --round and --max-rounds must be 1 or 2"
  exit 1
fi

if ! MAPPED_MODEL="$(normalize_executor_model "$EXECUTOR")"; then
  sha="$(current_sha)"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "" "1" "$sha" "$ROUND" "disallowed executor: $EXECUTOR" "$LOG_FILE" "" "false"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: unsupported executor model ${EXECUTOR}"
  exit 1
fi

# Preflight: check shellcheck, validate-plan.py, PLAN_STATE.json, and GREEN inventory.
SKIP_PLAN_GATE="0"
if [[ "$DRY_RUN" == "1" && "$ENFORCE_PLAN_GATE" != "1" ]]; then
  SKIP_PLAN_GATE="1"
fi

PREFLIGHT_STATUS=""
PREFLIGHT_REASON=""
if ! preflight_plan_state "$SKIP_PLAN_GATE"; then
  sha="$(current_sha)"
  rca_class="SPEC_OR_PLAN_GAP"
  exit_code=2
  if [[ "$PREFLIGHT_STATUS" == "ENVIRONMENT" ]]; then
    rca_class="ENVIRONMENT"
    exit_code=3
  fi
  rca_file="$(write_rca "$rca_class" "$PREFLIGHT_STATUS" "$PREFLIGHT_STATUS" "$exit_code" "$sha" "$ROUND" "$PREFLIGHT_REASON" "$LOG_FILE")"
  write_meta_receipt "$RECEIPT_FILE" "$PREFLIGHT_STATUS" "$PREFLIGHT_STATUS" "$exit_code" "$sha" "$ROUND" "$PREFLIGHT_REASON" "$LOG_FILE" "$MAPPED_MODEL" "false"
  emit_result "$PREFLIGHT_STATUS" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: preflight ${PREFLIGHT_STATUS} (${PREFLIGHT_REASON}), rca=${rca_file}"
  exit "$exit_code"
fi

TOUCHES_MIG="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field touches_migrations)"
TOUCHES_MIG="${TOUCHES_MIG:-false}"
WRITESET_JSON="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field writeSet)"
NEW_TESTS_JSON="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field new_test_files)"
TASK_TITLE="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field title)"
INV_REL="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field context_inventory)"
IMPACT_INV_REQ="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 "$PROGRESS_PY" get "$SLICE" --field impact_inventory_required)"
IMPACT_INV_REQ="${IMPACT_INV_REQ:-false}"

if [[ -f "$CARD" ]]; then
  CARD_ABS="$(realpath "$CARD")"
elif [[ -f "${MAIN_CHECKOUT}/${CARD}" ]]; then
  CARD_ABS="$(realpath "${MAIN_CHECKOUT}/${CARD}")"
else
  sha="$(current_sha)"
  write_meta_receipt "$RECEIPT_FILE" "PLAN_GAP" "PLAN_GAP" "2" "$sha" "$ROUND" "card file not found: $CARD" "$LOG_FILE" "$MAPPED_MODEL" "$TOUCHES_MIG"
  emit_result "PLAN_GAP" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: card not found: ${CARD}"
  exit 2
fi

INV_ABS="${PLAN_DIR}/${INV_REL}"
INVARIANTS_ABS="${PLAN_DIR}/specs/14-invariants-and-non-regression.md"
WORKTREE="${WORKTREES_DIR}/${SLOT}"
BRANCH="pi/${SLICE}"

# Active slot count guard (hard max <= 2).
ACTIVE_COUNT=0
while IFS= read -r entry; do
  [[ -z "$entry" ]] && continue
  ACTIVE_COUNT=$((ACTIVE_COUNT + 1))
done < <(find "$WORKTREES_DIR" -mindepth 1 -maxdepth 1 -type d ! -name '.*' | sort)

if [[ "$DRY_RUN" == "1" ]]; then
  INT_SHA="$(current_sha "$INTEGRATION_DIR")"
  if [[ "$INT_SHA" == "0000000000000000000000000000000000000000" ]]; then
    INT_SHA="$(current_sha "$MAIN_CHECKOUT")"
  fi
  PLAN_GATE_INFO="$(SUPERVISOR_STATE_DIR="$STATE_DIR" SUPERVISOR_PLAN_DIR="$PLAN_DIR" python3 - "$PLAN_DIR" <<'PY'
import json, sys
from pathlib import Path
ps = json.loads((Path(sys.argv[1]) / "PLAN_STATE.json").read_text(encoding="utf-8"))
print(f"status={ps.get('status')} allow_execution={ps.get('allow_execution')}")
PY
)"
  {
    echo "[DRY-RUN] slice=${SLICE} slot=${SLOT} round=${ROUND}"
    echo "[DRY-RUN] plan_state=${PLAN_GATE_INFO}"
    echo "[DRY-RUN] integration=${INTEGRATION_DIR} sha=${INT_SHA}"
    echo "[DRY-RUN] worktree=${WORKTREE} branch=${BRANCH} active_worktrees=${ACTIVE_COUNT}/2"
    echo "[DRY-RUN] executor=${EXECUTOR} -> model=${MAPPED_MODEL}"
    echo "[DRY-RUN] touches_migrations=${TOUCHES_MIG}"
    echo "[DRY-RUN] card=${CARD_ABS}"
    echo "[DRY-RUN] context_inventory=${INV_ABS}"
    echo "[DRY-RUN] invariants=${INVARIANTS_ABS}"
    echo "[DRY-RUN] state_dir=${STATE_DIR}"
  } >"$LOG_FILE"
  write_meta_receipt "$RECEIPT_FILE" "OK" "OK" "0" "$INT_SHA" "$ROUND" "dry-run validated (${PLAN_GATE_INFO})" "$LOG_FILE" "$MAPPED_MODEL" "$TOUCHES_MIG"
  emit_result "OK" "$SLICE" "$INT_SHA" "$RECEIPT_FILE" "scripts/supervisor/run-slice.sh --slice ${SLICE} --slot ${SLOT} --card ${CARD} --executor ${MAPPED_MODEL} --round ${ROUND}"
  exit 0
fi

# Non-dry-run: ensure integration worktree exists on pi/integration.
if [[ ! -d "$INTEGRATION_DIR" ]]; then
  BASE_SHA="$(current_sha "$MAIN_CHECKOUT")"
  if git -C "$MAIN_CHECKOUT" show-ref --verify --quiet refs/heads/pi/integration; then
    git -C "$MAIN_CHECKOUT" worktree add "$INTEGRATION_DIR" pi/integration >>"$LOG_FILE" 2>&1
  else
    git -C "$MAIN_CHECKOUT" worktree add -b pi/integration "$INTEGRATION_DIR" "$BASE_SHA" >>"$LOG_FILE" 2>&1
  fi
fi

INT_BRANCH="$(git -C "$INTEGRATION_DIR" symbolic-ref --short HEAD 2>/dev/null || echo "")"
if [[ "$INT_BRANCH" != "pi/integration" ]]; then
  sha="$(current_sha "$INTEGRATION_DIR")"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "BLOCKED" "1" "$sha" "$ROUND" "integration worktree not on pi/integration (${INT_BRANCH})" "$LOG_FILE" "$MAPPED_MODEL" "$TOUCHES_MIG"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: ${INTEGRATION_DIR} must be on pi/integration"
  exit 1
fi

if [[ "$ROUND" == "1" && ! -d "$WORKTREE" && "$ACTIVE_COUNT" -ge 2 ]]; then
  sha="$(current_sha "$INTEGRATION_DIR")"
  write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "BLOCKED" "1" "$sha" "$ROUND" "active worker worktrees limit reached (${ACTIVE_COUNT}/2)" "$LOG_FILE" "$MAPPED_MODEL" "$TOUCHES_MIG"
  emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: worker worktree limit 2/2 reached"
  exit 1
fi

# Migration lane exclusivity (non-blocking).
MIG_LOCK_FILE="${STATE_DIR}/.migration.lock"
if [[ "$TOUCHES_MIG" == "true" ]]; then
  touch "$MIG_LOCK_FILE"
  exec 8>"$MIG_LOCK_FILE"
  if ! flock -n 8; then
    sha="$(current_sha "$INTEGRATION_DIR")"
    write_meta_receipt "$RECEIPT_FILE" "BLOCKED" "BLOCKED" "1" "$sha" "$ROUND" "migration lock busy" "$LOG_FILE" "$MAPPED_MODEL" "$TOUCHES_MIG"
    emit_result "BLOCKED" "$SLICE" "$sha" "$RECEIPT_FILE" "STOP: ${MIG_LOCK_FILE} busy"
    exit 1
  fi
fi

bounded_r1_r2_loop \
  "$WORKTREE" "$BRANCH" "$MAPPED_MODEL" "$TOUCHES_MIG" \
  "$WRITESET_JSON" "$NEW_TESTS_JSON" "$TASK_TITLE" \
  "$CARD_ABS" "$INV_ABS" "$INVARIANTS_ABS" "$IMPACT_INV_REQ"
