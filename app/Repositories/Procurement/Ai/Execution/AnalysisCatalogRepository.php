<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Llm\BillingMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\LlmAccountStatus;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AnalysisCatalogRepository
{
    public function pinnedAccount(PinnedLlmContext $context): ?LlmAccount
    {
        return LlmAccount::query()
            ->with('provider')
            ->whereKey($context->catalogAccountId)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider)->where('is_active', true);
            })
            ->first();
    }

    public function preferredAccount(PinnedLlmContext $context): ?LlmAccount
    {
        return LlmAccount::query()
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider)->where('is_active', true);
            })
            ->orderByRaw("CASE WHEN billing_mode = '".BillingMode::MeteredApi->value."' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
    }

    public function activeModel(PinnedLlmContext $context): ?LlmModel
    {
        return LlmModel::query()
            ->where('model_key', $context->model)
            ->where('is_active', true)
            ->first();
    }

    public function executionTarget(LlmAccount $account, LlmModel $model): ?ExecutionTarget
    {
        return ExecutionTarget::query()
            ->where('account_id', $account->id)
            ->where('model_id', $model->id)
            ->first();
    }

    public function requestWire(string $physicalCallId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT q.sealed_wire_json::text AS wire_json
             FROM llm_provider_calls c
             JOIN llm_provider_requests q ON q.logical_request_id = c.logical_request_id
             WHERE c.physical_call_id = ?',
            [$physicalCallId],
        );
    }

    /**
     * Resolves catalog account without filtering out inactive providers so pre-send checks
     * can separate missing fixtures from disabled/unavailable catalog accounts.
     */
    public function catalogAccount(PinnedLlmContext $context): ?LlmAccount
    {
        if ($context->catalogAccountId !== null) {
            if (! Str::isUuid($context->catalogAccountId)) {
                return null;
            }

            /** @var LlmAccount|null $pinned */
            $pinned = LlmAccount::query()
                ->with('provider')
                ->whereKey($context->catalogAccountId)
                ->whereHas('provider', static function ($query) use ($context): void {
                    $query->where('driver', $context->provider);
                })
                ->first();
            if ($pinned === null || $pinned->budget_account_id !== $context->account) {
                return null;
            }

            return $pinned;
        }

        return LlmAccount::query()
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider);
            })
            ->orderByRaw("CASE WHEN billing_mode = '".BillingMode::MeteredApi->value."' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
    }

    public function isBillingGroupHeld(LlmAccount $account): bool
    {
        if ($account->billing_group_id === null || $account->billing_group_id === '') {
            return false;
        }
        if (! (new SafeLlmSettings)->budget()['gemini_prepay_auto_pause_on_402']) {
            return false;
        }

        $query = LlmAccount::query()
            ->where('billing_group_id', $account->billing_group_id)
            ->where('status', LlmAccountStatus::BalanceExhausted->value);
        $query->getQuery()
            ->whereIn('status_reason', [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'])
            ->whereRaw("COALESCE(billing_sync_config->'holds'->'balance_hold'->>'scope', '') <> 'single_account'");

        return $query->getQuery()->exists();
    }

    public function model(PinnedLlmContext $context): ?LlmModel
    {
        return LlmModel::query()->where('model_key', $context->model)->first();
    }

    public function account(PinnedLlmContext $context): ?LlmAccount
    {
        if ($context->catalogAccountId !== null && $context->catalogAccountId !== '') {
            $exact = LlmAccount::query()->with('provider')->find($context->catalogAccountId);
            if ($exact !== null) {
                return $exact;
            }
        }

        return LlmAccount::query()
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider);
            })
            ->orderBy('id')
            ->first();
    }

    public function hasColumnMapperPolicy(string $docType, ?ComplexityTier $tier = null): bool
    {
        $query = DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::ColumnMapper->value)
            ->whereIn('scope_key', array_values(array_unique([$docType, 'any'])))
            ->where('is_active', true);

        if ($tier !== null) {
            $query->whereIn('complexity_tier', array_values(array_unique([$tier->value, 'any'])));
        }

        return $query->exists();
    }

    public function hasActiveScreeningPolicy(): bool
    {
        return DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::Screening->value)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @return list<LlmRoutingPolicy>
     */
    public function screeningAlternatives(
        string $docType,
        string $excludeModelKey,
    ): array {
        $query = LlmRoutingPolicy::query()
            ->with(['model', 'pinnedAccount'])
            ->where('is_active', true)
            ->where('purpose', TaskPurpose::Screening->value)
            ->whereIn('scope_key', array_values(array_unique([$docType, 'any'])))
            ->whereHas('model', static function (Builder $modelQuery) use ($excludeModelKey): void {
                $modelQuery->where('is_active', true)
                    ->where('model_key', '<>', $excludeModelKey);
            });

        /** @var list<LlmRoutingPolicy> $items */
        $items = $query->orderBy('priority')->orderBy('id')->get()->all();

        return $items;
    }

    public function hasActivePolicy(): bool
    {
        return DB::table('llm_routing_policies')->where('is_active', true)->exists();
    }
}
