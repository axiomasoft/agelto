<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchBillingSummary;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Enums\Llm\BillingMode;
use App\Enums\Llm\BudgetReservationState;
use App\Support\Database\SqlRow;
use DateTimeInterface;
use Illuminate\Support\Str;
use LogicException;

/**
 * SQL-репозиторий подтверждений биллинга провайдеров и сверки финансового учёта аккаунтов.
 */
final readonly class DirectBatchBillingRepository
{
    public function insertConfirmationIdempotent(
        string $source,
        string $provider,
        string $accountId,
        ?string $projectId,
        DateTimeInterface $periodStart,
        DateTimeInterface $periodEnd,
        string $currency,
        int $confirmedMicros,
        int $importVersion,
        string $importFingerprint,
        string $detailsJson,
    ): string {
        $start = $periodStart->format('Y-m-d H:i:s.uP');
        $end = $periodEnd->format('Y-m-d H:i:s.uP');

        $inserted = SqlRow::one(
            "INSERT INTO prc_llm_billing_confirmations (
                id,
                source,
                provider,
                account_id,
                project_id,
                period_start,
                period_end,
                currency,
                confirmed_micros,
                import_version,
                import_fingerprint,
                details_json,
                confirmed_at,
                created_at,
                updated_at
            ) VALUES (
                ?,
                ?,
                ?,
                ?,
                ?,
                ?::timestamptz,
                ?::timestamptz,
                ?,
                ?,
                ?,
                ?,
                ?::jsonb,
                clock_timestamp(),
                clock_timestamp(),
                clock_timestamp()
            )
            ON CONFLICT (
                source,
                provider,
                account_id,
                COALESCE(project_id, ''),
                period_start,
                period_end,
                currency,
                import_fingerprint
            )
            DO NOTHING
            RETURNING id",
            [
                (string) Str::uuid(),
                $source,
                $provider,
                $accountId,
                $projectId,
                $start,
                $end,
                $currency,
                $confirmedMicros,
                $importVersion,
                $importFingerprint,
                $detailsJson,
            ],
        );

        if ($inserted !== null) {
            return $inserted->string('id');
        }

        $existing = SqlRow::one(
            "SELECT id
             FROM prc_llm_billing_confirmations
             WHERE source = ?
               AND provider = ?
               AND account_id = ?
               AND COALESCE(project_id, '') = COALESCE(?, '')
               AND period_start = ?::timestamptz
               AND period_end = ?::timestamptz
               AND currency = ?
               AND import_fingerprint = ?
             LIMIT 1",
            [
                $source,
                $provider,
                $accountId,
                $projectId,
                $start,
                $end,
                $currency,
                $importFingerprint,
            ],
        );

        return $existing?->string('id') ?? throw new LogicException('Billing confirmation missing after conflict.');
    }

    public function summarizeForAccount(
        string $provider,
        string $accountId,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $currency,
        string $granularity,
    ): DirectBatchBillingSummary {
        $fromTs = $from->format('Y-m-d H:i:s.uP');
        $toTs = $to->format('Y-m-d H:i:s.uP');

        $billingModeExpr = "COALESCE(NULLIF(q.context_json->>'billing_mode', ''), NULLIF(q.context_json->'options'->>'billing_mode', ''), a.billing_mode)";
        $catalogIdExpr = "COALESCE(NULLIF(q.context_json->>'catalog_account_id', ''), NULLIF(b.pricing_snapshot->>'catalog_account_id', ''))";

        $callNotSent = ProviderCallOutcome::NOT_SENT;
        $billingModeSubscriptionQuota = BillingMode::SubscriptionQuota->value;
        $budgetReserved = BudgetReservationState::Reserved->value;
        $ledgerRow = SqlRow::one(
            "SELECT
                COALESCE(SUM(
                    CASE
                        WHEN {$billingModeExpr} = '{$billingModeSubscriptionQuota}' THEN 0::bigint
                        WHEN b.state = '{$budgetReserved}' THEN ceil(b.upper_bound * 1000000)::bigint
                        ELSE 0::bigint
                    END
                ), 0::bigint) AS reserved_upper_bound_micros,
                COALESCE(SUM(
                    CASE
                        WHEN {$billingModeExpr} = '{$billingModeSubscriptionQuota}' OR c.outcome = '{$callNotSent}' THEN 0::bigint
                        ELSE round(COALESCE(c.cost_actual, b.settled_amount, 0) * 1000000)::bigint
                    END
                ), 0::bigint) AS estimated_usage_cost_micros
             FROM llm_provider_calls c
             JOIN llm_providers p ON p.id = c.provider_id
             JOIN llm_provider_requests q ON q.logical_request_id = c.logical_request_id
             JOIN llm_budget_reservations b ON b.id = c.reservation_id
             JOIN llm_budget_periods t ON t.id = b.period_id
             LEFT JOIN prc_direct_batch_items dbi ON dbi.physical_call_id = c.physical_call_id
             LEFT JOIN llm_accounts a ON a.id = CASE
                 WHEN ({$catalogIdExpr}) ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                 THEN ({$catalogIdExpr})::uuid
             END
             WHERE p.code = ?
               AND c.account_id = ?
               AND t.currency = ?
               AND COALESCE(c.sent_at, c.send_claimed_at, dbi.created_at) >= ?::timestamptz
               AND COALESCE(c.sent_at, c.send_claimed_at, dbi.created_at) < ?::timestamptz",
            [
                $provider,
                $accountId,
                $currency,
                $fromTs,
                $toTs,
            ],
        );

        $confirmRow = SqlRow::one(
            "SELECT
                COUNT(*) AS row_count,
                COALESCE(SUM(latest.confirmed_micros), 0::bigint) AS confirmed_micros
             FROM (
                 SELECT DISTINCT ON (
                     source,
                     provider,
                     account_id,
                     COALESCE(project_id, ''),
                     period_start,
                     period_end,
                     currency
                 ) confirmed_micros
                 FROM prc_llm_billing_confirmations
                 WHERE provider = ?
                   AND account_id = ?
                   AND currency = ?
                   AND period_start >= ?::timestamptz
                   AND period_end <= ?::timestamptz
                 ORDER BY
                     source,
                     provider,
                     account_id,
                     COALESCE(project_id, ''),
                     period_start,
                     period_end,
                     currency,
                     import_version DESC,
                     confirmed_at DESC
             ) AS latest",
            [
                $provider,
                $accountId,
                $currency,
                $fromTs,
                $toTs,
            ],
        );

        $reservedUpperBoundMicros = $ledgerRow !== null ? $ledgerRow->int('reserved_upper_bound_micros') : 0;
        $estimatedUsageCostMicros = $ledgerRow !== null ? $ledgerRow->int('estimated_usage_cost_micros') : 0;
        $hasConfirmations = $confirmRow !== null && $confirmRow->int('row_count') > 0;
        $confirmedBillingMicros = $hasConfirmations ? $confirmRow->int('confirmed_micros') : null;
        $deltaMicros = $confirmedBillingMicros !== null ? $confirmedBillingMicros - $estimatedUsageCostMicros : null;

        return new DirectBatchBillingSummary(
            reservedUpperBoundMicros: $reservedUpperBoundMicros,
            estimatedUsageCostMicros: $estimatedUsageCostMicros,
            confirmedBillingMicros: $confirmedBillingMicros,
            granularity: $granularity,
            deltaMicros: $deltaMicros,
        );
    }
}
