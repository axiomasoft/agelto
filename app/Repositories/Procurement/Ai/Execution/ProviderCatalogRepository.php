<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ExecutionVia;
use App\Enums\Llm\TransportKind;
use Carbon\CarbonImmutable;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class ProviderCatalogRepository
{
    public function sync(string $provider, string $origin): void
    {
        Provider::query()->updateOrCreate(
            ['code' => $provider],
            [
                'driver' => $provider,
                'transport_kind' => $provider === BuiltinProvider::AgentHub->value ? TransportKind::AgentHubGateway->value : TransportKind::DirectApi->value,
                'base_url' => $origin,
                'is_active' => true,
            ],
        );
    }

    /**
     * Возвращает: LlmAccount если настроен и доступен (с учётом target-ограничений при их наличии),
     * null если ни одного direct_api аккаунта ещё не заведено, или false если аккаунты/их цели
     * заведены, но все отключены/на cooldown/не допускают запрашиваемую модель.
     */
    public function resolveDirectAccount(Provider $provider, ?int $modelId = null): LlmAccount|null|false
    {
        $hasAccounts = LlmAccount::query()
            ->where('provider_id', $provider->id)
            ->where('execution_via', ExecutionVia::DirectApi->value)
            ->exists();

        if (! $hasAccounts) {
            return null;
        }

        $selectableAccounts = LlmAccount::query()
            ->selectable()
            ->where('provider_id', $provider->id)
            ->where('execution_via', ExecutionVia::DirectApi->value)
            ->orderBy('label')
            ->get();

        foreach ($selectableAccounts as $candidate) {
            if (! ExecutionTarget::query()->where('account_id', $candidate->id)->exists()) {
                return $candidate;
            }

            $targetQuery = ExecutionTarget::query()
                ->selectable()
                ->where('account_id', $candidate->id)
                ->whereHas('model', static function ($query): void {
                    $query->whereNull('eol_date')
                        ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
                });

            if ($modelId !== null) {
                $targetQuery->where('model_id', $modelId);
            }

            if ($targetQuery->exists()) {
                return $candidate;
            }
        }

        return false;
    }

    /**
     * Возвращает: LlmModel, null если в каталоге нет активных моделей провайдера, или false если
     * у аккаунта явно настроены цели (targets), но все они отключены, на cooldown или EOL.
     */
    public function resolveModelForProvider(string $providerCode, ?LlmAccount $account): LlmModel|null|false
    {
        if ($account !== null && ExecutionTarget::query()->where('account_id', $account->id)->exists()) {
            $target = ExecutionTarget::query()
                ->with('model')
                ->selectable()
                ->where('account_id', $account->id)
                ->whereHas('model', static function ($query): void {
                    $query->whereNull('eol_date')
                        ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
                })
                ->orderBy('priority')
                ->first();

            return $target?->model instanceof LlmModel ? $target->model : false;
        }

        return LlmModel::query()
            ->where('is_active', true)
            ->where('vendor', $providerCode)
            ->where(static function ($query): void {
                $query->whereNull('eol_date')
                    ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    public function model(string $modelKey): ?LlmModel
    {
        return LlmModel::query()->where('model_key', $modelKey)->first();
    }

    public function namedAccount(string $selected): ?LlmAccount
    {
        return LlmAccount::query()
            ->with('provider')
            ->where('execution_via', ExecutionVia::DirectApi->value)
            ->where(static function ($query) use ($selected): void {
                $query->where('label', $selected)->orWhere('budget_account_id', $selected);
            })
            ->first();
    }

    public function selectableAccount(string $id): ?LlmAccount
    {
        return LlmAccount::query()
            ->selectable()
            ->with('provider')
            ->whereKey($id)
            ->first();
    }

    public function provider(string $selected): ?Provider
    {
        return Provider::query()->where('code', $selected)->first();
    }

    public function activeModel(string $selected): ?LlmModel
    {
        return LlmModel::query()
            ->where('model_key', $selected)
            ->where('is_active', true)
            ->first();
    }

    public function activeProvider(string $code): ?Provider
    {
        return Provider::query()->where('code', $code)->where('is_active', true)->first();
    }

    /** @return Builder<ExecutionTarget> */
    private function directTargets(): Builder
    {
        return ExecutionTarget::query()->with(['model', 'account.provider'])->selectable()
            ->whereHas('model', fn (Builder $query) => $query->whereNull('eol_date')->orWhereDate('eol_date', '>', today()))
            ->whereHas('account', fn (Builder $query) => $query->where('execution_via', ExecutionVia::DirectApi->value))
            ->whereHas('account.provider', fn (Builder $query) => $query->whereIn('driver', [BuiltinProvider::OpenAi->value, BuiltinProvider::Gemini->value]));
    }

    /** @return Collection<int,ExecutionTarget> */
    public function orderedDirectTargets(): Collection
    {
        return $this->directTargets()->orderBy('priority')->orderBy('id')->get();
    }

    public function directTarget(string $id): ?ExecutionTarget
    {
        return $this->directTargets()->find($id);
    }

    public function lockAgentHub(?string $connection): ?Provider
    {
        $providerQuery = Provider::on($connection)->where('code', BuiltinProvider::AgentHub->value);
        $providerQuery->getQuery()->lockForUpdate();

        return $providerQuery->first();
    }

    public function saveProvider(Provider $provider): void
    {
        $provider->save();
    }

    public function pricing(?string $connection, string $modelKey): ?LlmModel
    {
        return LlmModel::on($connection)
            ->where('model_key', $modelKey)
            ->first(['pricing']);
    }

    public function accountForRequest(PinnedLlmContext $context): ?LlmAccount
    {
        if ($context->catalogAccountId !== null && $context->catalogAccountId !== '') {
            $exact = LlmAccount::query()->with('provider')->find($context->catalogAccountId);
            if ($exact !== null) {
                return $exact;
            }
        }

        $remoteAccountId = $context->options['remote_account_id'] ?? null;
        if (is_string($remoteAccountId) && $remoteAccountId !== '') {
            $byRemote = LlmAccount::query()->with('provider')->where('remote_account_id', $remoteAccountId)->first();
            if ($byRemote !== null) {
                return $byRemote;
            }
        }

        return LlmAccount::query()->with('provider')->where('budget_account_id', $context->account)->orderBy('id')->first();
    }

    public function lockRegistration(Connection $db, string $lockKey): void
    {
        $db->selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lockKey]);
    }

    public function unlockRegistration(Connection $db, string $lockKey): void
    {
        $db->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey]);
    }
}
