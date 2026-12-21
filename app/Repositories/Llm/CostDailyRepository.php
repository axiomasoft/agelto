<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Идемпотентная дневная агрегация вызовов LLM из `llm_provider_calls` (read-only)
 * в постоянную витрину `llm_cost_daily`.
 *
 * Правило учёта (guidelines.md §2): для `billing_mode = 'subscription_quota'`
 * агрегируются только вызовы и токены; `cost_micros` всегда остаётся `NULL`.
 */
final readonly class CostDailyRepository
{
    public function rollupDate(DateTimeImmutable $day): int
    {
        $utcStart = $day->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0, 0);
        $utcEnd = $utcStart->modify('+1 day');

        $fromTs = $utcStart->format('Y-m-d H:i:s.uP');
        $toTs = $utcEnd->format('Y-m-d H:i:s.uP');

        return DB::affectingStatement(
            <<<'SQL'
                WITH call_facts AS (
                    SELECT
                        (c.response_at AT TIME ZONE 'UTC')::date AS day,
                        p.code AS provider,
                        c.model AS model,
                        COALESCE(
                            NULLIF(q.context_json->>'billing_mode', ''),
                            NULLIF(q.context_json->'options'->>'billing_mode', ''),
                            a.billing_mode,
                            (
                                SELECT a2.billing_mode
                                FROM llm_accounts a2
                                WHERE a2.provider_id = c.provider_id
                                  AND a2.budget_account_id = c.account_id
                                ORDER BY a2.created_at DESC
                                LIMIT 1
                            ),
                            'unknown'
                        ) AS billing_mode,
                        CASE
                            WHEN c.usage_status = 'known' AND c.usage IS NOT NULL THEN
                                COALESCE((c.usage->>'uncached_input')::bigint, 0)
                                + COALESCE((c.usage->>'cached_input')::bigint, 0)
                                + COALESCE((c.usage->>'cache_write_30m')::bigint, 0)
                                + COALESCE((c.usage->>'cache_write_12h')::bigint, 0)
                            ELSE 0::bigint
                        END AS input_tokens,
                        CASE
                            WHEN c.usage_status = 'known' AND c.usage IS NOT NULL THEN
                                COALESCE((c.usage->>'output')::bigint, 0)
                                + COALESCE((c.usage->>'thinking')::bigint, 0)
                            ELSE 0::bigint
                        END AS output_tokens,
                        COALESCE(c.cost_actual, b.settled_amount, 0::numeric) AS cost_usd
                    FROM llm_provider_calls c
                    JOIN llm_providers p ON p.id = c.provider_id
                    JOIN llm_provider_requests q ON q.logical_request_id = c.logical_request_id
                    LEFT JOIN llm_budget_reservations b ON b.id = c.reservation_id
                    LEFT JOIN llm_accounts a ON a.id = CASE
                        WHEN (COALESCE(NULLIF(q.context_json->>'catalog_account_id', ''), NULLIF(b.pricing_snapshot->>'catalog_account_id', '')))
                             ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                        THEN (COALESCE(NULLIF(q.context_json->>'catalog_account_id', ''), NULLIF(b.pricing_snapshot->>'catalog_account_id', '')))::uuid
                    END
                    WHERE c.response_at IS NOT NULL
                      AND c.response_at >= ?::timestamptz
                      AND c.response_at < ?::timestamptz
                      AND c.outcome IS DISTINCT FROM 'not_sent'
                )
                INSERT INTO llm_cost_daily (
                    day,
                    provider,
                    model,
                    billing_mode,
                    calls_count,
                    input_tokens,
                    output_tokens,
                    cost_micros,
                    updated_at
                )
                SELECT
                    day,
                    provider,
                    model,
                    billing_mode,
                    COUNT(*)::bigint AS calls_count,
                    COALESCE(SUM(input_tokens), 0)::bigint AS input_tokens,
                    COALESCE(SUM(output_tokens), 0)::bigint AS output_tokens,
                    CASE
                        WHEN billing_mode = 'subscription_quota' THEN NULL::bigint
                        ELSE round(COALESCE(SUM(cost_usd), 0::numeric) * 1000000)::bigint
                    END AS cost_micros,
                    clock_timestamp() AS updated_at
                FROM call_facts
                GROUP BY day, provider, model, billing_mode
                ORDER BY day, provider, model, billing_mode
                ON CONFLICT (day, provider, model, billing_mode) DO UPDATE SET
                    calls_count = EXCLUDED.calls_count,
                    input_tokens = EXCLUDED.input_tokens,
                    output_tokens = EXCLUDED.output_tokens,
                    cost_micros = EXCLUDED.cost_micros,
                    updated_at = EXCLUDED.updated_at
                SQL,
            [$fromTs, $toTs],
        );
    }
}
