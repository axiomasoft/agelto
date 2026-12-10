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
    /**
     * Переводит ТОЛЬКО указанный аккаунт в статус balance_exhausted (без затрагивания peer-аккаунтов группы).
     */
    public function markAccountBalanceExhausted(string $accountId, string $reason): int
    {
        return DB::transaction(static function () use ($accountId, $reason): int {
            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applyBalanceHold($account, $reason, 'single_account', null);

            return 1;
        });
    }

    /**
     * Переводит аккаунт и все аккаунты общей billing_group_id (напр. при HTTP 402 на Gemini Prepay)
     * в статус balance_exhausted. Возвращает число обновлённых записей.
     */
    public function markBillingGroupBalanceExhausted(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        return DB::transaction(static function () use ($accountId, $reason, $billingGroupId): int {
            $groupId = $billingGroupId !== null && $billingGroupId !== ''
                ? $billingGroupId
                : LlmAccount::query()->whereKey($accountId)->value('billing_group_id');

            if (is_string($groupId) && $groupId !== '') {
                /** @var Collection<int, LlmAccount> $accounts */
                $accounts = LlmAccount::query()
                    ->where('billing_group_id', $groupId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($accounts->isEmpty()) {
                    return 0;
                }

                $count = 0;
                foreach ($accounts as $account) {
                    self::applyBalanceHold($account, $reason, 'billing_group', $groupId);
                    $count++;
                }

                return $count;
            }

            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applyBalanceHold($account, $reason, 'single_account', null);

            return 1;
        });
    }

    /**
     * Переводит аккаунт (или все аккаунты общей billing_group_id) в статус balance_exhausted.
     */
    public function markBalanceExhausted(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        return $this->markBillingGroupBalanceExhausted($accountId, $reason, $billingGroupId);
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

            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
            $spendHold = is_array($holds['spend_hold'] ?? null) ? $holds['spend_hold'] : null;
            $hasActiveSpendHold = ($spendHold['active'] ?? false) === true;

            if (($account->estimatedRemainingMicros() ?? 0) > 0) {
                unset($holds['balance_hold'], $holds['group_balance_hold']);
                if ($holds === []) {
                    unset($syncConfig['holds']);
                } else {
                    $syncConfig['holds'] = $holds;
                }
                $account->billing_sync_config = $syncConfig === [] ? null : $syncConfig;
                $account->balance_exhausted_at = null;

                if ($account->status === 'balance_exhausted') {
                    if ($hasActiveSpendHold) {
                        $account->status = 'spend_limit_exceeded';
                        $account->status_reason = is_string($spendHold['reason'] ?? null) ? $spendHold['reason'] : 'spend_limit_exceeded';
                    } else {
                        $account->status = 'active';
                        $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
                    }
                }
            }

            if ($account->status === 'active' && $account->status_reason === null) {
                $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
            }
            $account->save();
        });
    }

    /**
     * @param  array<string, mixed>|null  $billingSyncConfig
     */
    public function updateProviderSpend(string $accountId, int $spentMicros, CarbonImmutable $syncedAt, ?array $billingSyncConfig = null): void
    {
        if ($spentMicros < 0) {
            throw new InvalidArgumentException('Provider-reported spend cannot be negative.');
        }

        DB::transaction(static function () use ($accountId, $spentMicros, $syncedAt, $billingSyncConfig): void {
            /** @var LlmAccount $account */
            $account = LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
            $account->provider_reported_spent_micros = $spentMicros;
            $account->provider_spend_synced_at = $syncedAt;
            if ($billingSyncConfig !== null) {
                $existingConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
                if (isset($existingConfig['holds']) && ! isset($billingSyncConfig['holds'])) {
                    $billingSyncConfig['holds'] = $existingConfig['holds'];
                }
                $account->billing_sync_config = $billingSyncConfig;
            }
            $account->save();
        });
    }

    /**
     * Переводит аккаунт (и при необходимости всю billing_group_id) в статус spend_limit_exceeded.
     */
    public function markSpendLimitExceeded(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        return DB::transaction(static function () use ($accountId, $reason, $billingGroupId): int {
            $groupId = $billingGroupId !== null && $billingGroupId !== '' ? $billingGroupId : null;

            if ($groupId !== null) {
                /** @var Collection<int, LlmAccount> $accounts */
                $accounts = LlmAccount::query()
                    ->where('billing_group_id', $groupId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $count = 0;
                foreach ($accounts as $account) {
                    if ($account->status === 'active') {
                        self::applySpendHold($account, $reason);
                        $count++;
                    }
                }

                return $count;
            }

            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applySpendHold($account, $reason);

            return 1;
        });
    }

    private static function applyBalanceHold(LlmAccount $account, string $reason, string $scope, ?string $billingGroupId): void
    {
        $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
        $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];

        if ($account->status === 'spend_limit_exceeded' && ! isset($holds['spend_hold'])) {
            $holds['spend_hold'] = [
                'active' => true,
                'reason' => $account->status_reason ?? 'spend_limit_exceeded',
            ];
        }

        $existingBalanceHold = is_array($holds['balance_hold'] ?? null) ? $holds['balance_hold'] : null;
        $hasExistingSingleAccountHold = $account->status === 'balance_exhausted'
            && ($existingBalanceHold['active'] ?? false) === true
            && ($existingBalanceHold['scope'] ?? null) === 'single_account';

        if ($scope === 'billing_group' && $hasExistingSingleAccountHold) {
            $holds['group_balance_hold'] = [
                'active' => true,
                'billing_group_id' => $billingGroupId,
                'reason' => $reason,
            ];
        } else {
            $holds['balance_hold'] = [
                'active' => true,
                'scope' => $scope,
                'billing_group_id' => $billingGroupId,
                'reason' => $reason,
            ];
        }
        $syncConfig['holds'] = $holds;

        $account->billing_sync_config = $syncConfig;
        $account->balance_exhausted_at = CarbonImmutable::now('UTC');

        // Preserve independent spend_limit_exceeded hold on siblings while recording group balance hold.
        if ($account->status !== 'spend_limit_exceeded') {
            $account->status = 'balance_exhausted';
            $account->status_reason = $reason;
        }

        $account->save();
    }

    private static function applySpendHold(LlmAccount $account, string $reason): void
    {
        $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
        $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
        $holds['spend_hold'] = [
            'active' => true,
            'reason' => $reason,
        ];
        $syncConfig['holds'] = $holds;
        $account->billing_sync_config = $syncConfig;

        if ($account->status !== 'balance_exhausted') {
            $account->status = 'spend_limit_exceeded';
            $account->status_reason = $reason;
        }

        $account->save();
    }

    public function markStatus(string $accountId, string $status, string $reason, ?CarbonImmutable $cooldownUntil = null): void
    {
        DB::transaction(static function () use ($accountId, $status, $reason, $cooldownUntil): void {
            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return;
            }

            $account->status = $status;
            $account->status_reason = $reason;
            if ($cooldownUntil !== null) {
                $account->cooldown_until = $cooldownUntil;
            }
            $account->save();
        });
    }

    /**
     * Выставляет transient cooldown для active-аккаунта, никогда не сбрасывая
     * уже установленный pause/hold статус (напр. balance_exhausted от 402 в группе).
     */
    public function applyTransientCooldown(string $accountId, string $reason, CarbonImmutable $cooldownUntil): void
    {
        DB::transaction(static function () use ($accountId, $reason, $cooldownUntil): void {
            /** @var LlmAccount|null $account */
            $account = LlmAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null) {
                return;
            }

            if ($account->cooldown_until === null || $cooldownUntil->gt($account->cooldown_until)) {
                $account->cooldown_until = $cooldownUntil;
            }

            if ($account->status === 'active') {
                $account->status_reason = $reason;
            }

            $account->save();
        });
    }

    /**
     * Снимает истёкшие квотовые паузы (`quota_exhausted` с прошедшим `cooldown_until`).
     */
    public function reactivateExpiredQuotaExhausted(CarbonImmutable $now): int
    {
        return LlmAccount::query()
            ->where('status', 'quota_exhausted')
            ->where('locally_enabled', true)
            ->whereNotNull('cooldown_until')
            ->where('cooldown_until', '<=', $now->utc())
            ->update([
                'status' => 'active',
                'cooldown_until' => null,
                'status_reason' => 'quota_reset_elapsed',
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
    }

    /**
     * Вручную пробуждает деактивированный/приостановленный аккаунт (например, после пополнения баланса).
     */
    public function reactivateAccount(string $accountId, string $actor, string $reason): LlmAccount
    {
        return DB::transaction(static function () use ($accountId, $actor, $reason): LlmAccount {
            /** @var LlmAccount $account */
            $account = LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
            LlmAccount::assertAllowedBillingTier($account->billing_tier);

            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
            unset($holds['balance_hold'], $holds['group_balance_hold'], $holds['spend_hold']);
            if ($holds === []) {
                unset($syncConfig['holds']);
            } else {
                $syncConfig['holds'] = $holds;
            }

            $account->billing_sync_config = $syncConfig === [] ? null : $syncConfig;
            $account->balance_exhausted_at = null;
            $account->cooldown_until = null;
            $account->locally_enabled = true;
            $account->status = 'active';
            $cleanReason = trim($reason) !== '' ? trim($reason) : 'manual_activation';
            $account->status_reason = sprintf('Activated by %s: %s', $actor, $cleanReason);
            $account->save();

            return $account;
        });
    }
}
