<?php

declare(strict_types=1);

namespace App\Services\Llm\Routing;

use App\Dto\Llm\AgentHub\AgentHubPricing;
use App\Dto\Llm\Requests\CostMath;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderErrorClassification;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Dto\Llm\Routing\AllTargetsExhausted;
use App\Dto\Llm\Routing\FailoverExecutionFailure;
use App\Dto\Llm\Routing\ResolvedExecutionTarget;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ProviderErrorKind;
use App\Enums\Llm\ReceiptOutcome;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmAccountQuotaSnapshot;
use App\Models\Llm\LlmModel;
use App\Models\Llm\LlmRoutingPolicy;
use App\Repositories\Llm\Catalog\LlmAccountRepository;
use App\Repositories\Llm\Catalog\LlmRoutingPolicyRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\Billing\AccountSpendWindowReader;
use App\Services\Llm\Contracts\LlmAlertNotifier;
use App\Services\Llm\Contracts\LlmIncidentGateway;
use App\Services\Llm\Execution\HeaderAwareReceiptPolicy;
use App\Services\Llm\Execution\ReceiptPolicies;
use App\Services\Llm\Providers\GeminiAssetReceiptPolicy;
use App\Services\Llm\Providers\GeminiGenerateContentClient;
use App\Services\Llm\Providers\OpenAiResponsesClient;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Settings\SafeLlmSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Policy- and FinOps-aware execution target selector with automatic failover,
 * whole-PDF Gemini 4 routing, 272K OpenAI prompt barrier, quota headroom filtering,
 * 10-minute spend guard, and HTTP 402 billing-group pause handling.
 */
final readonly class SmartTargetResolver
{
    public const int GEMINI_WHOLE_PDF_SCANNED_MIN_PAGES = 111;

    private const int MAX_RETRY_HORIZON_SECONDS = 300;

    public function __construct(
        private LlmRoutingPolicyRepository $policies,
        private LlmAccountRepository $accounts,
        private AccountSpendWindowReader $spendReader,
        private SafeLlmSettings $settings,
        private ReceiptPolicies $receiptPolicies,
        private ?LlmAlertNotifier $alerts = null,
        private ?LlmIncidentGateway $incidents = null,
    ) {}

    public function resolve(TargetSelectionRequest $request, ?CarbonImmutable $now = null): ResolvedExecutionTarget|AllTargetsExhausted
    {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($clock);

        return $this->resolveWithLockMode($request, $clock, lockForReservation: false);
    }

    /**
     * Atomically resolves an eligible route and runs $reserveCallback under PostgreSQL
     * account/global/document locks inside one transaction so concurrent workers cannot
     * double-spend remaining daily, 10-minute, deposit, or per-document headroom.
     *
     * @param  callable(ResolvedExecutionTarget): void  $reserveCallback
     */
    public function resolveAndReserve(
        TargetSelectionRequest $request,
        callable $reserveCallback,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return DB::transaction(function () use ($request, $reserveCallback, $clock): ResolvedExecutionTarget|AllTargetsExhausted {
            DB::selectOne("SELECT pg_advisory_xact_lock(hashtext('llm_routing:global_budget'))");
            if ($request->documentVersionId !== null) {
                DB::selectOne(
                    'SELECT pg_advisory_xact_lock(hashtext(?))',
                    ['llm_routing:doc:'.$request->documentVersionId],
                );
            }

            $this->accounts->reactivateExpiredQuotaExhausted($clock);

            $resolved = $this->resolveWithLockMode($request, $clock, lockForReservation: true);
            if ($resolved instanceof ResolvedExecutionTarget) {
                $reserveCallback($resolved);
            }

            return $resolved;
        });
    }

    /**
     * Resolves an explicit (including inactive) candidate LlmRoutingPolicy using full
     * SmartTargetResolver eligibility, health, quota, spend-guard, and pricing rules.
     */
    public function resolveForCandidatePolicy(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($clock);

        $mismatchReason = LlmRoutingPolicyRepository::policyMismatchReason(
            policy: $policy,
            docType: $request->docType,
            purpose: $request->purposeValue,
            tier: $request->tierValue,
            pageCount: $request->pageCount,
        );
        if ($mismatchReason !== null) {
            return new AllTargetsExhausted(
                nextRetryAt: $clock->addSeconds(self::MAX_RETRY_HORIZON_SECONDS),
                diagnostics: [
                    'candidate_policy_id' => $policy->id,
                    'rejections' => [[
                        'policy_id' => $policy->id,
                        'target_id' => '',
                        'account_id' => '',
                        'reason' => $mismatchReason,
                    ]],
                ],
            );
        }

        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->settings->budget();

        /** @var EloquentCollection<int, ExecutionTarget> $policyTargets */
        $policyTargets = ExecutionTarget::query()
            ->with(['account.provider', 'account.quotaSnapshots', 'model'])
            ->where('model_id', $policy->model_id)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $hasNonApiCandidates = $policyTargets->contains(
            static fn (ExecutionTarget $target): bool => $target->account?->billing_mode === 'subscription_quota',
        );

        /** @var list<array{policy_id: int, target_id: string, account_id: string, reason: string}> $rejections */
        $rejections = [];
        $eligible = [];

        foreach ($policyTargets as $target) {
            $evaluation = $this->evaluateCandidate(
                request: $request,
                policy: $policy,
                target: $target,
                clock: $clock,
                routingSettings: $routingSettings,
                budgetSettings: $budgetSettings,
                hasNonApiCandidates: $hasNonApiCandidates,
            );

            if (is_string($evaluation)) {
                $rejections[] = [
                    'policy_id' => $policy->id,
                    'target_id' => $target->id,
                    'account_id' => $target->account_id,
                    'reason' => $evaluation,
                ];

                continue;
            }

            $eligible[] = $evaluation;
        }

        if ($eligible !== []) {
            usort($eligible, static function (ResolvedExecutionTarget $left, ResolvedExecutionTarget $right): int {
                $scoreCmp = $right->score <=> $left->score;
                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }

                $priorityCmp = $left->target->priority <=> $right->target->priority;
                if ($priorityCmp !== 0) {
                    return $priorityCmp;
                }

                return strcmp($left->account->id, $right->account->id);
            });

            return $eligible[0];
        }

        return new AllTargetsExhausted(
            nextRetryAt: $this->estimateNextRetryAt($policyTargets, $clock),
            diagnostics: [
                'candidate_policy_id' => $policy->id,
                'rejections' => $rejections,
            ],
        );
    }

    /**
     * Confirms a live launch/execution succeeded so any open exhaustion incident can resolve
     * and emit `[RESOLVED]` recovery notification.
     */
    public function confirmLaunch(string $accountLabel, string $modelKey): void
    {
        $this->notifyRecoveryIfNeeded($accountLabel, $modelKey);
    }

    private function resolveWithLockMode(
        TargetSelectionRequest $request,
        CarbonImmutable $clock,
        bool $lockForReservation,
    ): ResolvedExecutionTarget|AllTargetsExhausted {
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->settings->budget();

        $rawPolicies = $this->policies->candidatesFor(
            docType: $request->docType,
            purpose: $request->purposeValue,
            tier: $request->tierValue,
            pageCount: $request->pageCount,
        );

        $modelIds = $rawPolicies->pluck('model_id')->unique()->values()->all();
        if ($lockForReservation && $modelIds !== []) {
            $accountIdsToLock = ExecutionTarget::query()
                ->whereIn('model_id', $modelIds)
                ->distinct()
                ->orderBy('account_id')
                ->pluck('account_id')
                ->all();
            if ($accountIdsToLock !== []) {
                // Canonical row lock order: llm_budget_accounts BEFORE llm_accounts.
                $budgetAccountIds = LlmAccount::query()
                    ->whereIn('id', $accountIdsToLock)
                    ->distinct()
                    ->orderBy('budget_account_id')
                    ->pluck('budget_account_id')
                    ->all();
                if ($budgetAccountIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($budgetAccountIds), '?'));
                    DB::select(
                        "SELECT account_id, currency FROM llm_budget_accounts WHERE account_id IN ({$placeholders}) ORDER BY account_id, currency FOR UPDATE",
                        $budgetAccountIds,
                    );
                }
                LlmAccount::query()
                    ->whereIn('id', $accountIdsToLock)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }
        }

        /** @var EloquentCollection<int, ExecutionTarget> $allTargets */
        $allTargets = $modelIds === []
            ? new EloquentCollection
            : ExecutionTarget::query()
                ->with(['account.provider', 'account.quotaSnapshots', 'model'])
                ->whereIn('model_id', $modelIds)
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

        $targetsByModel = $allTargets->groupBy('model_id');
        $hasNonApiCandidates = $allTargets->contains(
            static fn (ExecutionTarget $target): bool => $target->account?->billing_mode === 'subscription_quota',
        );

        $orderedPolicies = $this->orderPolicies($rawPolicies, $request, $routingSettings, $hasNonApiCandidates);

        /** @var list<array{policy_id: int, target_id: string, account_id: string, reason: string}> $rejections */
        $rejections = [];

        foreach ($orderedPolicies as $policy) {
            /** @var EloquentCollection<int, ExecutionTarget> $policyTargets */
            $policyTargets = $targetsByModel->get($policy->model_id, new EloquentCollection);
            $eligible = [];

            foreach ($policyTargets as $target) {
                $evaluation = $this->evaluateCandidate(
                    request: $request,
                    policy: $policy,
                    target: $target,
                    clock: $clock,
                    routingSettings: $routingSettings,
                    budgetSettings: $budgetSettings,
                    hasNonApiCandidates: $hasNonApiCandidates,
                );

                if (is_string($evaluation)) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => $evaluation,
                    ];

                    continue;
                }

                $eligible[] = $evaluation;
            }

            if ($eligible !== []) {
                usort($eligible, static function (ResolvedExecutionTarget $left, ResolvedExecutionTarget $right): int {
                    $scoreCmp = $right->score <=> $left->score;
                    if ($scoreCmp !== 0) {
                        return $scoreCmp;
                    }

                    $priorityCmp = $left->target->priority <=> $right->target->priority;
                    if ($priorityCmp !== 0) {
                        return $priorityCmp;
                    }

                    return strcmp($left->account->id, $right->account->id);
                });

                return $eligible[0];
            }
        }

        return $this->handleAllExhausted($request, $orderedPolicies, $allTargets, $rejections, $clock);
    }

    /**
     * Classifies an HTTP failure from a provider, updates account/billing-group state
     * (including pausing the entire billing_group_id on Gemini Prepay HTTP 402),
     * emits alerts, and resolves the next eligible failover route when requested and safe.
     * Never fails over on Unknown / FileProcessing / ContextLengthExceeded / ClientRejected outcomes.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function handleProviderFailure(
        LlmAccount $account,
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers = [],
        ?TargetSelectionRequest $failoverRequest = null,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted|null {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $classification = $this->classifyError($providerCode, $httpStatus, $body, $headers, $clock);
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->settings->budget();

        if ($classification->pauseBillingGroup && $budgetSettings['gemini_prepay_auto_pause_on_402']) {
            $reason = $classification->providerCode ?? GeminiAssetReceiptPolicy::PREPAY_402_CODE;
            $groupId = $account->billing_group_id;
            $this->accounts->markBillingGroupBalanceExhausted($account->id, $reason, $groupId);

            $affectedLabels = $this->affectedLabelsForPause($account, $groupId);
            $this->alerts?->notifyBillingGroupPaused(
                billingGroupId: $groupId !== null && $groupId !== '' ? $groupId : $account->id,
                affectedLabels: $affectedLabels,
                reason: "HTTP {$httpStatus} ({$reason})",
            );
        } elseif ($classification->kind === ProviderErrorKind::BalanceExhausted) {
            $reason = $classification->providerCode ?? 'balance_exhausted';
            $this->accounts->markAccountBalanceExhausted($account->id, $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "balance_exhausted:{$account->id}",
                title: "Баланс аккаунта {$account->label} исчерпан",
                details: "HTTP {$httpStatus} ({$reason}) — аккаунт переведён в balance_exhausted.",
            );
        } elseif ($classification->kind === ProviderErrorKind::SpendLimitExceeded) {
            $reason = $classification->providerCode ?? 'spend_limit_exceeded';
            $this->accounts->markSpendLimitExceeded($account->id, $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "spend_limit:{$account->id}",
                title: "Превышен spend limit аккаунта {$account->label}",
                details: "HTTP {$httpStatus} ({$reason}) — аккаунт переведён в spend_limit_exceeded.",
            );
        } elseif ($classification->kind === ProviderErrorKind::DailyQuotaExhausted) {
            $reason = $classification->providerCode ?? 'daily_quota_exhausted';
            $this->accounts->markStatus($account->id, 'quota_exhausted', $reason, self::nextPacificMidnight($clock));
        } elseif ($classification->kind === ProviderErrorKind::AuthExpired) {
            $reason = $classification->providerCode ?? 'auth_expired';
            $this->accounts->markStatus($account->id, 'auth_expired', $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "auth_expired:{$account->id}",
                title: "Ошибка авторизации аккаунта {$account->label}",
                details: "HTTP {$httpStatus} ({$reason}) — аккаунт переведён в auth_expired.",
            );
        } elseif ($classification->kind->isTransient()) {
            $cooldownSeconds = max(1, $classification->retryAfterSeconds ?? $routingSettings['account_cooldown_default_seconds']);
            $this->accounts->applyTransientCooldown(
                accountId: $account->id,
                reason: $classification->providerCode ?? 'transient_cooldown',
                cooldownUntil: $clock->addSeconds($cooldownSeconds),
            );
        } elseif (in_array($classification->kind, [
            ProviderErrorKind::Unknown,
            ProviderErrorKind::FileProcessing,
            ProviderErrorKind::ContextLengthExceeded,
            ProviderErrorKind::ClientRejected,
        ], true)) {
            // Never fail over to another account when outcome is Unknown (may already have billed),
            // FileProcessing (needs prescribed delay), or payload-level rejection/split.
            return null;
        }

        if ($classification->kind->shouldDeactivateAccount()) {
            $this->pauseAnalysisIfNoActiveAccounts($account, $classification, $httpStatus, $clock);
        }

        if ($failoverRequest === null) {
            return null;
        }

        return $this->resolve($failoverRequest->withExcludedAccountId($account->id), $clock);
    }

    /**
     * Idempotently applies account/billing-group status transitions from a verified
     * `BilledError` receipt (both live capture and recovery settlement).
     */
    public function handleBilledErrorReceipt(VerifiedReceipt $receipt, ?CarbonImmutable $now = null): void
    {
        if ($receipt->assessment->outcome !== ReceiptOutcome::BilledError) {
            return;
        }

        $context = $receipt->call->context;
        $account = $this->resolveAccountForReceipt($receipt);
        if ($account === null) {
            return;
        }

        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $classification = $this->classifyError($context->provider, $receipt->status, $receipt->body, [], $clock);
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->settings->budget();

        // Guard against stale recovery re-pausing an account/group only for balance failures after a post-claim top-up.
        if ($classification->kind === ProviderErrorKind::BalanceExhausted
            && $this->hasPostClaimTopUp($receipt->call->authorization->physicalCallId, $account, $classification->pauseBillingGroup)) {
            return;
        }

        if ($classification->pauseBillingGroup && $budgetSettings['gemini_prepay_auto_pause_on_402']) {
            $groupId = $account->billing_group_id;
            $groupAlreadyPaused = $account->status === 'balance_exhausted'
                && ($groupId === null || $groupId === ''
                    || ! LlmAccount::query()
                        ->where('billing_group_id', $groupId)
                        ->where('status', '!=', 'balance_exhausted')
                        ->exists());
            if ($groupAlreadyPaused) {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::BalanceExhausted) {
            if ($account->status === 'balance_exhausted') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::SpendLimitExceeded) {
            if ($account->status === 'spend_limit_exceeded') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::DailyQuotaExhausted) {
            if ($account->status === 'quota_exhausted') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::AuthExpired) {
            if ($account->status === 'auth_expired') {
                return;
            }
        } elseif (in_array($classification->kind, [ProviderErrorKind::TransientRateLimit, ProviderErrorKind::ServiceUnavailable], true)) {
            $cooldownSeconds = max(1, $classification->retryAfterSeconds ?? $routingSettings['account_cooldown_default_seconds']);
            if ($account->cooldown_until !== null && $account->cooldown_until->gte($clock->addSeconds($cooldownSeconds))) {
                return;
            }
        } else {
            return;
        }

        $this->handleProviderFailure(
            account: $account,
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            now: $clock,
        );
    }

    private function resolveAccountForReceipt(VerifiedReceipt $receipt): ?LlmAccount
    {
        $context = $receipt->call->context;
        $pinnedAccountId = $receipt->call->catalogAccountId ?? $context->catalogAccountId;
        if (is_string($pinnedAccountId) && $pinnedAccountId !== '') {
            if (! Str::isUuid($pinnedAccountId)) {
                return null;
            }
            $account = LlmAccount::query()->with('provider')->find($pinnedAccountId);
            if ($account === null) {
                return null;
            }
            if ($account->provider->driver !== $context->provider && $account->provider->code !== $context->provider) {
                return null;
            }
            if ($context->provider !== 'agenthub' && $account->budget_account_id !== $context->account) {
                return null;
            }

            return $account;
        }

        $connectionId = $context->options['connection_id'] ?? null;
        $remoteAccountId = $context->options['remote_account_id'] ?? null;

        $query = LlmAccount::query()
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($q) use ($context): void {
                $q->where('driver', $context->provider)
                    ->orWhere('code', $context->provider);
            });

        if (is_string($connectionId) && $connectionId !== '') {
            $query->where('remote_connection_id', $connectionId);
        }
        if (is_string($remoteAccountId) && $remoteAccountId !== '') {
            $query->where('remote_account_id', $remoteAccountId);
        }

        /** @var EloquentCollection<int, LlmAccount> $matches */
        $matches = $query->orderBy('id')->limit(2)->get();

        // Ambiguous legacy receipt without pinned catalogAccountId must never guess an arbitrary account.
        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function hasPostClaimTopUp(string $physicalCallId, LlmAccount $account, bool $checkBillingGroup): bool
    {
        $sendClaimedAt = DB::table('llm_provider_calls')
            ->where('physical_call_id', $physicalCallId)
            ->value('send_claimed_at');
        if (! is_string($sendClaimedAt)) {
            return false;
        }

        $groupId = $checkBillingGroup && $account->billing_group_id !== null && $account->billing_group_id !== ''
            ? $account->billing_group_id
            : null;

        return DB::table('llm_financial_actions')
            ->where('action', 'credit_top_up')
            ->whereRaw('occurred_at > ?::timestamptz', [$sendClaimedAt])
            ->where(static function (Builder $query) use ($account, $groupId): void {
                $query->whereRaw("details->>'llm_account_id' = ?", [$account->id])
                    ->orWhere(static function (Builder $legacy) use ($account): void {
                        $legacy->whereRaw("details->>'llm_account_id' IS NULL")
                            ->where('account_id', $account->budget_account_id);
                    });

                if ($groupId !== null) {
                    $query->orWhereRaw("details->>'billing_group_id' = ?", [$groupId])
                        ->orWhereIn('account_id', static function (Builder $sub) use ($groupId): void {
                            $sub->select('budget_account_id')
                                ->from('llm_accounts')
                                ->where('billing_group_id', $groupId);
                        });
                }
            })
            ->exists();
    }

    /**
     * Executes an attempt callback across ordered failover routes up to max_failover_hops.
     * Callback returns either the successful result or an array with HTTP failure metadata:
     * `['ok' => false, 'status' => int, 'body' => string, 'headers' => array<string, string|list<string>>, 'provider' => ?string]`.
     *
     * @param  callable(ResolvedExecutionTarget): mixed  $attemptRunner
     */
    public function resolveWithFailover(
        TargetSelectionRequest $request,
        callable $attemptRunner,
        ?int $maxHops = null,
        ?CarbonImmutable $now = null,
    ): mixed {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $hops = $maxHops ?? $this->settings->routing()['max_failover_hops'];
        $maxAttempts = max(1, $hops + 1);
        $currentRequest = $request;
        $lastClassification = null;
        $lastResolved = null;
        /** @var array<string, mixed> $lastOutcome */
        $lastOutcome = [];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $resolved = $this->resolve($currentRequest, $clock);
            if ($resolved instanceof AllTargetsExhausted) {
                return $resolved;
            }

            $outcome = $attemptRunner($resolved);
            if (! is_array($outcome) || ($outcome['ok'] ?? true) === true) {
                $this->confirmLaunch($resolved->account->label, $resolved->model->model_key);

                return $outcome;
            }

            /** @var array<string, mixed> $normalizedOutcome */
            $normalizedOutcome = [];
            foreach ($outcome as $k => $v) {
                if (is_string($k)) {
                    $normalizedOutcome[$k] = $v;
                }
            }

            $status = is_int($normalizedOutcome['status'] ?? null) ? $normalizedOutcome['status'] : 500;
            $body = is_string($normalizedOutcome['body'] ?? null) ? $normalizedOutcome['body'] : '';
            /** @var array<string, string|list<string>> $rawHeaders */
            $rawHeaders = is_array($normalizedOutcome['headers'] ?? null) ? $normalizedOutcome['headers'] : [];
            $providerCode = is_string($normalizedOutcome['provider'] ?? null)
                ? $normalizedOutcome['provider']
                : $resolved->account->provider->driver;

            $classification = $this->classifyError($providerCode, $status, $body, $rawHeaders, $clock);
            $lastClassification = $classification;
            $lastResolved = $resolved;
            $lastOutcome = $normalizedOutcome;

            if ($classification->kind === ProviderErrorKind::Unknown) {
                return new FailoverExecutionFailure(
                    reason: 'unknown_outcome_preserved',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: null,
                    attemptsExecuted: $attempt,
                    preserveReservation: true,
                );
            }

            if ($classification->kind === ProviderErrorKind::FileProcessing) {
                return new FailoverExecutionFailure(
                    reason: 'file_processing_delay',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: $classification->retryAfterSeconds ?? 3,
                    attemptsExecuted: $attempt,
                );
            }

            if ($classification->kind === ProviderErrorKind::ContextLengthExceeded) {
                return new FailoverExecutionFailure(
                    reason: 'split_required',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: null,
                    attemptsExecuted: $attempt,
                );
            }

            if ($classification->kind === ProviderErrorKind::ClientRejected) {
                return new FailoverExecutionFailure(
                    reason: 'client_rejected',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: null,
                    attemptsExecuted: $attempt,
                );
            }

            $nextRequest = $currentRequest->withExcludedAccountId($resolved->account->id);
            $nextResolved = $this->handleProviderFailure(
                account: $resolved->account,
                providerCode: $providerCode,
                httpStatus: $status,
                body: $body,
                headers: $rawHeaders,
                failoverRequest: $attempt < $maxAttempts ? $nextRequest : null,
                now: $clock,
            );

            if ($nextResolved instanceof AllTargetsExhausted) {
                return $nextResolved;
            }

            $currentRequest = $nextRequest;
        }

        return new FailoverExecutionFailure(
            reason: 'max_failover_hops_reached',
            classification: $lastClassification,
            lastTarget: $lastResolved,
            lastOutcome: $lastOutcome,
            retryAfterSeconds: $lastClassification->retryAfterSeconds,
            attemptsExecuted: $maxAttempts,
        );
    }

    /**
     * Converts a resolved target into a strictly codec-valid pinned context suitable for the durable request ledger.
     */
    public static function toPinnedContext(ResolvedExecutionTarget $resolved, string $routePolicyVersion = 'smart/1'): PinnedLlmContext
    {
        $driver = $resolved->account->provider->driver;
        $maxOutputTokens = max(1, $resolved->pricing->outputMaxTokens);
        $rawApiVersion = $resolved->account->provider->connection_config->get('api_version');
        $apiVersion = is_string($rawApiVersion) && $rawApiVersion !== '' ? $rawApiVersion : 'v1';

        if ($driver === 'openai') {
            $mergedCapabilities = [
                ...($resolved->model->capabilities ?? []),
                ...($resolved->target->capabilities_override ?? []),
            ];
            $supportsBreakpoints = ($mergedCapabilities['prompt_cache_breakpoints'] ?? false) === true;
            $supportedTtls = array_values(array_filter(
                is_array($mergedCapabilities['prompt_cache_ttls'] ?? null) ? $mergedCapabilities['prompt_cache_ttls'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            ));
            $options = [
                'max_output_tokens' => $maxOutputTokens,
                'expected_prefix_reuses' => $resolved->plannedCacheTtl !== 'none'
                    ? max(2, $resolved->expectedPrefixReuses)
                    : 1,
                'prompt_cache_breakpoints' => $supportsBreakpoints,
                'prompt_cache_ttls' => implode(',', $supportedTtls),
            ];

            if ($resolved->plannedCacheTtl !== 'none') {
                $options['prompt_cache_ttl'] = $resolved->plannedCacheTtl;
            }

            $mappedTier = match ($resolved->serviceTier) {
                'standard' => 'default',
                'auto', 'default', 'flex', 'priority', 'scale' => $resolved->serviceTier,
                default => null,
            };
            if ($mappedTier !== null) {
                $options['service_tier'] = $mappedTier;
            }

            $thinking = $resolved->resolvedEffort !== null
                ? ['effort' => $resolved->resolvedEffort]
                : [];

            return new PinnedLlmContext(
                provider: $driver,
                account: $resolved->account->budget_account_id,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
            );
        }

        if ($driver === 'gemini') {
            $isGemini4 = GeminiGenerateContentClient::isGemini4($resolved->model->model_key);
            if ($isGemini4) {
                $apiVersion = 'v1';
            }

            $apiSurface = $resolved->apiSurface ?? ($resolved->inputMode === 'whole_pdf_interactions' ? 'interactions' : 'generate_content');
            $options = [
                'max_output_tokens' => $maxOutputTokens,
                'api_surface' => $apiSurface,
            ];

            $thinking = [];
            if ($resolved->resolvedEffort !== null && ! in_array($resolved->resolvedEffort, ['none', 'minimal'], true)) {
                $thinking = ['level' => $resolved->resolvedEffort === 'max' ? 'xhigh' : $resolved->resolvedEffort];
            }

            return new PinnedLlmContext(
                provider: $driver,
                account: $resolved->account->budget_account_id,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
            );
        }

        if ($driver === 'agenthub') {
            $connectionId = $resolved->account->remote_connection_id ?? 'default';
            $hubAccount = $resolved->account->budget_account_id;
            $hubOrigin = $resolved->account->provider->base_url;
            if ($hubOrigin === null || $hubOrigin === '') {
                try {
                    $configured = AgentHubConnection::configured($connectionId);
                    $hubAccount = $configured->account;
                    $hubOrigin = $configured->origin;
                } catch (\Throwable) {
                    $hubOrigin = '';
                }
            }

            $options = [
                'connection_id' => $connectionId,
                'remote_account_id' => $resolved->account->remote_account_id,
                'remote_provider' => $resolved->account->remote_provider ?? 'agenthub',
                'billing_mode' => $resolved->account->billing_mode,
                'failover_policy' => 'none',
                'input_mode' => $resolved->inputMode,
            ];
            if ($hubOrigin !== '') {
                $options['origin'] = $hubOrigin;
            }
            if ($resolved->account->billing_mode === 'metered_api') {
                $options['agenthub_pricing'] = CanonicalJson::encode($resolved->target->effectivePricing());
            }

            $thinking = $resolved->resolvedEffort !== null
                ? ['effort' => $resolved->resolvedEffort]
                : [];

            return new PinnedLlmContext(
                provider: $driver,
                account: $hubAccount,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
            );
        }

        $options = ['max_output_tokens' => $maxOutputTokens];
        $thinking = $resolved->resolvedEffort !== null
            ? ['effort' => $resolved->resolvedEffort]
            : [];

        return new PinnedLlmContext(
            provider: $driver,
            account: $resolved->account->budget_account_id,
            apiVersion: $apiVersion,
            model: $resolved->model->model_key,
            routePolicyVersion: $routePolicyVersion,
            options: $options,
            thinking: $thinking,
            catalogAccountId: $resolved->account->id,
        );
    }

    /**
     * @param  EloquentCollection<int, LlmRoutingPolicy>  $policies
     * @param  array<string, mixed>  $routingSettings
     * @return EloquentCollection<int, LlmRoutingPolicy>
     */
    private function orderPolicies(
        EloquentCollection $policies,
        TargetSelectionRequest $request,
        array $routingSettings,
        bool $hasNonApiCandidates = false,
    ): EloquentCollection {
        $geminiMinPages = is_int($routingSettings['gemini_whole_pdf_min_pages'] ?? null)
            ? $routingSettings['gemini_whole_pdf_min_pages']
            : 75;
        $wholePdfThreshold = $request->isScanned
            ? self::GEMINI_WHOLE_PDF_SCANNED_MIN_PAGES
            : $geminiMinPages;

        $preferGeminiWholePdf = $request->pageCount > $wholePdfThreshold;
        $preferTerraChunk = ! $preferGeminiWholePdf && $request->expectedPrefixReuses === 1;
        $preferSubscription = $hasNonApiCandidates
            && (($routingSettings['prefer_subscription_quota_over_api'] ?? true) === true)
            && (($routingSettings['agenthub_enabled'] ?? true) === true);

        $indexed = [];
        foreach ($policies->values() as $originalIndex => $policy) {
            $isGemini4 = GeminiGenerateContentClient::isGemini4($policy->model->model_key);
            $gemini4Boost = $preferGeminiWholePdf ? ($isGemini4 ? 0 : 1) : 0;

            $subscriptionBoost = $preferSubscription
                ? ($policy->preferred_execution_via === 'agenthub_cli' ? 0 : 1)
                : 0;

            $vendorBoost = 0;
            if (! $preferGeminiWholePdf && $preferTerraChunk) {
                $vendorBoost = $policy->model->model_key === 'gpt-6.1-terra' ? 0 : 1;
            }

            $modeBoost = 0;
            if ($request->preferredMode !== null) {
                $modeBoost = $policy->input_mode === $request->preferredMode ? 0 : 1;
            } elseif ($request->purposeValue === 'attached_full') {
                $modeBoost = $policy->input_mode === 'attached_document_dialogue' ? 0 : 1;
            }

            $indexed[] = [
                'policy' => $policy,
                'gemini4Boost' => $gemini4Boost,
                'subscriptionBoost' => $subscriptionBoost,
                'modeBoost' => $modeBoost,
                'vendorBoost' => $vendorBoost,
                'originalIndex' => $originalIndex,
            ];
        }

        usort($indexed, static function (array $left, array $right): int {
            return ($left['gemini4Boost'] <=> $right['gemini4Boost'])
                ?: ($left['subscriptionBoost'] <=> $right['subscriptionBoost'])
                ?: ($left['modeBoost'] <=> $right['modeBoost'])
                ?: ($left['vendorBoost'] <=> $right['vendorBoost'])
                ?: ($left['originalIndex'] <=> $right['originalIndex']);
        });

        /** @var EloquentCollection<int, LlmRoutingPolicy> */
        return new EloquentCollection(array_map(static fn (array $row): LlmRoutingPolicy => $row['policy'], $indexed));
    }

    /**
     * @param  array<string, mixed>  $routingSettings
     * @param  array<string, mixed>  $budgetSettings
     */
    private function evaluateCandidate(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ExecutionTarget $target,
        CarbonImmutable $clock,
        array $routingSettings,
        array $budgetSettings,
        bool $hasNonApiCandidates,
    ): ResolvedExecutionTarget|string {
        $account = $target->account;
        $model = $target->model;

        if ($account === null || $model === null) {
            return 'missing_relation';
        }

        if (LlmModel::isBannedModelKey($model->model_key) || LlmModel::isBannedModelKey($target->remote_model_id)) {
            return 'banned_model';
        }

        if (! $target->locally_enabled || ! $target->is_available_remote || ! $model->is_active || ! $account->locally_enabled || ! $account->is_available_remote) {
            return 'disabled';
        }

        if (! $account->provider->is_active) {
            return 'provider_inactive';
        }

        if ($model->eol_date !== null && $model->eol_date->lte($clock->startOfDay())) {
            return 'model_eol';
        }

        $capabilities = $target->effectiveCapabilities();
        if ($account->billing_tier === LlmAccount::BANNED_BILLING_TIER
            || $account->billing_tier === 'unknown_unverified'
            || ($capabilities['allows_free_tier_commercial'] ?? false) === true) {
            return 'banned_billing_tier';
        }

        $isAgentHub = in_array($account->execution_via, ['agenthub_cli', 'agenthub_api'], true);
        if ($isAgentHub && ! ($routingSettings['agenthub_enabled'] ?? true)) {
            return 'agenthub_disabled';
        }

        if (in_array($account->id, $request->excludedAccountIds, true)) {
            return 'excluded_account';
        }

        if ($account->status !== 'active') {
            return 'account_status:'.$account->status;
        }

        if ($account->billing_group_id !== null
            && $account->billing_group_id !== ''
            && ($budgetSettings['gemini_prepay_auto_pause_on_402'] ?? true)
            && LlmAccount::query()
                ->where('billing_group_id', $account->billing_group_id)
                ->where('status', 'balance_exhausted')
                ->whereIn('status_reason', [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'])
                ->whereRaw("COALESCE(billing_sync_config->'holds'->'balance_hold'->>'scope', '') <> 'single_account'")
                ->exists()) {
            return 'billing_group_balance_exhausted';
        }

        if ($account->cooldown_until !== null && $account->cooldown_until->gt($clock)) {
            return 'account_cooldown';
        }

        if (in_array($target->availability, ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true)) {
            return 'target_unavailable:'.$target->availability;
        }

        if ($target->availability === 'cooldown' && ($target->cooldown_until === null || $target->cooldown_until->gt($clock))) {
            return 'target_cooldown';
        }

        if ($target->cooldown_until !== null && $target->cooldown_until->gt($clock)) {
            return 'target_cooldown';
        }

        if ($policy->preferred_execution_via !== null && $account->execution_via !== $policy->preferred_execution_via) {
            return 'execution_via_mismatch';
        }

        if ($policy->pinned_account_id !== null && $account->id !== $policy->pinned_account_id) {
            return 'pinned_account_mismatch';
        }

        $allowPaidFallback = (bool) ($routingSettings['allow_paid_api_fallback'] ?? true);
        if ($account->billing_mode === 'metered_api'
            && ! $allowPaidFallback
            && $request->purposeValue !== 'screening'
            && ($request->hasNonApiStepsInPlan || $hasNonApiCandidates)) {
            return 'paid_api_fallback_disabled';
        }

        $effectiveContext = $target->effectiveContextWindow();
        if ($effectiveContext <= 0 || ($request->estimatedInputTokens + $request->estimatedOutputTokens) * 10 > $effectiveContext * 9) {
            return 'context_window_exceeded';
        }

        $openaiMaxPromptTokens = is_int($routingSettings['openai_max_prompt_tokens'] ?? null)
            ? $routingSettings['openai_max_prompt_tokens']
            : 240_000;
        if ($model->vendor === 'openai' && $account->execution_via === 'direct_api' && $request->estimatedInputTokens > $openaiMaxPromptTokens) {
            return 'openai_max_prompt_tokens_exceeded';
        }

        if ($request->requiresRawPdfVision && ($capabilities['raw_pdf_vision'] ?? false) !== true) {
            return 'missing_raw_pdf_vision';
        }

        if ($policy->input_mode === 'attached_document_dialogue' && ($capabilities['supports_attachments'] ?? false) !== true) {
            return 'missing_supports_attachments';
        }

        if ($account->provider->driver === 'agenthub' && $policy->max_output_tokens !== null) {
            return 'max_output_tokens_unsupported_on_agenthub';
        }

        $resolvedEffort = $this->resolveAllowedEffort($model, $target, $policy, $account->provider->driver);
        if ($resolvedEffort === false) {
            return 'effort_not_allowed';
        }

        /** @var LlmAccountQuotaSnapshot|null $snapshot */
        $snapshot = $account->quotaSnapshots->firstWhere('quota_group', $target->quota_group);
        if ($snapshot?->cooldown_until !== null && $snapshot->cooldown_until->gt($clock)) {
            return 'quota_group_cooldown';
        }

        if ($account->billing_mode === 'subscription_quota' && $snapshot !== null) {
            if ($snapshot->window_5h_state === 'exhausted' || $snapshot->window_7d_state === 'exhausted') {
                return 'quota_exhausted';
            }

            if ($snapshot->window_5h_used_fraction !== null) {
                $used5h = sprintf('%.6F', $snapshot->window_5h_used_fraction);
                $rawMin5h = $routingSettings['min_quota_5h_headroom'] ?? 0.06;
                $min5h = sprintf('%.6F', is_numeric($rawMin5h) ? (float) $rawMin5h : 0.06);
                if (bccomp(bcsub('1.000000', $used5h, 6), $min5h, 6) <= 0) {
                    return 'quota_5h_headroom_low';
                }
            }

            if ($snapshot->window_7d_used_fraction !== null) {
                $used7d = sprintf('%.6F', $snapshot->window_7d_used_fraction);
                $rawMin7d = $routingSettings['min_quota_7d_headroom'] ?? 0.04;
                $min7d = sprintf('%.6F', is_numeric($rawMin7d) ? (float) $rawMin7d : 0.04);
                if (bccomp(bcsub('1.000000', $used7d, 6), $min7d, 6) <= 0) {
                    return 'quota_7d_headroom_low';
                }
            }
        }

        try {
            [$pricing, $plannedCacheTtl, $serviceTier] = $this->buildPricingSnapshot(
                request: $request,
                policy: $policy,
                target: $target,
                account: $account,
                model: $model,
                capabilities: $capabilities,
                routingSettings: $routingSettings,
                budgetSettings: $budgetSettings,
                clock: $clock,
                resolvedEffort: $resolvedEffort,
            );
        } catch (\InvalidArgumentException) {
            return 'invalid_agenthub_pricing';
        }

        $upperBoundMicros = CostMath::upperBoundMicros($pricing, $plannedCacheTtl);

        if ($account->billing_mode === 'metered_api') {
            if ($policy->max_cost_usd_micros !== null && bccomp($upperBoundMicros, (string) $policy->max_cost_usd_micros, 0) > 0) {
                return 'policy_max_cost_exceeded';
            }

            $maxPerDocUsd = is_string($budgetSettings['max_cost_per_document_usd'] ?? null)
                ? $budgetSettings['max_cost_per_document_usd']
                : '2.50';
            $maxPerDocMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($maxPerDocUsd));
            $docSpent = $request->documentVersionId !== null
                ? $this->spendReader->documentSpentMicros($request->documentVersionId)
                : '0';
            if (bccomp(bcadd($docSpent, $upperBoundMicros, 0), $maxPerDocMicros, 0) > 0) {
                return 'max_cost_per_document_exceeded';
            }

            $remainingMicros = $this->spendReader->accountRemainingMicros($account);
            if ($remainingMicros !== null && (bccomp($remainingMicros, '0', 0) <= 0 || bccomp($remainingMicros, $upperBoundMicros, 0) < 0)) {
                return 'insufficient_balance';
            }

            if ($account->daily_budget_micros !== null) {
                $accountDaily = $this->spendReader->accountDailySpentMicros($account, $clock);
                if (bccomp(bcadd($accountDaily, $upperBoundMicros, 0), (string) $account->daily_budget_micros, 0) > 0) {
                    return 'account_daily_budget_exceeded';
                }
            }

            $globalCapUsd = is_string($budgetSettings['global_daily_spend_cap_usd'] ?? null)
                ? $budgetSettings['global_daily_spend_cap_usd']
                : '50.00';
            $globalCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($globalCapUsd));
            $globalDaily = $this->spendReader->globalDailySpentMicros($clock);
            if (bccomp(bcadd($globalDaily, $upperBoundMicros, 0), $globalCapMicros, 0) > 0) {
                return 'global_daily_spend_cap_exceeded';
            }

            if ($account->ten_min_spend_guard_micros !== null) {
                $tenMinSpent = $this->spendReader->accountTenMinSpentMicros($account, $clock);
                if (bccomp(bcadd($tenMinSpent, $upperBoundMicros, 0), (string) $account->ten_min_spend_guard_micros, 0) > 0) {
                    return 'ten_min_spend_guard_exceeded';
                }
            }
        }

        $score = $this->scoreCandidate($account, $target, $snapshot, $routingSettings);

        return new ResolvedExecutionTarget(
            account: $account,
            model: $model,
            target: $target,
            policy: $policy,
            pricing: $pricing,
            inputMode: $policy->input_mode,
            plannedCacheTtl: $plannedCacheTtl,
            resolvedEffort: $resolvedEffort,
            score: $score,
            serviceTier: $serviceTier,
            expectedPrefixReuses: max(1, $request->expectedPrefixReuses),
            apiSurface: $model->vendor === 'gemini'
                ? ($policy->input_mode === 'whole_pdf_interactions' ? 'interactions' : 'generate_content')
                : null,
        );
    }

    /**
     * @return string|null|false false means policy/model effort rules reject this target.
     */
    private function resolveAllowedEffort(LlmModel $model, ExecutionTarget $target, LlmRoutingPolicy $policy, string $driver): string|null|false
    {
        $allowed = $target->effectiveAllowedEfforts();
        $isValidForCandidate = static function (string $candidate) use ($model, $target, $allowed, $driver): bool {
            if ($allowed !== [] && ! in_array($candidate, $allowed, true)) {
                return false;
            }

            if ($driver === 'agenthub') {
                return in_array($candidate, ['low', 'medium', 'high', 'xhigh', 'max'], true);
            }

            if ($model->vendor === 'openai') {
                return OpenAiResponsesClient::isAllowedEffort($model->model_key, $candidate)
                    && OpenAiResponsesClient::isAllowedEffort($target->remote_model_id, $candidate);
            }

            if ($model->vendor === 'gemini') {
                if (in_array($candidate, ['none', 'minimal'], true)) {
                    return false;
                }
                $normalized = $candidate === 'max' ? 'xhigh' : $candidate;

                return GeminiGenerateContentClient::isAllowedThinkingLevel($model->model_key, $normalized)
                    && GeminiGenerateContentClient::isAllowedThinkingLevel($target->remote_model_id, $normalized);
            }

            return true;
        };

        if ($policy->effort !== null) {
            return $isValidForCandidate($policy->effort) ? $policy->effort : false;
        }

        $defaultEffort = $target->effectiveDefaultEffort();
        if ($defaultEffort === null) {
            return null;
        }

        return $isValidForCandidate($defaultEffort) ? $defaultEffort : false;
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, mixed>  $routingSettings
     * @param  array<string, mixed>  $budgetSettings
     * @return array{0: PricingSnapshot, 1: string, 2: string}
     */
    private function buildPricingSnapshot(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ExecutionTarget $target,
        LlmAccount $account,
        LlmModel $model,
        array $capabilities,
        array $routingSettings,
        array $budgetSettings,
        CarbonImmutable $clock,
        ?string $resolvedEffort = null,
    ): array {
        $pricingData = $target->effectivePricing();

        $rawServiceTier = $policy->getAttribute('service_tier');
        $serviceTier = is_string($rawServiceTier) && $rawServiceTier !== ''
            ? $rawServiceTier
            : 'standard';
        if ($request->isBackgroundRun && $model->vendor === 'openai') {
            $configuredTier = is_string($routingSettings['openai_background_mode_tier'] ?? null)
                ? $routingSettings['openai_background_mode_tier']
                : 'standard';
            $tierSupported = match ($configuredTier) {
                'batch' => ($capabilities['supports_batch_api'] ?? false) === true,
                'flex' => ($capabilities['supports_flex_tier'] ?? false) === true,
                'bg_2h', 'bg_8h' => ($capabilities['supports_background_mode'] ?? false) === true,
                default => true,
            };
            if ($tierSupported) {
                $serviceTier = $configuredTier;
            }
        }

        $tierMultiplierKey = match ($serviceTier) {
            'batch' => 'batch_multiplier',
            'flex' => 'flex_multiplier',
            'bg_2h' => 'bg_2h_multiplier',
            'bg_8h' => 'bg_8h_multiplier',
            'priority' => 'priority_multiplier',
            default => null,
        };
        $rawTierMult = $tierMultiplierKey !== null ? ($pricingData[$tierMultiplierKey] ?? null) : null;
        $tierMultiplier = is_string($rawTierMult) && $rawTierMult !== '' ? $rawTierMult : '1.0';

        $regionalMultiplier = '1.0';
        if ($model->vendor === 'openai' && $account->execution_via === 'direct_api') {
            $rawRegional = $budgetSettings['openai_data_residency_multiplier']
                ?? $account->provider->connection_config->get('data_residency_multiplier')
                ?? '1.0';
            if (is_string($rawRegional) && $rawRegional !== '') {
                $regionalMultiplier = $rawRegional;
            }
        }

        $plannedCacheTtl = 'none';
        $promptCachingEnabled = (bool) ($routingSettings['enable_openai_prompt_caching'] ?? true);
        $supportsBreakpoints = ($capabilities['prompt_cache_breakpoints'] ?? false) === true;
        if ($request->expectedPrefixReuses >= 2 && $model->vendor === 'openai' && $promptCachingEnabled && $supportsBreakpoints) {
            $candidateTtl = is_string($routingSettings['openai_prompt_cache_ttl'] ?? null)
                ? $routingSettings['openai_prompt_cache_ttl']
                : '30m';
            $supportedTtls = is_array($capabilities['prompt_cache_ttls'] ?? null) ? $capabilities['prompt_cache_ttls'] : [];
            if (in_array($candidateTtl, $supportedTtls, true)) {
                $hasRate = match ($candidateTtl) {
                    '30m' => isset($pricingData['cache_write_30m_per_1m']) || isset($pricingData['cache_write_30m_per_1m_usd']),
                    '12h' => isset($pricingData['cache_write_12h_per_1m']) || isset($pricingData['cache_write_12h_per_1m_usd']),
                    default => false,
                };
                if ($hasRate) {
                    $plannedCacheTtl = $candidateTtl;
                }
            }
        }

        if ($account->provider->driver === 'agenthub') {
            $agentHubPricing = match ($account->billing_mode) {
                'subscription_quota' => new PricingSnapshot(
                    currency: 'USD',
                    version: 'agenthub/1',
                    purpose: OperationPurpose::Generate,
                    inputMaxTokens: 0,
                    outputMaxTokens: 0,
                    thinkingMaxTokens: 0,
                    thinkingIncludedInOutput: false,
                    inputPerMillion: 0,
                    outputPerMillion: 0,
                    thinkingPerMillion: 0,
                    fixedCharge: 0,
                    cacheCreateCharge: 0,
                    storageTokenHoursMax: 0,
                    storagePerTokenHour: 0,
                    boundEvidence: 'agenthub:subscription_quota:strict',
                    validUntil: '9999-12-31T00:00:00Z',
                ),
                'metered_api' => AgentHubPricing::metered($pricingData),
                default => throw new \InvalidArgumentException('Unsupported AgentHub billing mode.'),
            };

            return [$agentHubPricing, 'none', $serviceTier];
        }

        $maxOutputCap = $policy->max_output_tokens !== null
            ? min($policy->max_output_tokens, $model->max_output_tokens)
            : $model->max_output_tokens;
        $outputMaxTokens = $account->provider->driver === 'agenthub'
            ? 0
            : max(1, $request->estimatedOutputTokens > 0
                ? min($request->estimatedOutputTokens, $maxOutputCap)
                : $maxOutputCap);

        $thinkingIncludedInOutput = (bool) ($pricingData['thinking_included_in_output'] ?? $model->thinkingIncludedInOutput());
        $thinkingMaxTokens = 0;
        if (! $thinkingIncludedInOutput && $outputMaxTokens > 0) {
            if (($resolvedEffort !== null && ! in_array($resolvedEffort, ['none'], true))
                || GeminiGenerateContentClient::isGemini4($model->model_key)) {
                $thinkingMaxTokens = $outputMaxTokens;
            }
        }

        $currency = is_string($pricingData['currency'] ?? null) && $pricingData['currency'] !== ''
            ? $pricingData['currency']
            : 'USD';

        $pricing = new PricingSnapshot(
            currency: $currency,
            version: 'catalog/2',
            purpose: OperationPurpose::Generate,
            inputMaxTokens: $request->estimatedInputTokens,
            outputMaxTokens: $outputMaxTokens,
            thinkingMaxTokens: $thinkingMaxTokens,
            thinkingIncludedInOutput: $thinkingIncludedInOutput,
            inputPerMillion: $this->pricingInt($pricingData, 'input_per_1m', $model->inputPer1mMicros()),
            outputPerMillion: $this->pricingInt($pricingData, 'output_per_1m', $model->outputPer1mMicros()),
            thinkingPerMillion: $this->pricingInt($pricingData, 'thinking_per_1m', $model->thinkingPer1mMicros()),
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'smart_routing:'.$model->model_key.':'.$target->id,
            validUntil: $clock->addDay()->toIso8601String(),
            cachedInputPerMillion: $this->pricingInt($pricingData, 'cached_input_per_1m', $model->cachedInputPer1mMicros()),
            schemaVersion: 2,
            cacheWrite30mPerMillion: $this->nullablePricingInt($pricingData, 'cache_write_30m_per_1m', $model->cacheWrite30mPer1mMicros()),
            cacheWrite12hPerMillion: $this->nullablePricingInt($pricingData, 'cache_write_12h_per_1m', $model->cacheWrite12hPer1mMicros()),
            longContextThresholdTokens: $model->long_context_threshold_tokens,
            longContextInputMultiplier: is_string($pricingData['long_context_input_multiplier'] ?? null)
                ? $pricingData['long_context_input_multiplier']
                : $model->longContextInputMultiplier(),
            longContextOutputMultiplier: is_string($pricingData['long_context_output_multiplier'] ?? null)
                ? $pricingData['long_context_output_multiplier']
                : $model->longContextOutputMultiplier(),
            serviceTier: $serviceTier,
            tierMultiplier: $tierMultiplier,
            regionalMultiplier: $regionalMultiplier,
            plannedCacheTtl: $plannedCacheTtl,
        );

        return [$pricing, $plannedCacheTtl, $serviceTier];
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function pricingInt(array $pricingData, string $key, int $fallback): int
    {
        $val = $pricingData[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }

        return is_numeric($val) ? (int) $val : $fallback;
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function nullablePricingInt(array $pricingData, string $key, ?int $fallback): ?int
    {
        $val = $pricingData[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }

        return is_numeric($val) ? (int) $val : $fallback;
    }

    /**
     * @param  array<string, mixed>  $routingSettings
     */
    private function scoreCandidate(
        LlmAccount $account,
        ExecutionTarget $target,
        ?LlmAccountQuotaSnapshot $snapshot,
        array $routingSettings,
    ): float {
        $score = $account->active_inflight < $account->max_concurrency ? 100.0 : 0.0;

        if ($account->billing_mode === 'subscription_quota') {
            $used7d = $snapshot !== null && $snapshot->window_7d_used_fraction !== null ? $snapshot->window_7d_used_fraction : 0.50;
            $used5h = $snapshot !== null && $snapshot->window_5h_used_fraction !== null ? $snapshot->window_5h_used_fraction : 0.50;
            $score += 10.0 * (0.65 * (1.0 - $used7d) + 0.35 * (1.0 - $used5h));
            if (($routingSettings['prefer_subscription_quota_over_api'] ?? true) === true) {
                $score += 20.0;
            }
        } else {
            $score += (float) (100 - $target->priority);
        }

        return $score;
    }

    private function notifyRecoveryIfNeeded(string $accountLabel, string $modelKey): void
    {
        $resolvedIncident = false;
        if ($this->incidents !== null) {
            try {
                $resolvedIncident = $this->incidents->resolveAllRoutesExhausted();
            } catch (\Throwable) {
                $resolvedIncident = false;
            }
        }

        if ($resolvedIncident) {
            $this->alerts?->notifyAllRoutesRecovered($accountLabel, $modelKey, force: true);

            return;
        }

        $this->alerts?->notifyAllRoutesRecovered($accountLabel, $modelKey);
    }

    /**
     * @param  EloquentCollection<int, LlmRoutingPolicy>  $policies
     * @param  EloquentCollection<int, ExecutionTarget>  $allTargets
     * @param  list<array{policy_id: int, target_id: string, account_id: string, reason: string}>  $rejections
     */
    private function handleAllExhausted(
        TargetSelectionRequest $request,
        EloquentCollection $policies,
        EloquentCollection $allTargets,
        array $rejections,
        CarbonImmutable $clock,
    ): AllTargetsExhausted {
        $nextRetryAt = $this->estimateNextRetryAt($allTargets, $clock);
        $pendingDocuments = 0;
        $pausedScopes = [];
        if ($this->incidents !== null) {
            try {
                if (! $this->hasSelectableActiveAccounts($clock)) {
                    $pausedScopes = $this->incidents->pauseAnalysisScopes(
                        'Нет активных LLM-ключей для анализа — автоматическая пауза.'
                    );
                }
            } catch (\Throwable) {
                // Auto-pause must never suppress incident opening or alerting.
            }

            try {
                $pendingDocuments = $this->incidents->countPendingDocuments();
                $evidence = [
                    'doc_type' => $request->docType,
                    'purpose' => $request->purposeValue,
                    'tier' => $request->tierValue,
                    'page_count' => $request->pageCount,
                    'policy_count' => $policies->count(),
                    'rejection_count' => count($rejections),
                    'next_retry_at' => $nextRetryAt->toIso8601String(),
                ];
                if ($pausedScopes !== []) {
                    $evidence['paused_scopes'] = implode(',', $pausedScopes);
                }
                $this->incidents->openAllRoutesExhausted($evidence);
            } catch (\Throwable) {
                // Incident logging must never suppress AllTargetsExhausted return/alerting.
            }
        }

        $accountSummaries = $this->buildAccountSummaries();
        $this->alerts?->notifyAllRoutesExhausted($accountSummaries, $pendingDocuments, $nextRetryAt);

        return new AllTargetsExhausted(
            nextRetryAt: $nextRetryAt,
            diagnostics: [
                'policy_count' => $policies->count(),
                'target_count' => $allTargets->count(),
                'rejections' => $rejections,
                'account_summaries' => $accountSummaries,
                'pending_documents' => $pendingDocuments,
                'paused_scopes' => $pausedScopes,
            ],
        );
    }

    private function hasSelectableActiveAccounts(CarbonImmutable $clock): bool
    {
        return LlmAccount::query()
            ->selectable()
            ->where(static function ($query) use ($clock): void {
                $query->whereNull('cooldown_until')
                    ->orWhere('cooldown_until', '<=', $clock);
            })
            ->whereHas('provider', static fn ($query) => $query->where('is_active', true))
            ->exists();
    }

    private function pauseAnalysisIfNoActiveAccounts(
        LlmAccount $account,
        ProviderErrorClassification $classification,
        int $httpStatus,
        CarbonImmutable $clock,
    ): void {
        if ($this->hasSelectableActiveAccounts($clock)) {
            return;
        }

        $reasonCode = $classification->providerCode ?? $classification->kind->value;
        $pauseReason = sprintf(
            'Нет активных LLM-ключей после %s (%s, HTTP %d) — анализ поставлен на паузу.',
            $account->label,
            $reasonCode,
            $httpStatus,
        );

        $pausedScopes = [];
        if ($this->incidents !== null) {
            try {
                $pausedScopes = $this->incidents->pauseAnalysisScopes($pauseReason);
            } catch (\Throwable) {
                // Auto-pause must never block incident opening.
            }

            try {
                $evidence = [
                    'trigger_account_id' => $account->id,
                    'trigger_account_label' => $account->label,
                    'error_kind' => $classification->kind->value,
                    'error_code' => $reasonCode,
                    'http_status' => $httpStatus,
                    'occurred_at' => $clock->toIso8601String(),
                ];
                if ($pausedScopes !== []) {
                    $evidence['paused_scopes'] = implode(',', $pausedScopes);
                }
                $this->incidents->openAllRoutesExhausted($evidence);
            } catch (\Throwable) {
                // Incident recording must never break failure handling.
            }
        }

        $scopesNote = $pausedScopes !== [] ? ' Приостановлены scopes: '.implode(', ', $pausedScopes).'.' : '';
        $this->alerts?->notifySpendGuardPaused(
            dedupKey: 'no_active_llm_accounts',
            title: 'Нет активных LLM-ключей — процесс анализа поставлен на паузу',
            details: "Последний активный ключ «{$account->label}» деактивирован (HTTP {$httpStatus}, {$reasonCode}).{$scopesNote}",
        );
    }

    /**
     * @param  EloquentCollection<int, ExecutionTarget>  $targets
     */
    private function estimateNextRetryAt(EloquentCollection $targets, CarbonImmutable $clock): CarbonImmutable
    {
        $candidate = $clock->addSeconds(self::MAX_RETRY_HORIZON_SECONDS);

        foreach ($targets as $target) {
            foreach ([$target->cooldown_until, $target->account?->cooldown_until] as $cooldown) {
                if ($cooldown !== null && $cooldown->gt($clock) && $cooldown->lt($candidate)) {
                    $candidate = $cooldown;
                }
            }

            if ($target->account !== null) {
                foreach ($target->account->quotaSnapshots as $snapshot) {
                    foreach ([$snapshot->cooldown_until, $snapshot->window_5h_resets_at] as $resetAt) {
                        if ($resetAt !== null && $resetAt->gt($clock) && $resetAt->lt($candidate)) {
                            $candidate = $resetAt;
                        }
                    }
                }
            }
        }

        return $candidate;
    }

    /**
     * @return list<string>
     */
    private function buildAccountSummaries(): array
    {
        $accounts = LlmAccount::query()
            ->with('quotaSnapshots')
            ->orderBy('label')
            ->get();

        $summaries = [];
        foreach ($accounts as $account) {
            if ($account->billing_mode === 'metered_api') {
                $remaining = $this->spendReader->accountRemainingMicros($account);
                $remainingLabel = $remaining === null
                    ? 'n/a'
                    : '$'.bcdiv($remaining, '1000000', 2);
                $summaries[] = sprintf('%s [%s] остаток=%s', $account->label, $account->status, $remainingLabel);

                continue;
            }

            /** @var LlmAccountQuotaSnapshot|null $snap */
            $snap = $account->quotaSnapshots->first();
            $p5h = $snap?->window_5h_used_fraction !== null ? sprintf('%.0f%%', $snap->window_5h_used_fraction * 100) : '?';
            $p7d = $snap?->window_7d_used_fraction !== null ? sprintf('%.0f%%', $snap->window_7d_used_fraction * 100) : '?';
            $reset = $snap?->window_5h_resets_at?->toIso8601String() ?? 'n/a';
            $summaries[] = sprintf('%s [%s] 5h=%s 7d=%s reset=%s', $account->label, $account->status, $p5h, $p7d, $reset);
        }

        return $summaries;
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyProviderError(
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers = [],
        ?CarbonImmutable $now = null,
    ): ProviderErrorClassification {
        return $this->classifyError($providerCode, $httpStatus, $body, $headers, ($now ?? CarbonImmutable::now('UTC'))->utc());
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function classifyError(
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers,
        CarbonImmutable $clock,
    ): ProviderErrorClassification {
        $policy = $this->receiptPolicies->for($providerCode);
        if ($policy instanceof HeaderAwareReceiptPolicy) {
            return $policy->classifyHttpError($httpStatus, $body, $headers, $clock->getTimestamp());
        }

        return new ProviderErrorClassification(
            kind: $httpStatus === 402 ? ProviderErrorKind::BalanceExhausted : ProviderErrorKind::Unknown,
            providerCode: null,
            retryAfterSeconds: ProviderErrorClassification::parseRetryAfterSeconds($headers, $clock->getTimestamp()),
            pauseBillingGroup: $providerCode === 'gemini' && $httpStatus === 402,
            shouldFailFast: $httpStatus === 402,
        );
    }

    /**
     * @return list<string>
     */
    private function affectedLabelsForPause(LlmAccount $account, ?string $groupId): array
    {
        if ($groupId !== null && $groupId !== '') {
            /** @var list<string> */
            return LlmAccount::query()
                ->where('billing_group_id', $groupId)
                ->orderBy('label')
                ->pluck('label')
                ->all();
        }

        return [$account->label];
    }

    private static function nextPacificMidnight(CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTimezone('America/Los_Angeles')
            ->addDay()
            ->startOfDay()
            ->utc();
    }
}
