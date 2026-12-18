#!/usr/bin/env bash
set -euo pipefail

ALARM=0
alarm() {
  echo "!!! ALARM: $1"
  ALARM=1
}

echo "=== 1. DISK ==="
DISK_LINE=$(df -h / | tail -n 1)
DISK_PCT=$(df / | tail -n 1 | awk '{print $5}' | tr -d '%')
echo "$DISK_LINE"
if [ "$DISK_PCT" -ge 90 ]; then
  alarm "Disk usage is ${DISK_PCT}% (>= 90%)"
fi

echo "=== 2. ESTIMATES (KPI) ==="
EST_30M=$(docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT count(*) FROM prc_estimates WHERE created_at > now() - interval '30 minutes';")
EST_24H=$(docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT count(*) || ' estimates / ' || count(DISTINCT procurement_id) || ' procurements' FROM prc_estimates WHERE created_at > now() - interval '24 hours';")
echo "estimates_30m=${EST_30M} | estimates_24h=${EST_24H}"

echo "=== 3. HANDLER HOLDS (ACTIVE) ==="
HOLDS=$(docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT stage || '@' || handler_version || ' held_at=' || COALESCE(held_at::text,'?') FROM prc_process_handler_holds WHERE state='held' AND handler_version NOT IN ('analysis/1','analysis/2');")
if [ -n "$HOLDS" ]; then
  echo "$HOLDS"
  alarm "Active handler_hold on current handler version!"
else
  echo "none (active versions healthy)"
fi

echo "=== 4. QUEUE READY ==="
docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT stage, count(*) FROM prc_process_work WHERE state='ready' GROUP BY stage ORDER BY stage;"
EXT_READY=$(docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT count(*) FROM prc_process_work WHERE stage='extraction' AND state='ready';")
if [ "$EXT_READY" -ge 10 ] && [ "$EST_30M" -eq 0 ]; then
  alarm "extraction has ${EXT_READY} ready tasks, but 0 new estimates in 30m!"
fi

echo "=== 5. EXTRACTION 30M ==="
docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT state, COALESCE(reason_code,'ok'), count(*) FROM prc_process_work WHERE stage='extraction' AND updated_at > now() - interval '30 minutes' AND created_at > now() - interval '24 hours' GROUP BY 1,2 ORDER BY 3 DESC;"

echo "=== 6. AGENTHUB 30M ==="
docker exec agenthub-agenthub-postgres-1 psql -U agenthub -d agenthub -tAc "SELECT requested_model, requested_effort, status, COALESCE(error_code,'ok'), count(*) FROM execution_jobs WHERE created_at > now() - interval '30 minutes' GROUP BY 1,2,3,4 ORDER BY 5 DESC;"

echo "=== 7. BROWSEHUB 5M ==="
docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "SELECT status, COALESCE(error_code,'ok'), count(*) FROM bh_tasks WHERE updated_at > now() - interval '5 minutes' GROUP BY 1,2 ORDER BY 3 DESC;"

echo "=== 8. LLM RESERVATIONS ==="
RECON=$(docker exec agelto_dev-app-1 php artisan llm:reservations:reconcile --dry-run | tail -n 1)
echo "$RECON"
if ! echo "$RECON" | grep -q "matched=0"; then
  alarm "Stale LLM reservations detected: $RECON"
fi

echo "=== 9. ESTIMATE QUALITY & COMPLETENESS (2H) ==="
BAD_EST=$(docker exec agelto_dev-postgres-1 psql -U agelto -d agelto -tAc "
SELECT e.id || ' (items=' || COALESCE(s.cnt, 0) || ', sum=' || COALESCE(round(s.sum_price, 2), 0) || ', total=' || COALESCE(round(e.total_amount, 2), 0) || ')'
FROM prc_estimates e
LEFT JOIN (
  SELECT estimate_id, count(*) AS cnt, sum(COALESCE(total_price_curr, total_price_base, 0)) AS sum_price
  FROM prc_estimate_items
  GROUP BY estimate_id
) s ON s.estimate_id = e.id
WHERE e.created_at > now() - interval '2 hours'
  AND (
    COALESCE(s.cnt, 0) = 0
    OR (e.total_amount IS NOT NULL AND e.total_amount > 0 AND COALESCE(s.sum_price, 0) < e.total_amount * 0.85)
  )
ORDER BY e.id DESC
LIMIT 10;
")
if [ -n "$BAD_EST" ]; then
  echo "$BAD_EST"
  alarm "Incomplete/zero-item estimates detected in last 2h!"
else
  echo "ok (no 0-item or >15% sum-loss estimates in last 2h)"
fi

echo "=== 10. ASTRA REVIEW (60 MINUTES) ==="
docker exec agelto_dev-postgres-1 psql -X -A -v ON_ERROR_STOP=1 -P "null=(none)" -U agelto -d agelto -c "
SELECT unprocessable_reason, count(*) AS documents,
       array_agg(id ORDER BY id) AS document_ids
FROM prc_documents
WHERE status = 'unprocessable' AND created_at >= now() - interval '60 minutes'
GROUP BY unprocessable_reason
ORDER BY documents DESC, unprocessable_reason;

SELECT stage, state, reason_code, last_error_code, count(*) AS works,
       array_agg(id ORDER BY id) AS work_ids
FROM prc_process_work
WHERE state IN ('blocked', 'failed_item', 'deferred') AND created_at >= now() - interval '60 minutes'
GROUP BY stage, state, reason_code, last_error_code
ORDER BY works DESC, stage, state, reason_code, last_error_code;
"

echo "=== 11. CORE CONTAINERS & DAEMON HEALTH ==="
for c in agelto_dev-horizon-1 agelto_dev-horizon-prepare-1 agelto_dev-process-feeder-1 agelto_dev-process-relay-1; do
  st=$(docker inspect --format '{{.State.Status}}' "$c" 2>/dev/null || echo "missing")
  hl=$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$c" 2>/dev/null || echo "unknown")
  echo "$c=$st (health=$hl)"
  if [ "$st" != "running" ] || [ "$hl" = "unhealthy" ]; then
    echo "!!! ALARM: Container $c is $st / health=$hl"
    ALARM=1
  fi
done
if ! docker exec agelto_dev-app-1 php artisan process:daemon feed --health >/dev/null 2>&1; then
  echo "!!! ALARM: process:daemon feed is UNHEALTHY"
  ALARM=1
fi
PREP_READY=$(docker exec -i agelto_dev-postgres-1 psql -U agelto -d agelto -tA -c "SELECT count(*) FROM prc_process_work WHERE stage='prepare' AND state='ready';" 2>/dev/null || echo 0)
AH_30M=$(docker exec -i agenthub-agenthub-postgres-1 psql -U agenthub -d agenthub -tA -c "SELECT count(*) FROM execution_jobs WHERE created_at >= now() - interval '30 minutes';" 2>/dev/null || echo 0)
if [ "${PREP_READY:-0}" -gt 0 ] && [ "${AH_30M:-0}" -eq 0 ]; then
  echo "!!! ALARM: Pipeline stalled (prepare_ready=$PREP_READY, agenthub_jobs_30m=0)"
  ALARM=1
fi

if [ "$ALARM" -ne 0 ]; then
  echo "=== RESULT: ALARM TRIGGERED ==="
  exit 2
fi
echo "=== RESULT: OK ==="
