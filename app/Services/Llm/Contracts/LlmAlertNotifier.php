<?php

declare(strict_types=1);

namespace App\Services\Llm\Contracts;

use Carbon\CarbonImmutable;

/**
 * Outbound alerting contract for LLM routing, billing sync, and FinOps guards.
 */
interface LlmAlertNotifier
{
    /**
     * @param  list<string>  $accountSummaries
     */
    public function notifyAllRoutesExhausted(
        array $accountSummaries,
        int $pendingDocuments,
        ?CarbonImmutable $nextRetryAt,
    ): void;

    public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void;

    /**
     * @param  list<string>  $affectedLabels
     */
    public function notifyBillingGroupPaused(
        string $billingGroupId,
        array $affectedLabels,
        string $reason,
    ): void;

    /**
     * @param  list<string>  $recoveredLabels
     */
    public function notifyBillingGroupRecovered(
        string $billingGroupId,
        array $recoveredLabels,
        string $topUpUsd,
        string $actor,
    ): void;

    public function notifySpendGuardPaused(
        string $dedupKey,
        string $title,
        string $details,
    ): void;

    public function notifyBillingDriftWarning(
        string $accountId,
        string $accountLabel,
        string $driftPct,
        string $ledgerUsd,
        string $providerUsd,
    ): void;

    public function notifyLowBalance(
        string $accountId,
        string $accountLabel,
        string $remainingUsd,
        bool $critical,
    ): void;

    public function notifyTopUpRecorded(
        string $accountLabel,
        string $topUpUsd,
        string $actor,
        string $currentStatus,
    ): void;
}
