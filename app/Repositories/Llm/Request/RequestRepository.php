<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Request;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Dto\Llm\Requests\CostMath;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderCall;
use App\Dto\Llm\Requests\ProviderOperationIds;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Dto\Llm\Requests\ReceiptAssessment;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ReceiptOutcome;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Billing\AccountSpendWindowReader;
use App\Services\Llm\Execution\ProviderCodecs;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Execution\ReceiptStore;
use App\Services\Llm\Providers\GeminiAssetReceiptPolicy;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Settings\SafeLlmSettings;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Generic persistence only: no knowledge of work, stages or analysis tables. */
final readonly class RequestRepository
{
    public function __construct(private FinancialReservationRepository $finance) {}

    public function approvedReplay(RequestIdentity $identity): bool
    {
        return ProviderRow::one("SELECT logical_request_id FROM llm_provider_requests WHERE logical_key=decode(?,'hex')
            AND replay_of IS NOT NULL AND command_id IS NOT NULL AND replay_actor IS NOT NULL AND replay_reason IS NOT NULL", [$identity->logicalKey]) !== null;
    }

    public function authorize(ProviderOperationPlan $plan, string $attempt, int $generation, string $periodId, ?ProviderOperationIds $ids = null, ?ProviderWireRequest $wire = null, ?int $documentVersionId = null): AuthorizedProviderOperation
    {
        FinancialReservationRepository::requireTransaction();
        $wire?->assertOperation($plan);
        $ids ??= ProviderOperationIds::allocate();
        if (! Str::isUuid($attempt) || $generation < 1) {
            throw new \InvalidArgumentException('Invalid opaque operation owner.');
        }

        $effectiveDocVersionId = $documentVersionId ?? $plan->documentVersionId ?? $this->resolveDocumentVersionIdFromRun($plan->identity->replayIntentId);

        // Single canonical lock order across resolveAndReserve() and authorize():
        // advisory locks (global_budget -> document scope) BEFORE row locks (budget_accounts -> budget_periods -> llm_accounts -> requests -> calls).
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtext('llm_routing:global_budget'))");
        if ($effectiveDocVersionId !== null) {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', ['llm_routing:doc:'.$effectiveDocVersionId]);
        }

        $account = $this->finance->lockAccount($plan->context->account, $plan->pricing->currency);
        $period = $this->finance->lockPeriod($periodId, $plan->context->account, $plan->pricing->currency, $plan->pricing->validUntil);
        if (! $period->bool('current') || ! $period->bool('pricing_current')) {
            throw new OperationDenied('pricing_or_period_expired');
        }

        $now = CarbonImmutable::now('UTC');
        $catalogAccount = $this->lockCatalogAccountForContext($plan->context);
        if ($catalogAccount !== null) {
            $this->assertCatalogAccountEligibleLocked($catalogAccount, $now);
        }

        $requestId = $this->prepareLocked($plan, $ids->logicalRequestId);
        $request = ProviderRow::one('SELECT state,request_epoch,max_physical_attempts,context_json::text AS context_json FROM llm_provider_requests WHERE logical_request_id=? FOR UPDATE', [$requestId])
            ?? throw new \LogicException('Missing prepared request.');
        if ($request->int('max_physical_attempts') !== $plan->maxPhysicalAttempts) {
            throw new OperationDenied('physical_budget_policy_drift');
        }
        if ($request->string('context_json') !== $plan->context->json
            && PinnedLlmContext::restore($request->string('context_json')) != $plan->context) {
            throw new OperationDenied('pinned_context_conflict');
        }
        // Duplicate authorize is not a new reserve. It can only return the same unclaimed owner.
        $prior = ProviderRow::one('SELECT physical_call_id,owner_attempt_id,owner_work_generation FROM llm_provider_calls WHERE logical_request_id=? ORDER BY ordinal DESC LIMIT 1', [$requestId]);
        if ($request->string('state') === 'sending' && $prior !== null && $prior->string('owner_attempt_id') === $attempt && $prior->int('owner_work_generation') === $generation) {
            $call = $this->get($prior->string('physical_call_id'));
            if ($call->wireFingerprint !== $wire?->fingerprint) {
                throw new OperationDenied('sealed_wire_conflict');
            }
            if ($call->claimed) {
                throw new OperationDenied('already_claimed');
            }

            return $call->authorization;
        }
        $ordinal = $this->assertRetryEligibleLocked($request, $requestId, $prior, $plan, $wire);
        $this->finance->assertSendEligible($account, $plan->pricing->upperBound);
        if (bccomp($plan->pricing->upperBound, $period->decimal('available'), 8) > 0) {
            throw new OperationDenied('provider_budget');
        }

        $upperBoundMicros = CostMath::usdStringToMicros(FinancialAmount::normalize($plan->pricing->upperBound));
        if ($catalogAccount !== null && $catalogAccount->billing_mode === 'metered_api' && $upperBoundMicros > 0) {
            $spendReader = new AccountSpendWindowReader;
            $budgetSettings = (new SafeLlmSettings)->budget();
            $upperMicrosStr = (string) $upperBoundMicros;

            $maxPerDocMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['max_cost_per_document_usd']));
            $docSpentMicros = $effectiveDocVersionId !== null
                ? $spendReader->documentSpentMicros($effectiveDocVersionId)
                : '0';
            if (bccomp(bcadd($docSpentMicros, $upperMicrosStr, 0), $maxPerDocMicros, 0) > 0) {
                throw new OperationDenied('max_cost_per_document_exceeded');
            }

            $remainingMicros = $spendReader->accountRemainingMicros($catalogAccount);
            if ($remainingMicros !== null && bccomp($remainingMicros, $upperMicrosStr, 0) < 0) {
                throw new OperationDenied('provider_budget');
            }

            if ($catalogAccount->daily_budget_micros !== null) {
                $dailySpent = $spendReader->accountDailySpentMicros($catalogAccount, $now);
                if (bccomp(bcadd($dailySpent, $upperMicrosStr, 0), (string) $catalogAccount->daily_budget_micros, 0) > 0) {
                    throw new OperationDenied('provider_budget');
                }
            }

            $globalCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['global_daily_spend_cap_usd']));
            $globalDaily = $spendReader->globalDailySpentMicros($now);
            if (bccomp(bcadd($globalDaily, $upperMicrosStr, 0), $globalCapMicros, 0) > 0) {
                throw new OperationDenied('provider_budget');
            }

            if ($catalogAccount->ten_min_spend_guard_micros !== null) {
                $tenMinSpent = $spendReader->accountTenMinSpentMicros($catalogAccount, $now);
                if (bccomp(bcadd($tenMinSpent, $upperMicrosStr, 0), (string) $catalogAccount->ten_min_spend_guard_micros, 0) > 0) {
                    throw new OperationDenied('provider_budget');
                }
            }
        }

        $provider = ProviderRow::one('SELECT id FROM llm_providers WHERE code=? AND is_active=true', [$plan->context->provider])
            ?? throw new OperationDenied('provider_configuration_hold');
        $physical = $ids->physicalCallId;
        $reservation = $ids->reservationId;
        $token = $ids->authorizationToken;
        $epoch = $request->int('request_epoch') + ($ordinal > 1 ? 1 : 0);
        DB::insert("INSERT INTO llm_provider_calls(physical_call_id,logical_request_id,ordinal,provider_id,account_id,api_surface,model,request_epoch,
            owner_attempt_id,owner_work_generation,send_authorization_token,usage_status,cost_estimate,receipt_id,receipt_state,receipt_upload_key,receipt_disk,reservation_id,wire_fingerprint)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,'unknown',?,?,'pending',?,?,?,decode(?,'hex'))", [
            $physical, $requestId, $ordinal, $provider->int('id'), $plan->context->account, $plan->context->apiVersion, $plan->context->model,
            $epoch, $attempt, $generation, $token, $plan->pricing->upperBound, $ids->receiptId, ReceiptStore::uploadKeyFor($physical), ReceiptStore::resolveDisk(), $reservation, $wire?->fingerprint,
        ]);
        DB::insert("INSERT INTO llm_budget_reservations(id,operation_id,period_id,upper_bound,state,pricing_snapshot,pricing_snapshot_schema_version)
            VALUES (?,?,?,?,'reserved',?::jsonb,?)", [$reservation, $physical, $periodId, $plan->pricing->upperBound, $plan->pricing->json, $plan->pricing->schemaVersion]);
        DB::update('UPDATE llm_budget_periods SET reserved=reserved+? WHERE id=?', [$plan->pricing->upperBound, $periodId]);
        if ($catalogAccount !== null && $upperBoundMicros > 0) {
            DB::update(
                'UPDATE llm_accounts SET ledger_reserved_micros = ledger_reserved_micros + ?, updated_at = clock_timestamp() WHERE id = ?',
                [$upperBoundMicros, $catalogAccount->id],
            );
        }
        if ($effectiveDocVersionId !== null && Container::getInstance()->bound('db')) {
            DB::insert(
                "INSERT INTO llm_provider_call_states (physical_call_id, document_version_id, expires_at, created_at, updated_at)
                 VALUES (?, ?, clock_timestamp() + interval '30 days', clock_timestamp(), clock_timestamp())
                 ON CONFLICT (physical_call_id) DO UPDATE SET
                     document_version_id = COALESCE(llm_provider_call_states.document_version_id, EXCLUDED.document_version_id),
                     updated_at = clock_timestamp()",
                [$physical, $effectiveDocVersionId],
            );
        }
        DB::update("UPDATE llm_provider_requests SET state='sending',request_epoch=?,reservation_amount=? WHERE logical_request_id=?", [$epoch, $plan->pricing->upperBound, $requestId]);

        return new AuthorizedProviderOperation($requestId, $physical, $epoch, $token, $attempt, $generation, $reservation);
    }

    private function prepareLocked(ProviderOperationPlan $plan, string $id): string
    {
        $identity = $plan->identity;
        DB::insert("INSERT INTO llm_provider_requests(logical_request_id,logical_key,recipe_hash,input_hash,purpose,semantic_reask_ordinal,replay_intent_id,
            state,request_epoch,consumer_correlation_id,context_json,context_schema_version,max_physical_attempts)
            VALUES (?,decode(?,'hex'),decode(?,'hex'),decode(?,'hex'),?,?,?,'prepared',1,?,?::jsonb,1,?) ON CONFLICT(logical_key) DO NOTHING", [
            $id, $identity->logicalKey, $identity->recipeHash, $identity->inputHash, $identity->purpose->value, $identity->semanticReaskOrdinal,
            $identity->replayIntentId, $plan->consumerCorrelationId, $plan->context->json, $plan->maxPhysicalAttempts,
        ]);
        $row = ProviderRow::one("SELECT logical_request_id,consumer_correlation_id FROM llm_provider_requests WHERE logical_key=decode(?,'hex')", [$identity->logicalKey])
            ?? throw new \LogicException('Missing request dedup authority.');
        if ($row->string('consumer_correlation_id') !== $plan->consumerCorrelationId) {
            throw new OperationDenied('consumer_correlation_conflict');
        }

        return $row->string('logical_request_id');
    }

    public function get(string $physical): ProviderCall
    {
        $row = ProviderRow::one("SELECT c.*,encode(c.wire_fingerprint,'hex') AS wire_hex,q.purpose,q.state,encode(q.recipe_hash,'hex') AS recipe_hex,encode(q.input_hash,'hex') AS input_hex,
            q.context_json::text AS context_json,p.currency,r.period_id,r.upper_bound,encode(c.receipt_hash,'hex') AS receipt_hex
            FROM llm_provider_calls c JOIN llm_provider_requests q ON q.logical_request_id=c.logical_request_id
            JOIN llm_budget_reservations r ON r.id=c.reservation_id JOIN llm_budget_periods p ON p.id=r.period_id WHERE c.physical_call_id=?", [$physical])
            ?? throw new OperationDenied('physical_call_missing');

        return new ProviderCall(
            authorization: new AuthorizedProviderOperation(
                logicalRequestId: $row->string('logical_request_id'),
                physicalCallId: $physical,
                requestEpoch: $row->int('request_epoch'),
                sendAuthorizationToken: $row->string('send_authorization_token'),
                ownerAttemptId: $row->string('owner_attempt_id'),
                ownerWorkGeneration: $row->int('owner_work_generation'),
                reservationId: $row->string('reservation_id'),
            ),
            purpose: OperationPurpose::from($row->string('purpose')),
            recipeHash: $row->string('recipe_hex'),
            inputHash: $row->string('input_hex'),
            context: PinnedLlmContext::restore($row->string('context_json')),
            currency: $row->string('currency'),
            periodId: $row->string('period_id'),
            upperBound: $row->decimal('upper_bound'),
            requestState: $row->string('state'),
            claimed: $row->nullableString('send_claimed_at') !== null,
            receiptId: $row->string('receipt_id'),
            receiptDisk: $row->string('receipt_disk'),
            receiptUploadKey: $row->string('receipt_upload_key'),
            receiptHash: $row->nullableString('receipt_hex'),
            outcome: $row->nullableString('outcome'),
            recordedAssessment: $row->nullableString('receipt_hex') === null ? null : new ReceiptAssessment(
                outcome: ReceiptOutcome::from($row->string('outcome')),
                cost: $row->nullableString('cost_actual'),
                policyEvidence: $row->string('charge_evidence'),
                usage: ($usage = $row->nullableString('usage')) === null ? null : ProviderUsage::restore($usage),
                resolvedModelVersion: $row->nullableString('resolved_model_version'),
                finishReason: $row->nullableString('finish_reason'),
            ),
            wireFingerprint: $row->nullableString('wire_hex'),
            catalogAccountId: ($ctx = PinnedLlmContext::restore($row->string('context_json')))->catalogAccountId,
        );
    }

    private function assertRetryEligibleLocked(
        ProviderRow $request,
        string $requestId,
        ?ProviderRow $prior,
        ProviderOperationPlan $plan,
        ?ProviderWireRequest $wire,
    ): int {
        if (! in_array($request->string('state'), ['prepared', 'failed_known'], true)) {
            throw new OperationDenied('request_not_retry_eligible');
        }
        // An authorization is recorded before network admission. Only a proven
        // unclaimed revoke with a zero settlement can be omitted from the send budget.
        $history = ProviderRow::one(
            "SELECT COALESCE(max(c.ordinal), 0) AS last_ordinal,
                    count(*) FILTER (WHERE (
                        c.outcome = 'not_sent' AND c.receipt_state = 'not_sent'
                        AND c.charge_evidence = 'unclaimed_authorization_revoked'
                        AND c.send_claimed_at IS NULL AND c.sent_at IS NULL AND c.response_at IS NULL
                        AND c.http_status IS NULL AND c.receipt_hash IS NULL AND c.cost_actual = 0
                        AND r.operation_id = c.physical_call_id AND r.state = 'settled' AND r.settled_amount = 0
                    ) IS NOT TRUE) AS spent_attempts
             FROM llm_provider_calls c
             LEFT JOIN llm_budget_reservations r ON r.id = c.reservation_id
             WHERE c.logical_request_id = ?",
            [$requestId],
        ) ?? throw new \LogicException('Missing provider attempt history aggregate.');
        $ordinal = $history->int('last_ordinal') + 1;
        if ($history->int('spent_attempts') >= $request->int('max_physical_attempts')) {
            throw new OperationDenied('physical_attempt_budget_exhausted');
        }
        if ($prior === null) {
            return $ordinal;
        }
        $previous = $this->get($prior->string('physical_call_id'));
        if (! in_array($previous->outcome, ['not_sent', ReceiptOutcome::NonbillableRetry->value, ReceiptOutcome::NonbillableCacheMiss->value], true)) {
            throw new OperationDenied('retry_charge_unproven');
        }
        $cacheMisses = ProviderRow::one("SELECT count(*) AS count FROM llm_provider_calls WHERE logical_request_id=? AND outcome='known_nonbillable_cache_miss'", [$requestId])?->int('count') ?? 0;
        if ($cacheMisses > 0 && $wire === null && $previous->wireFingerprint !== null) {
            throw new OperationDenied('cache_miss_requires_uncached_wire');
        }
        if ($cacheMisses > 0 && $wire !== null) {
            if ($plan->identity->purpose !== OperationPurpose::Generate || ! $this->isUncachedGenerationBody($plan->context->provider, $wire->body)) {
                throw new OperationDenied('cache_miss_requires_uncached_wire');
            }
            $afterMiss = ProviderRow::one("SELECT count(*) AS count FROM llm_provider_calls WHERE logical_request_id=? AND ordinal>
                (SELECT min(ordinal) FROM llm_provider_calls WHERE logical_request_id=? AND outcome='known_nonbillable_cache_miss')
                AND send_claimed_at IS NOT NULL", [$requestId, $requestId])?->int('count') ?? 0;
            if ($afterMiss > 0) {
                throw new OperationDenied('uncached_retry_exhausted');
            }
        }
        if ($previous->outcome === ReceiptOutcome::NonbillableCacheMiss->value && $cacheMisses > 1) {
            throw new OperationDenied('uncached_retry_exhausted');
        }

        return $ordinal;
    }

    private function isUncachedGenerationBody(string $provider, string $body): bool
    {
        $container = Container::getInstance();
        $codecs = $container->bound(ProviderCodecs::class)
            ? $container->make(ProviderCodecs::class)
            : ProviderCodecs::default();
        if ($codecs->has($provider)) {
            return $codecs->for($provider)->isUncachedGenerationBody($body);
        }

        $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) && ! array_key_exists('cachedContent', $decoded);
    }

    /** @param-out ProviderRow $lockedAccount */
    public function lock(
        ProviderCall $expected,
        ?ProviderRow &$lockedAccount = null,
        ?LlmAccount &$lockedCatalogAccount = null,
        bool $lockCatalogAccount = false,
    ): ProviderCall {
        $lockedAccount = $this->finance->lockAccount($expected->context->account, $expected->currency);
        $this->finance->lockPeriod($expected->periodId, $expected->context->account, $expected->currency);
        $lockedCatalogAccount = $lockCatalogAccount ? $this->lockCatalogAccountForContext($expected->context) : null;
        ProviderRow::one('SELECT logical_request_id FROM llm_provider_requests WHERE logical_request_id=? FOR UPDATE', [$expected->authorization->logicalRequestId]);
        ProviderRow::one('SELECT physical_call_id FROM llm_provider_calls WHERE physical_call_id=? FOR UPDATE', [$expected->authorization->physicalCallId]);
        $current = $this->get($expected->authorization->physicalCallId);
        if ($current->authorization != $expected->authorization || $current->recipeHash !== $expected->recipeHash || $current->inputHash !== $expected->inputHash) {
            throw new OperationDenied('operation_identity_drift');
        }

        return $current;
    }

    /** Financial half of joint-send; caller owns the full consumer prefix and network atomicity. */
    public function claimFinancialLocked(AuthorizedProviderOperation $authorization, ?string $wireFingerprint = null): bool
    {
        $account = null;
        $catalogAccount = null;
        $call = $this->lock($this->get($authorization->physicalCallId), $account, $catalogAccount, lockCatalogAccount: true);
        if ($call->authorization != $authorization || $call->claimed || $call->requestState !== 'sending' || $call->outcome === 'not_sent'
            || $call->wireFingerprint !== $wireFingerprint) {
            return false;
        }
        $reservation = ProviderRow::one("SELECT state,(pricing_snapshot->>'valid_until')::timestamptz > clock_timestamp() AS pricing_current
            FROM llm_budget_reservations WHERE id=? FOR UPDATE", [$call->authorization->reservationId]);
        if ($reservation === null || $reservation->string('state') !== 'reserved' || ! $reservation->bool('pricing_current')) {
            throw new OperationDenied('pricing_or_reservation_expired');
        }
        $this->finance->assertSendEligible($account, $call->upperBound, alreadyReserved: true);
        if ($catalogAccount !== null) {
            $this->assertCatalogAccountEligibleLocked($catalogAccount, CarbonImmutable::now('UTC'));
        }

        return DB::update("UPDATE llm_provider_calls c SET send_claimed_at=clock_timestamp()
            FROM llm_provider_requests q WHERE c.physical_call_id=? AND c.send_authorization_token=? AND c.request_epoch=?
            AND c.send_claimed_at IS NULL AND c.receipt_state='pending' AND q.logical_request_id=c.logical_request_id AND q.state='sending' AND q.request_epoch=c.request_epoch",
            [$authorization->physicalCallId, $authorization->sendAuthorizationToken, $authorization->requestEpoch]) === 1;
    }

    private function resolveDocumentVersionIdFromRun(string $replayIntentId): ?int
    {
        if (! Str::isUuid($replayIntentId) || ! Container::getInstance()->bound('db')) {
            return null;
        }

        return ProviderRow::one('SELECT document_version_id FROM prc_analysis_runs WHERE id=?', [$replayIntentId])?->nullableInt('document_version_id');
    }

    private function lockCatalogAccountForContext(PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        $targetId = $context->catalogAccountId;
        if ($targetId !== null) {
            if (! Str::isUuid($targetId)) {
                throw new OperationDenied('provider_configuration_hold');
            }
            $groupId = LlmAccount::query()->whereKey($targetId)->value('billing_group_id');
            $locked = LlmAccount::query()
                ->with(['provider', 'quotaSnapshots'])
                ->where(static function ($query) use ($targetId, $groupId): void {
                    if (is_string($groupId) && $groupId !== '') {
                        $query->where('billing_group_id', $groupId)->orWhereKey($targetId);
                    } else {
                        $query->whereKey($targetId);
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var LlmAccount|null $account */
            $account = $locked->firstWhere('id', $targetId);
            if ($account === null || $account->provider->driver !== $context->provider) {
                throw new OperationDenied('provider_configuration_hold');
            }
            if ($context->provider !== 'agenthub' && $account->budget_account_id !== $context->account) {
                throw new OperationDenied('provider_configuration_hold');
            }

            return $account;
        }

        $remoteAccountId = $context->options['remote_account_id'] ?? null;
        $candidateIds = LlmAccount::query()
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider);
            })
            ->when(is_string($remoteAccountId) && $remoteAccountId !== '', static function ($query) use ($remoteAccountId): void {
                $query->where('remote_account_id', $remoteAccountId);
            })
            ->orderByRaw("CASE WHEN billing_mode = 'metered_api' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($candidateIds === []) {
            return null;
        }

        $primaryId = $candidateIds[0];
        $groupId = LlmAccount::query()->whereKey($primaryId)->value('billing_group_id');
        $locked = LlmAccount::query()
            ->with(['provider', 'quotaSnapshots'])
            ->where(static function ($query) use ($primaryId, $groupId): void {
                if (is_string($groupId) && $groupId !== '') {
                    $query->where('billing_group_id', $groupId)->orWhereKey($primaryId);
                } else {
                    $query->whereKey($primaryId);
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        /** @var LlmAccount|null $account */
        $account = $locked->firstWhere('id', $primaryId);

        return $account;
    }

    private function assertCatalogAccountEligibleLocked(LlmAccount $catalogAccount, CarbonImmutable $clock): void
    {
        if (! $catalogAccount->provider->is_active) {
            throw new OperationDenied('provider_configuration_hold');
        }
        if (! $catalogAccount->locally_enabled || ! $catalogAccount->is_available_remote) {
            throw new OperationDenied('paused');
        }
        if ($catalogAccount->status !== 'active') {
            throw new OperationDenied(match ($catalogAccount->status) {
                'balance_exhausted' => 'account_balance_exhausted',
                'spend_limit_exceeded' => 'account_spend_limit_exceeded',
                default => 'paused',
            });
        }
        if ($catalogAccount->cooldown_until !== null && $catalogAccount->cooldown_until->gt($clock)) {
            $retryAfter = max(1, $catalogAccount->cooldown_until->getTimestamp() - $clock->getTimestamp());

            throw new OperationDenied('account_cooldown', retryAfterSeconds: $retryAfter);
        }
        if ($catalogAccount->billing_group_id !== null && $catalogAccount->billing_group_id !== '') {
            $budgetSettings = (new SafeLlmSettings)->budget();
            if ($budgetSettings['gemini_prepay_auto_pause_on_402']) {
                $groupHeld = LlmAccount::query()
                    ->where('billing_group_id', $catalogAccount->billing_group_id)
                    ->where('status', 'balance_exhausted')
                    ->whereIn('status_reason', [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'])
                    ->whereRaw("COALESCE(billing_sync_config->'holds'->'balance_hold'->>'scope', '') <> 'single_account'")
                    ->exists();
                if ($groupHeld) {
                    throw new OperationDenied('billing_group_balance_exhausted');
                }
            }
        }
    }

    public function interruptLocked(ProviderCall $expected, bool $provedNotSent = false): void
    {
        $call = $this->lock($expected);
        $currentEpoch = ProviderRow::one('SELECT request_epoch FROM llm_provider_requests WHERE logical_request_id=?', [$call->authorization->logicalRequestId])?->int('request_epoch');
        if ($currentEpoch !== $call->authorization->requestEpoch) {
            return;
        }
        if (! in_array($call->requestState, ['sending', 'unknown'], true) || $call->receiptHash !== null) {
            return;
        }
        if (! $call->claimed || $provedNotSent) {
            $this->finance->settleLocked($call, '0');
            $receiptState = $call->claimed ? 'pre_send_not_sent' : 'not_sent';
            $evidence = $call->claimed ? 'pre_send_failure_proved_not_sent' : 'unclaimed_authorization_revoked';
            DB::update(
                "UPDATE llm_provider_calls SET receipt_state=?,outcome='not_sent',cost_actual=0,usage_status='known',charge_evidence=? WHERE physical_call_id=?",
                [$receiptState, $evidence, $call->authorization->physicalCallId],
            );
            DB::update("UPDATE llm_provider_requests SET state='failed_known',request_epoch=request_epoch+1 WHERE logical_request_id=?", [$call->authorization->logicalRequestId]);
        } else {
            DB::update("UPDATE llm_provider_calls SET receipt_state='unknown',outcome='unknown' WHERE physical_call_id=?", [$call->authorization->physicalCallId]);
            DB::update("UPDATE llm_provider_requests SET state='unknown' WHERE logical_request_id=?", [$call->authorization->logicalRequestId]);
        }
    }

    public function acceptReceiptLocked(VerifiedReceipt $receipt): void
    {
        $call = $this->lock($receipt->call);
        if (! $call->claimed || $call->outcome === 'not_sent') {
            throw new OperationDenied('receipt_without_send_claim');
        }
        if ($call->receiptHash !== null) {
            if ($call->receiptHash !== $receipt->hash) {
                throw new OperationDenied('immutable_receipt_conflict');
            }

            return;
        }
        $assessment = $receipt->assessment;
        $unknown = $assessment->outcome === ReceiptOutcome::Unknown;
        if (! $unknown && $assessment->resolvedModelVersion !== null) {
            self::assertReportedModelMatchesPinned(
                provider: $call->context->provider,
                pinnedModel: $call->context->model,
                reportedModel: $assessment->resolvedModelVersion,
            );
        }
        $usage = $assessment->usage;
        $amount = $unknown ? null : ($assessment->cost ?? ($usage === null || $usage->unknown
            ? $call->upperBound : $this->actualCost(call: $call, usage: $usage)));
        if ($amount !== null) {
            $this->finance->settleLocked($call, $amount, $receipt->hash);
        }
        $usageJson = $assessment->usage?->json();
        $usageSchemaVersion = ProviderUsage::schemaVersionForJson($usageJson);
        DB::update("UPDATE llm_provider_calls SET receipt_state='verified',receipt_key=receipt_upload_key,receipt_hash=decode(?,'hex'),receipt_schema_version=1,
            http_status=?,response_at=clock_timestamp(),outcome=?,charge_evidence=?,cost_actual=?,usage_status=?,usage=?::jsonb,usage_schema_version=?,
            resolved_model_version=?,finish_reason=? WHERE physical_call_id=?", [
            $receipt->hash, $receipt->status, $assessment->outcome->value, $assessment->policyEvidence, $amount,
            $unknown || ($assessment->usage->unknown ?? true) ? 'unknown' : 'known',
            $usageJson, $usageSchemaVersion, $assessment->resolvedModelVersion, $assessment->finishReason, $call->authorization->physicalCallId,
        ]);
        if ($call->requestState !== 'abandoned_unknown') {
            $state = match ($assessment->outcome) {
                ReceiptOutcome::Success => 'completed',
                ReceiptOutcome::NonbillableCacheMiss, ReceiptOutcome::NonbillableRetry, ReceiptOutcome::BilledError => 'failed_known',
                ReceiptOutcome::Unknown => 'unknown',
            };
            DB::update('UPDATE llm_provider_requests SET state=? WHERE logical_request_id=?', [$state, $call->authorization->logicalRequestId]);
        }
    }

    private function actualCost(ProviderCall $call, ProviderUsage $usage): string
    {
        $row = ProviderRow::one(
            sql: 'SELECT pricing_snapshot::text AS pricing_snapshot FROM llm_budget_reservations WHERE id=? AND operation_id=? AND period_id=?',
            bindings: [$call->authorization->reservationId, $call->authorization->physicalCallId, $call->periodId],
        ) ?? throw new OperationDenied('reservation_identity_mismatch');

        return PricingSnapshot::restore($row->string('pricing_snapshot'))->calculateActualCost($usage);
    }

    private static function assertReportedModelMatchesPinned(string $provider, string $pinnedModel, string $reportedModel): void
    {
        $stripModelsPrefix = static fn (string $model): string => str_starts_with($model, 'models/')
            ? substr($model, 7)
            : $model;

        $normalizedPinned = $stripModelsPrefix($pinnedModel);
        $normalizedReported = $stripModelsPrefix($reportedModel);

        if (LlmModel::isBannedModelKey($normalizedReported) || LlmModel::isBannedModelKey($reportedModel)) {
            throw new OperationDenied('reported_model_mismatch');
        }

        if (! in_array($provider, ['gemini', 'openai'], true)) {
            return;
        }

        if ($normalizedReported === $normalizedPinned) {
            return;
        }

        if ($provider === 'openai'
            && preg_match('/^'.preg_quote($normalizedPinned, '/').'-\d{4}-\d{2}-\d{2}$/D', $normalizedReported) === 1) {
            return;
        }

        throw new OperationDenied('reported_model_mismatch');
    }

    /** A command creates an audited durable replay intent, never releases the old obligation. */
    public function replay(ProviderCall $original, string $commandId, string $actor, string $reason): RequestIdentity
    {
        if (! Str::isUuid($commandId) || $actor === '' || $reason === '') {
            throw new \InvalidArgumentException('Explicit replay approval required.');
        }

        return DB::transaction(function () use ($original, $commandId, $actor, $reason): RequestIdentity {
            $call = $this->lock($original);
            $existing = ProviderRow::one('SELECT *,encode(recipe_hash,\'hex\') AS recipe_hex,encode(input_hash,\'hex\') AS input_hex FROM llm_provider_requests WHERE command_id=?', [$commandId]);
            if ($existing !== null) {
                if ($existing->string('replay_of') !== $call->authorization->logicalRequestId || $existing->string('replay_actor') !== $actor || $existing->string('replay_reason') !== $reason) {
                    throw new OperationDenied('replay_command_conflict');
                }

                return new RequestIdentity($existing->string('recipe_hex'), $existing->string('input_hex'), OperationPurpose::from($existing->string('purpose')), $existing->int('semantic_reask_ordinal'), $existing->string('replay_intent_id'));
            }
            $hasResolvedReceipt = $call->receiptHash !== null
                && $call->recordedAssessment?->outcome !== ReceiptOutcome::Unknown;
            if ($hasResolvedReceipt || ! in_array($call->requestState, ['unknown', 'abandoned_unknown'], true)) {
                throw new OperationDenied('replay_requires_unresolved_missing_receipt');
            }
            $old = ProviderRow::one('SELECT semantic_reask_ordinal,consumer_correlation_id,max_physical_attempts FROM llm_provider_requests WHERE logical_request_id=?', [$call->authorization->logicalRequestId])
                ?? throw new \LogicException('Missing replay source.');
            $identity = new RequestIdentity($call->recipeHash, $call->inputHash, $call->purpose, $old->int('semantic_reask_ordinal'), (string) Str::uuid());
            DB::insert("INSERT INTO llm_provider_requests(logical_request_id,logical_key,recipe_hash,input_hash,purpose,semantic_reask_ordinal,replay_intent_id,replay_of,
                command_id,replay_actor,replay_reason,state,request_epoch,consumer_correlation_id,context_json,context_schema_version,max_physical_attempts)
                VALUES (?,decode(?,'hex'),decode(?,'hex'),decode(?,'hex'),?,?,?,?,?,?,?,'prepared',1,?,?::jsonb,1,?)", [
                (string) Str::uuid(), $identity->logicalKey, $identity->recipeHash, $identity->inputHash, $identity->purpose->value, $identity->semanticReaskOrdinal,
                $identity->replayIntentId, $call->authorization->logicalRequestId, $commandId, $actor, $reason, $old->string('consumer_correlation_id'), $call->context->json, $old->int('max_physical_attempts'),
            ]);

            return $identity;
        });
    }

    /** Abandon retains the unknown reserve; conservative settlement explicitly charges its full bound. */
    public function abandon(ProviderCall $expected, string $actor, string $reason, bool $conservativelySettle = false): void
    {
        if ($actor === '' || $reason === '') {
            throw new \InvalidArgumentException('Audited financial action required.');
        }
        DB::transaction(function () use ($expected, $actor, $reason, $conservativelySettle): void {
            $call = $this->lock($expected);
            if (! in_array($call->requestState, ['unknown', 'abandoned_unknown'], true)) {
                throw new OperationDenied('only_unknown_can_be_abandoned');
            }
            if ($conservativelySettle) {
                $this->finance->settleLocked($call, $call->upperBound);
            }
            DB::update("UPDATE llm_provider_requests SET state='abandoned_unknown' WHERE logical_request_id=?", [$call->authorization->logicalRequestId]);
            DB::insert('INSERT INTO llm_financial_actions(id,account_id,currency,physical_call_id,action,actor,reason,details,details_schema_version)
                VALUES (?,?,?,?,?,?,?,?::jsonb,1)', [(string) Str::uuid(), $call->context->account, $call->currency, $call->authorization->physicalCallId,
                $conservativelySettle ? 'conservative_settlement' : 'abandon_unknown', $actor, $reason,
                CanonicalJson::encode(['original_period_id' => $call->periodId, 'upper_bound' => $call->upperBound])]);
        });
    }

    /**
     * Releases stale `reserved` budget holds left behind by `unknown` / `abandoned_unknown` calls
     * (e.g. Direct API timeouts where real spend is tracked via provider Costs API).
     * Records an immutable audit entry in `llm_financial_actions` and synchronizes
     * `llm_budget_periods.reserved` + `llm_accounts.ledger_reserved_micros`.
     *
     * @return array{matched: int, released: int, released_amount_usd: string, call_ids: list<string>}
     */
    public function releaseStaleUnknownReservations(
        int $olderThanHours,
        string $actor,
        string $reason,
        ?string $accountId = null,
        bool $dryRun = false,
    ): array {
        if ($olderThanHours < 1) {
            throw new \InvalidArgumentException('olderThanHours must be >= 1.');
        }
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Audited actor and reason are required.');
        }

        $query = DB::table('llm_budget_reservations as b')
            ->join('llm_provider_calls as c', 'c.reservation_id', '=', 'b.id')
            ->join('llm_provider_requests as r', 'r.logical_request_id', '=', 'c.logical_request_id')
            ->join('llm_budget_periods as p', 'p.id', '=', 'b.period_id')
            ->where('b.state', 'reserved')
            ->whereIn('r.state', ['unknown', 'abandoned_unknown'])
            ->whereRaw("coalesce(c.sent_at, c.send_claimed_at, c.created_at) < clock_timestamp() - (? || ' hours')::interval", [(string) $olderThanHours])
            ->select([
                'b.id as reservation_id',
                'b.period_id',
                'b.upper_bound',
                'p.account_id',
                'p.currency',
                'c.physical_call_id',
                'c.logical_request_id',
            ]);

        if ($accountId !== null && trim($accountId) !== '') {
            $query->where('p.account_id', trim($accountId));
        }

        $rows = $query->orderBy('b.id')->get();
        $totalAmount = '0.00000000';
        $callIds = [];
        foreach ($rows as $row) {
            $boundStr = is_scalar($row->upper_bound ?? null) ? (string) $row->upper_bound : '0';
            $callIdStr = is_scalar($row->physical_call_id ?? null) ? (string) $row->physical_call_id : '';
            $totalAmount = bcadd($totalAmount, FinancialAmount::normalize($boundStr), 8);
            $callIds[] = $callIdStr;
        }

        if ($dryRun || $rows->isEmpty()) {
            return [
                'matched' => $rows->count(),
                'released' => 0,
                'released_amount_usd' => $totalAmount,
                'call_ids' => $callIds,
            ];
        }

        $released = 0;
        $releasedAmount = '0.00000000';
        $touchedAccounts = [];

        DB::transaction(function () use ($rows, $actor, $reason, &$released, &$releasedAmount, &$touchedAccounts): void {
            foreach ($rows as $row) {
                $reservationId = is_scalar($row->reservation_id ?? null) ? (string) $row->reservation_id : '';
                $locked = DB::selectOne(
                    'SELECT id, state, upper_bound, period_id FROM llm_budget_reservations WHERE id = ? FOR UPDATE',
                    [$reservationId],
                );
                if (! is_object($locked) || ! is_scalar($locked->state ?? null) || (string) $locked->state !== 'reserved') {
                    continue;
                }

                $rawBound = is_scalar($locked->upper_bound ?? null) ? (string) $locked->upper_bound : '0';
                $lockedPeriodId = is_scalar($locked->period_id ?? null) ? (string) $locked->period_id : '';
                $rowAccountId = is_scalar($row->account_id ?? null) ? (string) $row->account_id : '';
                $rowCurrency = is_scalar($row->currency ?? null) ? (string) $row->currency : 'USD';
                $rowCallId = is_scalar($row->physical_call_id ?? null) ? (string) $row->physical_call_id : '';
                $rowLogicalId = is_scalar($row->logical_request_id ?? null) ? (string) $row->logical_request_id : '';
                $rowPeriodId = is_scalar($row->period_id ?? null) ? (string) $row->period_id : $lockedPeriodId;

                $bound = FinancialAmount::normalize($rawBound);
                DB::update(
                    "UPDATE llm_budget_reservations SET state = 'settled', settled_amount = 0 WHERE id = ?",
                    [$reservationId],
                );
                DB::update(
                    'UPDATE llm_budget_periods SET reserved = GREATEST(0, reserved - ?) WHERE id = ?',
                    [$bound, $lockedPeriodId],
                );
                DB::update(
                    "UPDATE llm_provider_requests SET state = 'abandoned_unknown' WHERE logical_request_id = ? AND state = 'unknown'",
                    [$rowLogicalId],
                );
                DB::insert(
                    'INSERT INTO llm_financial_actions(id,account_id,currency,physical_call_id,action,actor,reason,details,details_schema_version)
                     VALUES (?,?,?,?,?,?,?,?::jsonb,1)',
                    [
                        (string) Str::uuid(),
                        $rowAccountId,
                        $rowCurrency,
                        $rowCallId,
                        'release_stale_unknown_reserve',
                        $actor,
                        $reason,
                        CanonicalJson::encode([
                            'reservation_id' => $reservationId,
                            'period_id' => $rowPeriodId,
                            'released_upper_bound' => $bound,
                        ]),
                    ],
                );

                $released++;
                $releasedAmount = bcadd($releasedAmount, $bound, 8);
                $touchedAccounts[$rowAccountId] = true;
            }

            foreach (array_keys($touchedAccounts) as $budgetAccountId) {
                $rawOpen = DB::table('llm_budget_reservations as b')
                    ->join('llm_budget_periods as p', 'p.id', '=', 'b.period_id')
                    ->where('p.account_id', $budgetAccountId)
                    ->where('b.state', 'reserved')
                    ->selectRaw('COALESCE(CEIL(SUM(b.upper_bound) * 1000000), 0)::bigint AS total')
                    ->value('total');
                $openReservedMicros = is_numeric($rawOpen) ? (int) $rawOpen : 0;

                DB::table('llm_accounts')
                    ->where('budget_account_id', $budgetAccountId)
                    ->update([
                        'ledger_reserved_micros' => max(0, $openReservedMicros),
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }
        });

        return [
            'matched' => $rows->count(),
            'released' => $released,
            'released_amount_usd' => $releasedAmount,
            'call_ids' => $callIds,
        ];
    }
}
