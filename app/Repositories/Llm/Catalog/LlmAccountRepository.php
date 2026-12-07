<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Models\Llm\LlmAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class LlmAccountRepository
{
    public function findById(string $accountId): ?LlmAccount
    {
        return LlmAccount::query()->find($accountId);
    }

    /** @return Collection<int, LlmAccount> */
    public function activeForExecutionVia(string $executionVia): Collection
    {
        return LlmAccount::query()
            ->selectable()
            ->where('execution_via', $executionVia)
            ->orderBy('label')
            ->get();
    }

    /**
     * Переводит аккаунт (или все аккаунты общей billing_group_id, напр. при HTTP 402 на Gemini Prepay)
     * в статус balance_exhausted. Возвращает число обновлённых записей.
     */
    public function markBalanceExhausted(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        return DB::transaction(static function () use ($accountId, $reason, $billingGroupId): int {
            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return 0;
            }

            $groupId = $billingGroupId !== null && $billingGroupId !== ''
                ? $billingGroupId
                : $account->billing_group_id;

            $payload = [
                'status' => 'balance_exhausted',
                'status_reason' => $reason,
                'balance_exhausted_at' => DB::raw('clock_timestamp()'),
                'updated_at' => DB::raw('clock_timestamp()'),
            ];

            if ($groupId !== null && $groupId !== '') {
                return LlmAccount::query()
                    ->where('billing_group_id', $groupId)
                    ->update($payload);
            }

            return LlmAccount::query()
                ->whereKey($account->id)
                ->update($payload);
        });
    }

    public function recordTopUp(string $accountId, int $amountMicros, string $actor, string $reason): void
    {
        if ($amountMicros <= 0) {
            throw new InvalidArgumentException('Top-up amount in microUSD must be positive.');
        }

        DB::transaction(static function () use ($accountId, $amountMicros, $actor, $reason): void {
            /** @var LlmAccount $account */
            $account = LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
            LlmAccount::assertAllowedBillingTier($account->billing_tier);

            $account->credit_deposited_micros = ($account->credit_deposited_micros ?? 0) + $amountMicros;

            if ($account->status === 'balance_exhausted' && ($account->estimatedRemainingMicros() ?? 0) > 0) {
                $account->status = 'active';
                $account->balance_exhausted_at = null;
            }

            $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
            $account->save();
        });
    }

    public function updateProviderSpend(string $accountId, int $spentMicros, CarbonImmutable $syncedAt): void
    {
        if ($spentMicros < 0) {
            throw new InvalidArgumentException('Provider-reported spend cannot be negative.');
        }

        DB::transaction(static function () use ($accountId, $spentMicros, $syncedAt): void {
            /** @var LlmAccount $account */
            $account = LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
            $account->provider_reported_spent_micros = $spentMicros;
            $account->provider_spend_synced_at = $syncedAt;
            $account->save();
        });
    }
}
