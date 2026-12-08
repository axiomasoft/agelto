<?php

declare(strict_types=1);

namespace App\Actions\Llm;

use App\Dto\Llm\Requests\CostMath;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Llm\LlmAccount;
use App\Services\Llm\Billing\AccountSpendWindowReader;
use App\Services\Llm\Contracts\LlmAlertNotifier;
use App\Services\Llm\Providers\GeminiAssetReceiptPolicy;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Atomically records a prepaid credit top-up on an LLM account, writes an append-only
 * `credit_top_up` entry in `llm_financial_actions`, unpauses ONLY accounts held for
 * `balance_exhausted` (preserving independent `spend_limit_exceeded` holds), and emits
 * top-up / billing-group confirmation notifications without prematurely resolving
 * `llm_all_routes_exhausted` before a live launch succeeds.
 */
final readonly class RecordAccountTopUpAction
{
    public function __construct(
        private ?LlmAlertNotifier $alerts = null,
        private AccountSpendWindowReader $spendReader = new AccountSpendWindowReader,
    ) {}

    public function executeUsd(string $accountId, string $amountUsd, string $actor, string $reason, ?string $submissionId = null): LlmAccount
    {
        $normalized = FinancialAmount::normalize(trim($amountUsd));
        $micros = CostMath::usdStringToMicros($normalized);

        return $this->execute($accountId, $micros, $actor, $reason, $submissionId);
    }

    public function execute(string $accountId, int $amountMicros, string $actor, string $reason, ?string $submissionId = null): LlmAccount
    {
        if ($amountMicros <= 0) {
            throw new InvalidArgumentException('Top-up amount in microUSD must be positive.');
        }

        $actor = trim($actor);
        $reason = trim($reason);
        if ($actor === '' || $reason === '') {
            throw new InvalidArgumentException('Top-up actor and reason are required.');
        }

        $normalizedSubmissionId = null;
        if ($submissionId !== null) {
            $normalizedSubmissionId = trim($submissionId);
            if ($normalizedSubmissionId === '') {
                throw new InvalidArgumentException('Top-up submission_id must be non-empty.');
            }
        }
        $actionId = $normalizedSubmissionId !== null
            ? ProcessUuid::derived('credit-top-up:'.$normalizedSubmissionId)->value
            : (string) Str::uuid7();

        $spendReader = $this->spendReader;

        /** @var array{account: LlmAccount, unpausedLabels: list<string>, groupId: ?string, duplicate: bool} $result */
        $result = DB::transaction(static function () use ($accountId, $amountMicros, $actor, $reason, $spendReader, $normalizedSubmissionId, $actionId): array {
            $groupId = LlmAccount::query()->whereKey($accountId)->value('billing_group_id');
            if (is_string($groupId) && $groupId !== '') {
                /** @var Collection<int, LlmAccount> $lockedGroup */
                $lockedGroup = LlmAccount::query()
                    ->where('billing_group_id', $groupId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                /** @var LlmAccount $account */
                $account = $lockedGroup->firstWhere('id', $accountId) ?? LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
            } else {
                /** @var LlmAccount $account */
                $account = LlmAccount::query()->lockForUpdate()->findOrFail($accountId);
                $lockedGroup = new Collection([$account]);
            }

            if ($normalizedSubmissionId !== null) {
                $existingAction = DB::table('llm_financial_actions')
                    ->where('id', $actionId)
                    ->first(['action', 'details']);
                if ($existingAction !== null) {
                    $decodedDetails = is_string($existingAction->details)
                        ? json_decode($existingAction->details, true, flags: JSON_THROW_ON_ERROR)
                        : null;
                    $recordedMicros = is_array($decodedDetails) ? ($decodedDetails['amount_micros'] ?? null) : null;
                    if (
                        $existingAction->action !== 'credit_top_up'
                        || ! is_array($decodedDetails)
                        || ($decodedDetails['llm_account_id'] ?? null) !== $account->id
                        || ! is_int($recordedMicros)
                        || $recordedMicros !== $amountMicros
                    ) {
                        throw new InvalidArgumentException('Conflicting duplicate top-up submission_id.');
                    }

                    return [
                        'account' => $account,
                        'unpausedLabels' => [],
                        'groupId' => $account->billing_group_id,
                        'duplicate' => true,
                    ];
                }
            }

            LlmAccount::assertAllowedBillingTier($account->billing_tier);

            $previousDeposited = (string) ($account->credit_deposited_micros ?? 0);
            $newDeposited = bcadd($previousDeposited, (string) $amountMicros, 0);
            if (bccomp($newDeposited, (string) PHP_INT_MAX, 0) > 0) {
                throw new \OverflowException('Deposited credit exceeds 64-bit integer microUSD range.');
            }

            $account->credit_deposited_micros = (int) $newDeposited;
            $remaining = $spendReader->accountRemainingMicros($account) ?? '0';

            $unpausedLabels = [];
            $groupId = $account->billing_group_id;

            if (bccomp($remaining, '0', 0) > 0) {
                $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
                $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
                $balanceHold = is_array($holds['balance_hold'] ?? null) ? $holds['balance_hold'] : null;
                $groupHold = is_array($holds['group_balance_hold'] ?? null) ? $holds['group_balance_hold'] : null;
                $spendHold = is_array($holds['spend_hold'] ?? null) ? $holds['spend_hold'] : null;
                $hasActiveSpendHold = ($spendHold['active'] ?? false) === true;

                $clearedGroupHold = $groupId !== null && $groupId !== '' && (
                    (is_array($balanceHold)
                        && ($balanceHold['active'] ?? false) === true
                        && ($balanceHold['scope'] ?? null) === 'billing_group'
                        && ($balanceHold['billing_group_id'] ?? null) === $groupId)
                    || (is_array($groupHold)
                        && ($groupHold['active'] ?? false) === true
                        && ($groupHold['billing_group_id'] ?? null) === $groupId)
                    || (! array_key_exists('holds', $syncConfig)
                        && $account->status === 'balance_exhausted'
                        && in_array($account->status_reason, [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'], true))
                );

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
                        $unpausedLabels[] = $account->label;
                    }
                }

                if ($groupId !== null && $groupId !== '' && $clearedGroupHold) {
                    foreach ($lockedGroup as $peer) {
                        if ($peer->id === $account->id) {
                            continue;
                        }

                        $peerConfig = is_array($peer->billing_sync_config) ? $peer->billing_sync_config : [];
                        $peerHolds = is_array($peerConfig['holds'] ?? null) ? $peerConfig['holds'] : [];
                        $peerBalanceHold = is_array($peerHolds['balance_hold'] ?? null) ? $peerHolds['balance_hold'] : null;
                        $peerSpendHold = is_array($peerHolds['spend_hold'] ?? null) ? $peerHolds['spend_hold'] : null;
                        $peerHasActiveSpendHold = ($peerSpendHold['active'] ?? false) === true || $peer->status === 'spend_limit_exceeded';

                        $peerPausedUnderGroup = (
                            is_array($peerBalanceHold)
                            && ($peerBalanceHold['active'] ?? false) === true
                            && ($peerBalanceHold['scope'] ?? null) === 'billing_group'
                            && ($peerBalanceHold['billing_group_id'] ?? null) === $groupId
                        ) || (
                            ! array_key_exists('holds', $peerConfig)
                            && $peer->status === 'balance_exhausted'
                            && in_array($peer->status_reason, [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'], true)
                        );

                        if (! $peerPausedUnderGroup) {
                            if (is_array($peerHolds['group_balance_hold'] ?? null)) {
                                unset($peerHolds['group_balance_hold']);
                                if ($peerHolds === []) {
                                    unset($peerConfig['holds']);
                                } else {
                                    $peerConfig['holds'] = $peerHolds;
                                }
                                $peer->billing_sync_config = $peerConfig === [] ? null : $peerConfig;
                                $peer->save();
                            }

                            continue;
                        }

                        unset($peerHolds['balance_hold'], $peerHolds['group_balance_hold']);
                        if ($peerHolds === []) {
                            unset($peerConfig['holds']);
                        } else {
                            $peerConfig['holds'] = $peerHolds;
                        }
                        $peer->billing_sync_config = $peerConfig === [] ? null : $peerConfig;
                        $peer->balance_exhausted_at = null;

                        if ($peerHasActiveSpendHold) {
                            $peer->status = 'spend_limit_exceeded';
                            if (is_string($peerSpendHold['reason'] ?? null) && $peerSpendHold['reason'] !== '') {
                                $peer->status_reason = $peerSpendHold['reason'];
                            }
                            $peer->save();

                            continue;
                        }

                        if ($peer->status === 'balance_exhausted' && $peer->locally_enabled) {
                            $peer->status = 'active';
                            $peer->status_reason = sprintf('Group top-up via %s (+%d microUSD) by %s: %s', $account->label, $amountMicros, $actor, $reason);
                            $unpausedLabels[] = $peer->label;
                        }
                        $peer->save();
                    }
                }
            }

            if ($account->status === 'active' && $account->status_reason === null) {
                $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
            }
            $account->save();

            DB::insert(
                'INSERT INTO llm_budget_accounts (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                 VALUES (?, ?, 1, ?, ?) ON CONFLICT DO NOTHING',
                [$account->budget_account_id, 'USD', $actor, $reason],
            );

            DB::insert(
                "INSERT INTO llm_financial_actions (id, account_id, currency, action, actor, reason, details, details_schema_version)
                 VALUES (?, ?, 'USD', 'credit_top_up', ?, ?, ?::jsonb, 1)",
                [
                    $actionId,
                    $account->budget_account_id,
                    $actor,
                    $reason,
                    CanonicalJson::encode([
                        'submission_id' => $normalizedSubmissionId,
                        'llm_account_id' => $account->id,
                        'billing_group_id' => $groupId,
                        'amount_micros' => $amountMicros,
                        'amount_usd' => bcdiv((string) $amountMicros, '1000000', 8),
                        'previous_deposited_micros' => (int) $previousDeposited,
                        'new_deposited_micros' => (int) $newDeposited,
                        'unpaused_labels' => $unpausedLabels,
                    ]),
                ],
            );

            return [
                'account' => $account,
                'unpausedLabels' => $unpausedLabels,
                'groupId' => $groupId,
                'duplicate' => false,
            ];
        });

        if ($result['duplicate']) {
            return $result['account'];
        }

        $account = $result['account'];
        $unpausedLabels = $result['unpausedLabels'];
        $groupId = $result['groupId'];
        $topUpUsd = bcdiv((string) $amountMicros, '1000000', 2);

        if ($unpausedLabels !== []) {
            $this->alerts?->notifyBillingGroupRecovered(
                billingGroupId: $groupId !== null && $groupId !== '' ? $groupId : $account->id,
                recoveredLabels: $unpausedLabels,
                topUpUsd: $topUpUsd,
                actor: $actor,
            );
        } else {
            $this->alerts?->notifyTopUpRecorded(
                accountLabel: $account->label,
                topUpUsd: $topUpUsd,
                actor: $actor,
                currentStatus: $account->status,
            );
        }

        return $account;
    }
}
