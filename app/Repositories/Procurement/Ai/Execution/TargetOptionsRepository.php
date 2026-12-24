<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Llm\BillingMode;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class TargetOptionsRepository
{
    public function hasActiveModel(string $value): bool
    {
        return LlmModel::query()
            ->where('model_key', $value)
            ->where('is_active', true)
            ->exists();
    }

    /** @return Collection<int,LlmModel> */
    public function activeModels(): Collection
    {
        return LlmModel::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('model_key')
            ->get(['model_key', 'display_name']);
    }

    public function topUpAccount(string $value): ?LlmAccount
    {
        return LlmAccount::query()
            ->where('billing_mode', '!=', BillingMode::SubscriptionQuota->value)
            ->whereKey($value)
            ->first(['id', 'label', 'execution_via']);
    }

    /** @return Collection<int,LlmAccount> */
    public function topUpAccounts(?string $pattern, int $limit): Collection
    {
        $query = LlmAccount::query()->where('billing_mode', '!=', BillingMode::SubscriptionQuota->value);

        if ($pattern !== null) {
            $query->where(static function (Builder $builder) use ($pattern): void {
                $builder->where('label', 'ilike', $pattern)
                    ->orWhere('execution_via', 'ilike', $pattern);
            });
        }

        return $query->orderBy('label')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'label', 'execution_via']);
    }

    public function remoteTarget(string $id): ?ExecutionTarget
    {
        return ExecutionTarget::query()->with(['account', 'model'])->remoteSelectable()->find($id);
    }

    public function targetForEfforts(string $targetId): ?ExecutionTarget
    {
        return ExecutionTarget::query()->with('model')->remoteSelectable()->find($targetId);
    }

    /** @return Collection<int,ExecutionTarget> */
    public function remoteTargets(?string $pattern, int $limit): Collection
    {
        $query = ExecutionTarget::query()->with(['account', 'model'])->remoteSelectable();

        if ($pattern !== null) {
            $query->where(static function (Builder $builder) use ($pattern): void {
                $builder->where('remote_model_id', 'ilike', $pattern)
                    ->orWhereHas('model', static function (Builder $modelQuery) use ($pattern): void {
                        $modelQuery->where('display_name', 'ilike', $pattern)
                            ->orWhere('model_key', 'ilike', $pattern);
                    })
                    ->orWhereHas('account', static function (Builder $accountQuery) use ($pattern): void {
                        $accountQuery->where('label', 'ilike', $pattern)
                            ->orWhere('remote_connection_id', 'ilike', $pattern);
                    });
            });
        }

        return $query->orderBy('priority')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** @return Collection<int,LlmAccount> */
    public function remoteAccounts(?string $pattern, int $limit): Collection
    {
        $query = LlmAccount::query()
            ->remoteSelectable()
            ->whereHas('executionTargets', static function (Builder $targetQuery): void {
                /** @var Builder<ExecutionTarget> $targetQuery */
                $targetQuery->remoteSelectable();
            });

        if ($pattern !== null) {
            $query->where(static function (Builder $builder) use ($pattern): void {
                $builder->where('label', 'ilike', $pattern)
                    ->orWhere('remote_provider', 'ilike', $pattern)
                    ->orWhere('remote_connection_id', 'ilike', $pattern);
            });
        }

        return $query->orderBy('label')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'label', 'remote_provider', 'remote_connection_id']);
    }

    public function remoteAccount(string $accountId, string $connection): ?LlmAccount
    {
        return LlmAccount::query()
            ->remoteSelectable()
            ->whereKey($accountId)
            ->where('remote_connection_id', $connection)
            ->whereHas('executionTargets', static function (Builder $targetQuery): void {
                /** @var Builder<ExecutionTarget> $targetQuery */
                $targetQuery->remoteSelectable();
            })
            ->first(['id', 'label', 'remote_provider', 'remote_connection_id']);
    }

    /** @param array{string,string}|null $parsed
     * @return Builder<ExecutionTarget>|null */
    private function scopedTargetsQuery(?array $parsed): ?Builder
    {
        if ($parsed === null) {
            return null;
        }

        [$connection, $accountId] = $parsed;

        return ExecutionTarget::query()
            ->with(['account', 'model'])
            ->remoteSelectable()
            ->where('account_id', $accountId)
            ->whereHas('account', static function (Builder $accountQuery) use ($connection): void {
                /** @var Builder<LlmAccount> $accountQuery */
                $accountQuery->remoteSelectable()
                    ->where('remote_connection_id', $connection);
            });
    }

    /** @param array{string,string}|null $selection */
    public function hasTarget(?array $selection, string $id): bool
    {
        return $this->scopedTargetsQuery($selection)?->whereKey($id)->exists() === true;
    }

    /** @param array{string,string}|null $selection */
    public function scopedTarget(?array $selection, string $id): ?ExecutionTarget
    {
        return $this->scopedTargetsQuery($selection)?->whereKey($id)->first();
    }

    /** @param array{string,string} $selection
     * @return Collection<int,ExecutionTarget> */
    public function forAccount(array $selection, ?string $pattern, int $limit): Collection
    {
        $query = $this->scopedTargetsQuery($selection) ?? throw new \LogicException;
        if ($pattern !== null) {
            $query->where(static function (Builder $builder) use ($pattern): void {
                $builder->where('remote_model_id', 'ilike', $pattern)
                    ->orWhereHas('model', static function (Builder $mq) use ($pattern): void {
                        $mq->where('display_name', 'ilike', $pattern)
                            ->orWhere('model_key', 'ilike', $pattern);
                    });
            });
        }

        return $query->orderBy('priority')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
