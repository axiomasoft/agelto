<?php

declare(strict_types=1);

namespace App\Services\Llm\Billing;

use App\Dto\Llm\Requests\CostMath;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Models\Llm\LlmAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Queries spend and exposure windows from the durable LLM financial ledger using exact BCMath (zero floats).
 */
final readonly class AccountSpendWindowReader
{
    /**
     * @return numeric-string|null
     */
    public function accountRemainingMicros(LlmAccount $account): ?string
    {
        if ($account->credit_deposited_micros === null) {
            return null;
        }

        $deposited = (string) $account->credit_deposited_micros;
        $ledgerSpent = (string) $account->ledger_spent_micros;
        $reportedSpent = (string) ($account->provider_reported_spent_micros ?? 0);
        $ledgerReserved = (string) $account->ledger_reserved_micros;

        $periodRow = DB::selectOne(
            'SELECT COALESCE(SUM(spent), 0)::numeric(24,8) AS spent, COALESCE(SUM(reserved), 0)::numeric(24,8) AS reserved
             FROM llm_budget_periods WHERE account_id = ?',
            [$account->budget_account_id],
        );

        $periodSpent = $this->rowAmountMicros($periodRow, 'spent');
        $periodReserved = $this->rowAmountMicros($periodRow, 'reserved');

        $openReservedRow = DB::selectOne(
            "SELECT COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
             FROM llm_provider_calls c
             JOIN llm_budget_reservations r ON r.id = c.reservation_id
             WHERE c.account_id = ?
               AND r.state = 'reserved'
               AND c.outcome IS DISTINCT FROM 'not_sent'",
            [$account->budget_account_id],
        );
        $openReserved = $this->rowAmountMicros($openReservedRow, 'amount');

        $spent = self::maxNumeric($ledgerSpent, $reportedSpent, $periodSpent);
        $reserved = self::maxNumeric($ledgerReserved, $periodReserved, $openReserved);

        $remaining = bcsub(bcsub($deposited, $spent, 0), $reserved, 0);

        return bccomp($remaining, '0', 0) > 0 ? $remaining : '0';
    }

    /**
     * @return numeric-string
     */
    public function accountDailySpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $nowUtc = $now->utc();
        $dayStart = $nowUtc->startOfDay();
        $ledgerTotal = $this->sumCallsMicros($account->budget_account_id, $dayStart, $nowUtc);
        $unsentReserved = $this->sumUnsentReservedMicros($account->budget_account_id);

        $best = $ledgerTotal;
        foreach ($account->quotaSnapshots as $snapshot) {
            if ($snapshot->daily_budget_used_micros === null) {
                continue;
            }
            $snapshotAt = ($snapshot->probed_at ?? $snapshot->synced_at)->utc();
            if ($snapshotAt->lt($dayStart) || $snapshotAt->gt($nowUtc)) {
                continue;
            }

            $snapshotUsed = (string) $snapshot->daily_budget_used_micros;
            $incurredAtSnapshot = $this->sumSentOrClaimedMicros($account->budget_account_id, $dayStart, $snapshotAt, inclusiveStart: true);
            $incurredAfterSnapshot = $this->sumSentOrClaimedMicros($account->budget_account_id, $snapshotAt, $nowUtc, inclusiveStart: false);

            $reconciledAtSnapshot = bccomp($incurredAtSnapshot, $snapshotUsed, 0) >= 0 ? $incurredAtSnapshot : $snapshotUsed;
            $candidateTotal = bcadd(bcadd($reconciledAtSnapshot, $incurredAfterSnapshot, 0), $unsentReserved, 0);

            if (bccomp($candidateTotal, $best, 0) > 0) {
                $best = $candidateTotal;
            }
        }

        return $best;
    }

    /**
     * @return numeric-string
     */
    public function globalDailySpentMicros(CarbonImmutable $now): string
    {
        $dayStart = $now->utc()->startOfDay();

        return $this->sumCallsMicros(null, $dayStart, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountTenMinSpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $from = $now->utc()->subMinutes(10);

        return $this->sumCallsMicros($account->budget_account_id, $from, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountHourlySpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $from = $now->utc()->subHour();

        return $this->sumCallsMicros($account->budget_account_id, $from, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountWindowLedgerSpentMicros(LlmAccount $account, CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $this->sumCallsMicros($account->budget_account_id, $from->utc(), $to->utc(), settledOnly: true);
    }

    /**
     * @return list<array{account_id: string, currency: string, amount_micros: numeric-string}>
     */
    public function unknownExposureByAccountCurrency(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT p.account_id, p.currency, COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM llm_provider_requests q
            JOIN llm_provider_calls c ON c.logical_request_id = q.logical_request_id
            JOIN llm_budget_reservations r ON r.id = c.reservation_id
            JOIN llm_budget_periods p ON p.id = r.period_id
            WHERE r.state = 'reserved'
              AND q.state IN ('unknown', 'abandoned_unknown')
            GROUP BY p.account_id, p.currency
            ORDER BY p.account_id, p.currency
        SQL);

        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->account_id ?? null) || ! is_string($row->currency ?? null)) {
                continue;
            }
            $usd = isset($row->amount) && is_string($row->amount)
                ? FinancialAmount::normalize($row->amount)
                : '0.00000000';

            $result[] = [
                'account_id' => $row->account_id,
                'currency' => $row->currency,
                'amount_micros' => (string) CostMath::usdStringToMicros($usd),
            ];
        }

        return $result;
    }

    /**
     * Converts a decimal amount in $currency to USD (8 decimal places) using $usdToRubRate
     * for RUB, returning null when the currency has no configured FX rate.
     *
     * @param  numeric-string  $amount
     * @return numeric-string|null
     */
    public static function normalizeAmountToUsd(string $amount, string $currency, float $usdToRubRate): ?string
    {
        $normalized = FinancialAmount::normalize($amount);
        if ($currency === 'USD') {
            return $normalized;
        }
        if ($currency === 'RUB' && is_finite($usdToRubRate) && $usdToRubRate > 0.0) {
            $encoded = json_encode($usdToRubRate, JSON_PRESERVE_ZERO_FRACTION);
            $rateStr = is_string($encoded) ? FinancialAmount::normalize($encoded) : '0.00000000';
            if (bccomp($rateStr, '0', 8) > 0) {
                return FinancialAmount::normalize(bcdiv($normalized, $rateStr, 8));
            }
        }

        return null;
    }

    /**
     * @return numeric-string
     */
    public function totalUnknownExposureMicros(): string
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM llm_budget_reservations r
            JOIN llm_provider_calls c ON c.reservation_id = r.id
            JOIN llm_provider_requests q ON q.logical_request_id = c.logical_request_id
            WHERE r.state = 'reserved'
              AND q.state IN ('unknown', 'abandoned_unknown')
        SQL);

        $usd = is_object($row) && isset($row->amount) && is_string($row->amount)
            ? FinancialAmount::normalize($row->amount)
            : '0.00000000';

        return (string) CostMath::usdStringToMicros($usd);
    }

    /**
     * Authoritative settled + in-flight reserved spend for a document version across analysis runs.
     *
     * @return numeric-string
     */
    public function documentSpentMicros(int $documentVersionId): string
    {
        $hasRuns = Schema::hasTable('prc_analysis_runs') && Schema::hasTable('prc_analysis_llm_requests');
        $hasSettings = Schema::hasTable('prc_settings');

        if (! $hasRuns && ! $hasSettings) {
            return '0';
        }

        $clauses = [];
        $bindings = [];

        if ($hasRuns) {
            $clauses[] = <<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM prc_analysis_llm_requests alr
                    JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
                    WHERE alr.physical_call_id = c.physical_call_id
                      AND ar.document_version_id = ?
                )
            SQL;
            $bindings[] = $documentVersionId;
        }

        if ($hasSettings) {
            $clauses[] = <<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM prc_settings s
                    WHERE s."group" = 'llm_call_document_scope'
                      AND s.name = c.physical_call_id::text
                      AND (s.payload->>'document_version_id')::bigint = ?
                )
            SQL;
            $bindings[] = $documentVersionId;
        }

        $whereScope = implode(' OR ', $clauses);
        $row = DB::selectOne(<<<SQL
            SELECT COALESCE(SUM(
                COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)
            ), 0)::numeric(24,8) AS amount
            FROM llm_provider_calls c
            JOIN llm_budget_reservations r ON r.id = c.reservation_id
            WHERE ({$whereScope})
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, $bindings);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumSentOrClaimedMicros(string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $inclusiveStart): string
    {
        $startOp = $inclusiveStart ? '>=' : '>';
        $row = DB::selectOne(<<<SQL
            SELECT COALESCE(SUM(
                COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)
            ), 0)::numeric(24,8) AS amount
            FROM llm_provider_calls c
            JOIN llm_budget_reservations r ON r.id = c.reservation_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) {$startOp} ?::timestamptz
              AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, [
            $budgetAccountId,
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ]);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumUnsentReservedMicros(string $budgetAccountId): string
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM llm_provider_calls c
            JOIN llm_budget_reservations r ON r.id = c.reservation_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) IS NULL
              AND r.state = 'reserved'
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, [$budgetAccountId]);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumCallsMicros(?string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $settledOnly = false): string
    {
        $amountExpr = $settledOnly
            ? 'COALESCE(c.cost_actual, r.settled_amount, 0)'
            : "COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)";

        $timeClause = $settledOnly
            ? 'COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
               AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
               AND r.state = \'settled\''
            : '((COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
                 AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz)
                OR (COALESCE(c.sent_at, c.send_claimed_at) IS NULL AND r.state = \'reserved\'))';

        $sql = "SELECT COALESCE(SUM({$amountExpr}), 0)::numeric(24,8) AS amount
                FROM llm_provider_calls c
                JOIN llm_budget_reservations r ON r.id = c.reservation_id
                WHERE {$timeClause}
                  AND c.outcome IS DISTINCT FROM 'not_sent'";

        $bindings = [
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ];

        if ($budgetAccountId !== null) {
            $sql .= ' AND c.account_id = ?';
            $bindings[] = $budgetAccountId;
        }

        $row = DB::selectOne($sql, $bindings);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function rowAmountMicros(mixed $row, string $field): string
    {
        $raw = is_object($row) && isset($row->{$field}) ? $row->{$field} : null;
        $usd = is_string($raw) || is_int($raw) || is_float($raw)
            ? FinancialAmount::normalize((string) $raw)
            : '0.00000000';

        return (string) CostMath::usdStringToMicros($usd);
    }

    /**
     * @param  numeric-string  ...$values
     * @return numeric-string
     */
    private static function maxNumeric(string ...$values): string
    {
        $best = '0';
        foreach ($values as $value) {
            if (bccomp($value, $best, 0) > 0) {
                $best = $value;
            }
        }

        return $best;
    }
}
