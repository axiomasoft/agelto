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

if [ "$ALARM" -ne 0 ]; then
  echo "=== RESULT: ALARM TRIGGERED ==="
  exit 2
fi
echo "=== RESULT: OK ==="
