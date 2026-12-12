<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Support\Facades\DB;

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
            ->orderByRaw("CASE WHEN billing_mode = 'metered_api' THEN 0 ELSE 1 END")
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

    public function hasColumnMapperPolicy(string $docType): bool
    {
        return DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::ColumnMapper->value)
            ->whereIn('scope_key', [$docType, 'any'])
            ->where('is_active', true)
            ->exists();
    }

    public function hasActiveScreeningPolicy(): bool
    {
        return DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::Screening->value)
            ->where('is_active', true)
            ->exists();
    }
}
