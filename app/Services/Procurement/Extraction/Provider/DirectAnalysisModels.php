<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use App\Services\Procurement\Extraction\Orchestration\CatalogProfileBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DirectAnalysisModels
{
    /** @return Builder<ExecutionTarget> */
    private static function query(): Builder
    {
        return ExecutionTarget::query()->with(['model', 'account.provider'])->selectable()
            ->whereHas('model', fn (Builder $query) => $query->whereNull('eol_date')->orWhereDate('eol_date', '>', today()))
            ->whereHas('account', fn (Builder $query) => $query->where('execution_via', 'direct_api'))
            ->whereHas('account.provider', fn (Builder $query) => $query->whereIn('driver', ['openai', 'gemini']));
    }

    /** @return array<string,string> */
    public static function options(): array
    {
        return self::query()->orderBy('priority')->orderBy('id')->get()->mapWithKeys(
            fn (ExecutionTarget $target) => ['direct:'.$target->id => ($target->model->display_name ?? $target->remote_model_id).' · '.($target->account->label ?? $target->account_id)]
        )->all();
    }

    public static function resolve(string $reference): PinnedLlmContext
    {
        $id = Str::after($reference, 'direct:');
        $target = Str::isUuid($id) ? self::query()->find($id) : null;
        if ($target?->account === null || $target->model === null) {
            throw new InvalidArgumentException('Модель или её аккаунт сейчас недоступны.');
        }
        CatalogProfileBuilder::assertAllowedForNewWork($target->model->model_key);
        $account = $target->account;
        $version = $account->provider->connection_config->get('api_version');
        $context = new PinnedLlmContext(
            provider: $account->provider->driver, account: $account->budget_account_id,
            apiVersion: is_string($version) && $version !== '' ? $version : 'v1', model: $target->model->model_key,
            routePolicyVersion: 'manual/1', options: ['max_output_tokens' => min(16384, $target->model->max_output_tokens)],
            thinking: CatalogProfileBuilder::thinkingForVendor($account->provider->driver, $target->model->default_effort), catalogAccountId: $account->id,
        );

        return app(AnalysisProviderConnections::class)->for($context)->context;
    }
}
