<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Requests;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\Execution\RuntimeNamespace;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisRepairRepository
{
    private const string RUN_REPAIR_STATE_GROUP = RuntimeNamespace::LlmRunRepairState->value;

    private const string DOC_REPAIR_STATE_GROUP = RuntimeNamespace::LlmDocRepairState->value;

    public const string BUDGET_FRACTION = '0.35';

    public function __construct(
        private PipelineRunStateRepository $runStates,
    ) {}

    /**
     * Попытки и обе суммы используют один и тот же список физических вызовов ремонта.
     * Проверку допуска перед отправкой повторяет authorizeAndReserveRepair под блокировкой.
     *
     * @return array{attempts: int, primary_cost_usd: ?string, cumulative_cost_usd: numeric-string}
     */
    public function documentRepairBudget(int $documentVersionId): array
    {
        $state = $this->docRepairState($documentVersionId);

        return [
            'attempts' => $state['attempts'],
            'primary_cost_usd' => $this->primaryCostExcludingRepairs($documentVersionId, $state['physical_call_ids']),
            'cumulative_cost_usd' => $this->repairCostFromState($state),
        ];
    }

    public function settledPrimaryCostUsd(int $documentVersionId): ?string
    {
        return $this->primaryCostExcludingRepairs($documentVersionId, $this->docRepairState($documentVersionId)['physical_call_ids']);
    }

    /** @param list<string> $repairCallIds */
    private function primaryCostExcludingRepairs(int $documentVersionId, array $repairCallIds): ?string
    {
        $exclude = $repairCallIds === [] ? '' : ' AND c.physical_call_id::text NOT IN ('.LedgerRow::placeholders(count($repairCallIds)).')';

        // По одной связи и одному резерву на physical_call_id (UNIQUE). SUM без строк
        // даёт NULL, оплаченный ноль сохраняется. Как в bcadd, масштаб ограничиваем до сложения.
        return LedgerRow::one(
            "SELECT sum(trunc(NULLIF(COALESCE(c.cost_actual, b.settled_amount), 'NaN'::numeric), 8))::text AS settled_cost
             FROM prc_analysis_runs r
             JOIN prc_analysis_llm_requests l ON l.analysis_run_id = r.id
             JOIN llm_provider_calls c ON c.physical_call_id = l.physical_call_id
             LEFT JOIN llm_budget_reservations b ON b.operation_id = c.physical_call_id
             WHERE r.document_version_id = ?".$exclude,
            [$documentVersionId, ...$repairCallIds],
        )?->nullableString('settled_cost');
    }

    /** @return numeric-string */
    public function cumulativeRepairCostUsd(int $documentVersionId): string
    {
        return $this->repairCostFromState($this->docRepairState($documentVersionId));
    }

    /**
     * @param  array{physical_call_ids: list<string>, reserved_cost_usd: numeric-string, reserved_by_key_cost_usd: numeric-string, ...}  $state
     * @return numeric-string
     */
    private function repairCostFromState(array $state): string
    {
        $ids = [];
        foreach ($state['physical_call_ids'] as $id) {
            try {
                $ids[] = (new ProcessUuid($id))->value;
            } catch (\InvalidArgumentException) {
                // Нестандартный идентификатор не совпадал с UUID::text. Резерв остаётся в силе.
                continue;
            }
        }
        if ($ids === []) {
            return $state['reserved_cost_usd'];
        }
        $placeholders = LedgerRow::placeholders(count($ids));
        $ledger = LedgerRow::one(
            "SELECT count(*) AS known,
                    sum(trunc(NULLIF(COALESCE(c.cost_actual, b.settled_amount, b.upper_bound), 'NaN'::numeric), 8))::text AS cost
             FROM llm_provider_calls c
             LEFT JOIN llm_budget_reservations b ON b.operation_id = c.physical_call_id
             WHERE c.physical_call_id IN ({$placeholders})",
            $ids,
        );
        if ($ledger === null || $ledger->int('known') === 0) {
            return $state['reserved_cost_usd'];
        }

        $sum = $ledger->nullableString('cost');
        $sum = is_numeric($sum) ? $sum : '0.00000000';
        $reserved = $state['reserved_by_key_cost_usd'];

        return bccomp($sum, $reserved, 8) >= 0 ? $sum : $reserved;
    }

    public function documentRepairAttempts(int $documentVersionId): int
    {
        return $this->docRepairState($documentVersionId)['attempts'];
    }

    /**
     * Atomically checks document-level max-1 repair limit and 35% budget allowance, and reserves
     * before dispatching to the provider ledger. Idempotent for an identical `$repairKey`.
     *
     * @return array{allowed: bool, reason: string, attempts: int, cumulative_cost_usd: string}
     */
    public function authorizeAndReserveRepair(
        int $documentVersionId,
        string $repairKey,
        ?string $primaryCostUsd,
        ?string $repairUpperBoundUsd,
        int $maxReasks = 1,
        ?string $physicalCallId = null,
        string $budgetFraction = self::BUDGET_FRACTION,
        bool $resolvePrimaryCost = false,
    ): array {
        $runner = function () use ($documentVersionId, $repairKey, $primaryCostUsd, $repairUpperBoundUsd, $maxReasks, $physicalCallId, $budgetFraction, $resolvePrimaryCost): array {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [7_100_000_000 + $documentVersionId]);
            }

            $state = $this->docRepairState($documentVersionId);
            if ($resolvePrimaryCost && $primaryCostUsd === null) {
                $primaryCostUsd = $this->primaryCostExcludingRepairs($documentVersionId, $state['physical_call_ids']);
            }
            $effectiveLimit = min(1, max(0, $maxReasks));
            $cumulative = $this->repairCostFromState($state);

            $replay = $repairKey !== '' && in_array($repairKey, $state['reserved_keys'], true);
            if ($effectiveLimit === 0 || (! $replay && $state['attempts'] >= $effectiveLimit)) {
                $state['last_reason'] = 'reask_exhausted';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'reask_exhausted',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            if ($repairKey === '' || ! is_numeric($primaryCostUsd) || ! is_numeric($repairUpperBoundUsd)
                || ! is_numeric($budgetFraction) || preg_match('/^\d+(?:\.\d{1,8})?$/D', $budgetFraction) !== 1
                || preg_match('/^\d+(?:\.\d{1,8})?$/D', $primaryCostUsd) !== 1
                || preg_match('/^\d+(?:\.\d{1,8})?$/D', $repairUpperBoundUsd) !== 1
                || bccomp($primaryCostUsd, '0', 8) <= 0 || bccomp($repairUpperBoundUsd, '0', 8) <= 0) {
                $state['last_reason'] = 'budget_pricing_unavailable';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'budget_pricing_unavailable',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            $fraction = bccomp($budgetFraction, self::BUDGET_FRACTION, 8) < 0 ? $budgetFraction : self::BUDGET_FRACTION;
            $allowance = bcmul($primaryCostUsd, $fraction, 8);
            $projected = $replay ? $cumulative : bcadd($cumulative, $repairUpperBoundUsd, 8);
            if (bccomp($projected, $allowance, 8) > 0
                || ($replay && bccomp($repairUpperBoundUsd, $state['reserved_cost_usd'], 8) > 0)) {
                $state['last_reason'] = 'budget_cap_exceeded';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'budget_cap_exceeded',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            if ($replay) {
                if ($physicalCallId !== null && $physicalCallId !== '') {
                    $this->recordRepairPhysicalCall($documentVersionId, $physicalCallId);
                }

                return [
                    'allowed' => true,
                    'reason' => 'reask_approved',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            $state['attempts']++;
            $state['reserved_cost_usd'] = $projected;
            $state['reserved_by_key_cost_usd'] = $projected;
            $state['last_reason'] = 'reask_approved';
            $state['reserved_keys'][] = $repairKey;
            if ($physicalCallId !== null && $physicalCallId !== '' && ! in_array($physicalCallId, $state['physical_call_ids'], true)) {
                $state['physical_call_ids'][] = $physicalCallId;
            }
            $this->persistDocRepairState($documentVersionId, $state);

            return [
                'allowed' => true,
                'reason' => 'reask_approved',
                'attempts' => $state['attempts'],
                'cumulative_cost_usd' => $projected,
            ];
        };

        return DB::transactionLevel() > 0 ? $runner() : DB::transaction($runner);
    }

    public function recordRepairPhysicalCall(int $documentVersionId, string $physicalCallId): void
    {
        CallerTransaction::require('Repair call binding');
        $state = $this->docRepairState($documentVersionId);
        if ($state['attempts'] !== 1 || $physicalCallId === '') {
            throw new OperationDenied('reask_exhausted');
        }
        if (in_array($physicalCallId, $state['physical_call_ids'], true)) {
            return;
        }
        // A logical replay is not a second paid allowance. Only proven free attempts
        // may be replaced. A missing or unresolved ledger row is not evidence.
        if ($state['physical_call_ids'] !== []) {
            $free = DB::table('llm_provider_calls')
                ->whereIn('physical_call_id', $state['physical_call_ids'])
                ->whereIn('outcome', ['not_sent', 'known_retryable_nonbillable', 'known_nonbillable_cache_miss'])
                ->where('cost_actual', 0)
                ->count();
            if ($free !== count($state['physical_call_ids'])) {
                throw new OperationDenied('reask_exhausted');
            }
        }
        $state['physical_call_ids'][] = $physicalCallId;
        $this->persistDocRepairState($documentVersionId, $state);
    }

    public function recordRunRepairState(ProcessUuid $runId, int $attempts, ?string $reason): void
    {
        $now = now();
        $payload = json_encode([
            'attempts' => max(0, $attempts),
            'reason' => $reason,
            'updated_at' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $this->runStates->putRunState($runId->value, self::RUN_REPAIR_STATE_GROUP, $payload, at: $now);
    }

    /** @return ?array{attempts: int, reason: ?string} */
    public function runRepairState(ProcessUuid $runId): ?array
    {
        $raw = $this->runStates->getRunState($runId->value, self::RUN_REPAIR_STATE_GROUP);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        $rawAttempts = $decoded['attempts'] ?? 0;

        return [
            'attempts' => max(0, is_int($rawAttempts) || is_numeric($rawAttempts) ? (int) $rawAttempts : 0),
            'reason' => is_string($decoded['reason'] ?? null) && $decoded['reason'] !== '' ? $decoded['reason'] : null,
        ];
    }

    /**
     * @return array{
     *     attempts: int,
     *     reserved_cost_usd: numeric-string,
     *     reserved_by_key_cost_usd: numeric-string,
     *     last_reason: ?string,
     *     reserved_keys: list<string>,
     *     physical_call_ids: list<string>
     * }
     */
    private function docRepairState(int $documentVersionId): array
    {
        $empty = [
            'attempts' => 0,
            'reserved_cost_usd' => '0.00000000',
            'reserved_by_key_cost_usd' => '0.00000000',
            'last_reason' => null,
            'reserved_keys' => [],
            'physical_call_ids' => [],
        ];

        $raw = $this->runStates->getDocumentVersionState($documentVersionId, self::DOC_REPAIR_STATE_GROUP);

        if (! is_string($raw) || $raw === '') {
            return $empty;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $empty;
        }

        $rawReserved = $decoded['reserved_cost_usd'] ?? null;
        $reservedCost = is_string($rawReserved) && is_numeric($rawReserved)
            ? bcadd($rawReserved, '0', 8)
            : '0.00000000';
        $rawByKey = $decoded['reserved_by_key_cost_usd'] ?? null;
        $byKeyCost = is_string($rawByKey) && is_numeric($rawByKey)
            ? bcadd($rawByKey, '0', 8)
            : $reservedCost;
        $rawAttempts = $decoded['attempts'] ?? 0;

        return [
            'attempts' => max(0, is_int($rawAttempts) || is_numeric($rawAttempts) ? (int) $rawAttempts : 0),
            'reserved_cost_usd' => $reservedCost,
            'reserved_by_key_cost_usd' => $byKeyCost,
            'last_reason' => is_string($decoded['last_reason'] ?? null) && $decoded['last_reason'] !== '' ? $decoded['last_reason'] : null,
            'reserved_keys' => array_values(array_filter(
                array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($decoded['reserved_keys'] ?? null) ? $decoded['reserved_keys'] : []),
                static fn (string $v): bool => $v !== '',
            )),
            'physical_call_ids' => array_values(array_filter(
                array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($decoded['physical_call_ids'] ?? null) ? $decoded['physical_call_ids'] : []),
                static fn (string $v): bool => $v !== '',
            )),
        ];
    }

    /**
     * @param  array{
     *     attempts: int,
     *     reserved_cost_usd: string,
     *     reserved_by_key_cost_usd: string,
     *     last_reason: ?string,
     *     reserved_keys: list<string>,
     *     physical_call_ids: list<string>
     * }  $state
     */
    private function persistDocRepairState(int $documentVersionId, array $state): void
    {
        $this->runStates->putDocumentVersionState($documentVersionId, self::DOC_REPAIR_STATE_GROUP, json_encode($state, JSON_THROW_ON_ERROR), ttlDays: null);
    }
}
