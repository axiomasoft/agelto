<?php

declare(strict_types=1);

namespace App\Services\Llm\Billing;

use App\Dto\Llm\Billing\BillingSyncResult;
use App\Dto\Llm\Billing\OpenAiCostBucket;
use App\Dto\Llm\Requests\CostMath;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Enums\Telemetry\LogChannel;
use App\Models\Llm\LlmAccount;
use App\Repositories\Llm\Catalog\LlmAccountRepository;
use App\Services\Llm\Contracts\LlmAlertNotifier;
use App\Services\Llm\Contracts\LlmIncidentGateway;
use App\Services\Llm\Settings\SafeLlmSettings;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles OpenAI organization costs via OpenAiCostsClient and enforces
 * the 10-minute, daily, balance, and global spend guards using exact BCMath.
 */
final readonly class ProviderBillingSyncService
{
    public function __construct(
        private OpenAiCostsClient $openAiCosts,
        private LlmAccountRepository $accounts,
        private AccountSpendWindowReader $spendReader,
        private SafeLlmSettings $settings,
        private ?LlmAlertNotifier $alerts = null,
        private ?LlmIncidentGateway $incidents = null,
    ) {}

    public function sync(int $windowDays = 7, ?string $openAiAdminKey = null, ?CarbonImmutable $now = null): BillingSyncResult
    {
        if ($windowDays < 1 || $windowDays > 180) {
            throw new \InvalidArgumentException('Billing sync window days must be between 1 and 180.');
        }

        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $budgetSettings = $this->settings->budget();

        $adminKey = $openAiAdminKey ?? config('llm.credentials.openai_admin');
        $hasAdminKey = is_string($adminKey) && trim($adminKey) !== '';

        $openAiSynced = false;
        $openAiReportedTotalMicros = 0;
        /** @var list<string> $reconciledAccountIds */
        $reconciledAccountIds = [];
        /** @var list<string> $driftAccountIds */
        $driftAccountIds = [];
        $openAiSyncError = null;

        if ($hasAdminKey) {
            try {
                [$openAiSynced, $openAiReportedTotalMicros, $reconciledAccountIds, $driftAccountIds] = $this->reconcileOpenAiAccounts(
                    adminKey: trim($adminKey),
                    windowDays: $windowDays,
                    clock: $clock,
                    driftWarnPct: (float) $budgetSettings['billing_reconcile_drift_warn_pct'],
                );
            } catch (\Throwable $failure) {
                $openAiSyncError = SecretRedactor::text($failure->getMessage());
                if ($openAiSyncError === '') {
                    $openAiSyncError = $failure::class;
                }

                try {
                    LogChannel::Process->warning('llm.openai_billing_sync_failed', [
                        'exception' => $failure::class,
                        'message' => $openAiSyncError,
                    ]);
                } catch (\Throwable) {
                }
            }
        }

        ['paused' => $pausedAccountIds, 'low_balance' => $lowBalanceAccountIds] = $this->runSpendGuard($clock);

        return new BillingSyncResult(
            windowDays: $windowDays,
            openAiSynced: $openAiSynced,
            openAiReportedTotalMicros: $openAiReportedTotalMicros,
            reconciledAccountIds: $reconciledAccountIds,
            driftAccountIds: $driftAccountIds,
            pausedAccountIds: $pausedAccountIds,
            lowBalanceAccountIds: $lowBalanceAccountIds,
            openAiSyncError: $openAiSyncError,
        );
    }

    /**
     * Enforces balance, 10-minute, hourly, daily, global daily, and unknown-exposure limits
     * across active metered accounts using exact BCMath arithmetic.
     *
     * @return array{paused: list<string>, low_balance: list<string>}
     */
    public function runSpendGuard(?CarbonImmutable $now = null): array
    {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($clock);
        $budgetSettings = $this->settings->budget();

        $lowWarnMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['low_balance_warn_usd']));
        $lowCritMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['low_balance_critical_usd']));
        $globalDailyCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['global_daily_spend_cap_usd']));
        $unknownExposureCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['unknown_exposure_cap_usd']));

        /** @var EloquentCollection<int, LlmAccount> $accounts */
        $accounts = LlmAccount::query()
            ->with(['provider', 'quotaSnapshots'])
            ->where('billing_mode', 'metered_api')
            ->where('status', 'active')
            ->where('locally_enabled', true)
            ->orderBy('label')
            ->get();

        /** @var list<string> $paused */
        $paused = [];
        /** @var list<string> $lowBalance */
        $lowBalance = [];

        foreach ($accounts as $account) {
            // Re-read status in case an earlier sibling in the same billing_group_id was just paused.
            $freshStatus = LlmAccount::query()->whereKey($account->id)->value('status');
            if ($freshStatus !== 'active') {
                continue;
            }

            $remainingMicros = $this->spendReader->accountRemainingMicros($account);
            if ($remainingMicros !== null) {
                if (bccomp($remainingMicros, '0', 0) <= 0) {
                    if ($account->billing_group_id !== null && $account->billing_group_id !== '') {
                        $this->accounts->markBillingGroupBalanceExhausted($account->id, 'balance_exhausted_guard', $account->billing_group_id);
                    } else {
                        $this->accounts->markAccountBalanceExhausted($account->id, 'balance_exhausted_guard');
                    }
                    $paused[] = $account->id;
                    $this->alerts?->notifySpendGuardPaused(
                        dedupKey: 'spend_guard_balance:'.($account->billing_group_id ?: $account->id),
                        title: "Исчерпан депозит аккаунта {$account->label}",
                        details: sprintf('Расчётный остаток %s <= $0.00; аккаунт%s переведён на паузу.', self::formatUsd($remainingMicros), $account->billing_group_id ? " и группа {$account->billing_group_id}" : ''),
                    );

                    continue;
                }

                if (bccomp($remainingMicros, $lowCritMicros, 0) <= 0) {
                    $lowBalance[] = $account->id;
                    $this->alerts?->notifyLowBalance($account->id, $account->label, bcdiv($remainingMicros, '1000000', 2), critical: true);
                } elseif (bccomp($remainingMicros, $lowWarnMicros, 0) <= 0) {
                    $lowBalance[] = $account->id;
                    $this->alerts?->notifyLowBalance($account->id, $account->label, bcdiv($remainingMicros, '1000000', 2), critical: false);
                }
            }

            if ($account->ten_min_spend_guard_micros !== null) {
                $tenMinSpent = $this->spendReader->accountTenMinSpentMicros($account, $clock);
                $guardLimit = (string) $account->ten_min_spend_guard_micros;
                if (bccomp($tenMinSpent, $guardLimit, 0) >= 0) {
                    $this->accounts->markSpendLimitExceeded($account->id, 'ten_min_spend_guard_exceeded', $account->billing_group_id);
                    $paused[] = $account->id;
                    $this->alerts?->notifySpendGuardPaused(
                        dedupKey: 'ten_min_spend_guard:'.($account->billing_group_id ?: $account->id),
                        title: "Сработал 10-минутный spend guard для {$account->label}",
                        details: sprintf('Расход за 10 мин %s >= порога %s; аккаунт поставлен на паузу.', self::formatUsd($tenMinSpent), self::formatUsd($guardLimit)),
                    );

                    continue;
                }
            }

            $hourlyGuard = $this->extractHourlyBudgetMicros($account);
            if ($hourlyGuard !== null) {
                $hourlySpent = $this->spendReader->accountHourlySpentMicros($account, $clock);
                if (bccomp($hourlySpent, $hourlyGuard, 0) >= 0) {
                    $this->accounts->markSpendLimitExceeded($account->id, 'hourly_budget_exceeded');
                    $paused[] = $account->id;
                    $this->alerts?->notifySpendGuardPaused(
                        dedupKey: 'hourly_spend_guard:'.$account->id,
                        title: "Превышен часовой лимит для {$account->label}",
                        details: sprintf('Расход за час %s >= лимита %s; аккаунт поставлен на паузу.', self::formatUsd($hourlySpent), self::formatUsd($hourlyGuard)),
                    );

                    continue;
                }
            }

            if ($account->daily_budget_micros !== null) {
                $dailySpent = $this->spendReader->accountDailySpentMicros($account, $clock);
                $dailyLimit = (string) $account->daily_budget_micros;
                if (bccomp($dailySpent, $dailyLimit, 0) >= 0) {
                    $this->accounts->markSpendLimitExceeded($account->id, 'daily_budget_exceeded');
                    $paused[] = $account->id;
                    $this->alerts?->notifySpendGuardPaused(
                        dedupKey: 'daily_budget_guard:'.$account->id,
                        title: "Превышен дневной бюджет аккаунта {$account->label}",
                        details: sprintf('Расход за сутки %s >= лимита %s; аккаунт поставлен на паузу.', self::formatUsd($dailySpent), self::formatUsd($dailyLimit)),
                    );
                }
            }
        }

        $globalDailySpent = $this->spendReader->globalDailySpentMicros($clock);
        if (bccomp($globalDailySpent, $globalDailyCapMicros, 0) >= 0) {
            /** @var EloquentCollection<int, LlmAccount> $remainingActive */
            $remainingActive = LlmAccount::query()
                ->where('billing_mode', 'metered_api')
                ->where('status', 'active')
                ->where('locally_enabled', true)
                ->get();

            foreach ($remainingActive as $account) {
                $this->accounts->markSpendLimitExceeded($account->id, 'global_daily_spend_cap_exceeded');
                $paused[] = $account->id;
            }

            if ($remainingActive->isNotEmpty()) {
                $this->alerts?->notifySpendGuardPaused(
                    dedupKey: 'global_daily_spend_cap_exceeded',
                    title: 'Превышен глобальный дневной лимит расходов LLM',
                    details: sprintf('Глобальный расход за сутки %s >= порога %s; платные API-аккаунты поставлены на паузу.', self::formatUsd($globalDailySpent), self::formatUsd($globalDailyCapMicros)),
                );
            }
        }

        $usdToRubRate = (float) $budgetSettings['usd_to_rub_rate'];
        foreach ($this->spendReader->unknownExposureByAccountCurrency() as $exposure) {
            $nativeAmount = bcdiv($exposure['amount_micros'], '1000000', 8);
            $normalizedUsd = AccountSpendWindowReader::normalizeAmountToUsd(
                $nativeAmount,
                $exposure['currency'],
                $usdToRubRate,
            );
            if ($normalizedUsd === null) {
                continue;
            }
            $normalizedUsdMicros = (string) CostMath::usdStringToMicros($normalizedUsd);
            if (bccomp($normalizedUsdMicros, $unknownExposureCapMicros, 0) >= 0) {
                $formattedExposure = $exposure['currency'] === 'USD'
                    ? self::formatUsd($exposure['amount_micros'])
                    : sprintf('%s %s (%s)', bcdiv($exposure['amount_micros'], '1000000', 2), $exposure['currency'], self::formatUsd($normalizedUsdMicros));

                $this->alerts?->notifySpendGuardPaused(
                    dedupKey: sprintf('unknown_exposure_cap_exceeded:%s:%s', $exposure['account_id'], $exposure['currency']),
                    title: sprintf('Превышен порог unknown-резервов LLM (%s / %s)', $exposure['account_id'], $exposure['currency']),
                    details: sprintf(
                        'Неурегулированные резервы (unknown) для (%s, %s): %s >= порога %s.',
                        $exposure['account_id'],
                        $exposure['currency'],
                        $formattedExposure,
                        self::formatUsd($unknownExposureCapMicros),
                    ),
                );
            }
        }

        $uniquePaused = array_values(array_unique($paused));
        if ($uniquePaused !== [] && $this->incidents !== null) {
            $hasRemaining = LlmAccount::query()
                ->selectable()
                ->whereHas('provider', static fn ($query) => $query->where('is_active', true))
                ->exists();
            if (! $hasRemaining) {
                try {
                    $pausedScopes = $this->incidents->pauseAnalysisScopes(
                        'Нет активных LLM-ключей после срабатывания spend guard — анализ поставлен на паузу.'
                    );
                    $this->incidents->openAllRoutesExhausted([
                        'source' => 'billing_spend_guard',
                        'paused_account_count' => count($uniquePaused),
                        'paused_scopes' => implode(',', $pausedScopes),
                    ]);
                } catch (\Throwable) {
                    // Spend guard pause reporting must not crash billing sync.
                }
            }
        }

        return [
            'paused' => $uniquePaused,
            'low_balance' => array_values(array_unique($lowBalance)),
        ];
    }

    /**
     * @return array{0: bool, 1: int, 2: list<string>, 3: list<string>}
     */
    private function reconcileOpenAiAccounts(
        #[\SensitiveParameter] string $adminKey,
        int $windowDays,
        CarbonImmutable $clock,
        float $driftWarnPct,
    ): array {
        /** @var EloquentCollection<int, LlmAccount> $openAiAccounts */
        $openAiAccounts = LlmAccount::query()
            ->with('provider')
            ->where('billing_mode', 'metered_api')
            ->whereHas('provider', static function ($query): void {
                $query->where('code', 'openai');
            })
            ->orderBy('label')
            ->get();

        if ($openAiAccounts->isEmpty()) {
            return [false, 0, [], []];
        }

        $report = $this->openAiCosts->fetchSlidingWindowCosts(
            adminKey: $adminKey,
            asOf: $clock,
            windowDays: $windowDays,
        );

        $windowStart = $clock->subDays($windowDays);
        $reconciled = [];
        $drifted = [];
        $warnPctStr = number_format($driftWarnPct, 4, '.', '');
        $singleUnfilteredAccount = $openAiAccounts->count() === 1;

        foreach ($openAiAccounts as $account) {
            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $apiKeyId = is_string($syncConfig['api_key_id'] ?? null) && $syncConfig['api_key_id'] !== ''
                ? $syncConfig['api_key_id']
                : null;
            $projectId = is_string($syncConfig['project_id'] ?? null) && $syncConfig['project_id'] !== ''
                ? $syncConfig['project_id']
                : null;

            if ($apiKeyId === null && $projectId === null && ! $singleUnfilteredAccount) {
                continue;
            }

            /** @var array<string, numeric-string> $windowDayUsd */
            $windowDayUsd = [];
            $reportedWindowUsd = '0';

            foreach ($report->buckets as $bucket) {
                $bucketUsd = $this->attributeBucketUsd($bucket, $apiKeyId, $projectId, $singleUnfilteredAccount);
                $reportedWindowUsd = self::exactAdd($reportedWindowUsd, $bucketUsd);
                $windowDayUsd[$bucket->dayUtc] = self::exactAdd($windowDayUsd[$bucket->dayUtc] ?? '0', $bucketUsd);
            }

            $reportedWindowMicros = (string) CostMath::usdStringToMicros($reportedWindowUsd);

            // Lock & reload the account row inside a transaction after the remote fetch
            // so concurrent overlapping week syncs merge buckets atomically and preserve legacy opening balance.
            $merged = DB::transaction(static function () use ($account, $windowDayUsd, $clock): ?LlmAccount {
                /** @var LlmAccount|null $lockedAccount */
                $lockedAccount = LlmAccount::query()->lockForUpdate()->find($account->id);
                if ($lockedAccount === null) {
                    return null;
                }

                $lockedConfig = is_array($lockedAccount->billing_sync_config) ? $lockedAccount->billing_sync_config : [];
                /** @var array<array-key, mixed> $existingBuckets */
                $existingBuckets = is_array($lockedConfig['daily_cost_buckets'] ?? null) ? $lockedConfig['daily_cost_buckets'] : [];
                $updatedBuckets = [];
                $existingBucketTotalMicros = '0';
                foreach ($existingBuckets as $dayKey => $microVal) {
                    if (is_string($dayKey) && is_numeric($microVal)) {
                        $val = max(0, (int) $microVal);
                        $updatedBuckets[$dayKey] = $val;
                        $existingBucketTotalMicros = bcadd($existingBucketTotalMicros, (string) $val, 0);
                    }
                }

                foreach ($windowDayUsd as $day => $dayUsd) {
                    $dayMicros = CostMath::usdStringToMicros($dayUsd);
                    $prevDayMicros = $updatedBuckets[$day] ?? 0;
                    // Per-bucket monotonic lag protection + idempotent overlapping window reconciliation.
                    $updatedBuckets[$day] = max($prevDayMicros, $dayMicros);
                }
                ksort($updatedBuckets);

                $bucketTotalMicros = '0';
                foreach ($updatedBuckets as $dayMicros) {
                    $bucketTotalMicros = bcadd($bucketTotalMicros, (string) $dayMicros, 0);
                }

                $existingReported = (string) ($lockedAccount->provider_reported_spent_micros ?? 0);
                if (array_key_exists('reconciled_opening_micros', $lockedConfig) && is_numeric($lockedConfig['reconciled_opening_micros'])) {
                    $openingMicros = (string) max(0, (int) $lockedConfig['reconciled_opening_micros']);
                } else {
                    $baseline = $existingBuckets === [] ? '0' : $existingBucketTotalMicros;
                    $openingMicros = bccomp($existingReported, $baseline, 0) > 0
                        ? bcsub($existingReported, $baseline, 0)
                        : '0';
                    $lockedConfig['reconciled_opening_micros'] = (int) $openingMicros;
                }

                $nextReported = bcadd($openingMicros, $bucketTotalMicros, 0);

                $lockedConfig['daily_cost_buckets'] = $updatedBuckets;
                $lockedAccount->provider_reported_spent_micros = (int) $nextReported;
                $lockedAccount->provider_spend_synced_at = $clock;
                $lockedAccount->billing_sync_config = $lockedConfig;
                $lockedAccount->save();

                return $lockedAccount;
            });

            if ($merged === null) {
                continue;
            }
            $reconciled[] = $merged->id;

            $windowLedgerMicros = $this->spendReader->accountWindowLedgerSpentMicros($account, $windowStart, $clock);
            $base = bccomp($windowLedgerMicros, $reportedWindowMicros, 0) >= 0
                ? $windowLedgerMicros
                : $reportedWindowMicros;

            if (bccomp($base, '0', 0) > 0) {
                $absDelta = bccomp($reportedWindowMicros, $windowLedgerMicros, 0) >= 0
                    ? bcsub($reportedWindowMicros, $windowLedgerMicros, 0)
                    : bcsub($windowLedgerMicros, $reportedWindowMicros, 0);
                $driftPct = bcmul(bcdiv($absDelta, $base, 6), '100', 4);

                if (bccomp($driftPct, $warnPctStr, 4) > 0) {
                    $drifted[] = $account->id;
                    $this->alerts?->notifyBillingDriftWarning(
                        accountId: $account->id,
                        accountLabel: $account->label,
                        driftPct: bcdiv($driftPct, '1', 2),
                        ledgerUsd: bcdiv($windowLedgerMicros, '1000000', 4),
                        providerUsd: bcdiv($reportedWindowMicros, '1000000', 4),
                    );
                }
            }
        }

        return [true, $report->totalCostMicros, $reconciled, $drifted];
    }

    /**
     * @return numeric-string|null
     */
    private function extractHourlyBudgetMicros(LlmAccount $account): ?string
    {
        $syncConfig = $account->billing_sync_config;
        if (! is_array($syncConfig)) {
            return null;
        }

        $raw = $syncConfig['hourly_budget_micros'] ?? null;
        if (is_int($raw) && $raw > 0) {
            return (string) $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9]\d*$/D', $raw) === 1 && is_numeric($raw)) {
            return $raw;
        }

        return null;
    }

    /**
     * @return numeric-string
     */
    private function attributeBucketUsd(
        OpenAiCostBucket $bucket,
        ?string $apiKeyId,
        ?string $projectId,
        bool $singleUnfilteredAccount,
    ): string {
        /** @var numeric-string $sum */
        $sum = '0';
        foreach ($bucket->results as $item) {
            if ($apiKeyId !== null) {
                if ($item->apiKeyId !== $apiKeyId) {
                    continue;
                }
            } elseif ($projectId !== null) {
                if ($item->projectId !== $projectId) {
                    continue;
                }
            } elseif (! $singleUnfilteredAccount) {
                continue;
            }

            $sum = self::exactAdd($sum, $item->amountUsd);
        }

        return $sum;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private static function exactAdd(string $left, string $right): string
    {
        $scale = max(self::decimalScale($left), self::decimalScale($right));

        return bcadd($left, $right, $scale);
    }

    private static function decimalScale(string $value): int
    {
        $pos = strpos($value, '.');

        return $pos === false ? 0 : strlen($value) - $pos - 1;
    }

    /**
     * @param  numeric-string  $micros
     */
    private static function formatUsd(string $micros): string
    {
        return '$'.bcdiv($micros, '1000000', 4);
    }
}
