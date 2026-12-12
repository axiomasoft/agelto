<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use App\Services\Procurement\Extraction\Orchestration\CatalogProfileBuilder;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DirectAnalysisModels
{
    /** @return array<string,string> */
    public static function options(): array
    {
        return app(ProviderCatalogRepository::class)->orderedDirectTargets()->mapWithKeys(
            fn (ExecutionTarget $target) => ['direct:'.$target->id => ($target->model->display_name ?? $target->remote_model_id).' · '.($target->account->label ?? $target->account_id)]
        )->all();
    }

    public static function resolve(string $reference): PinnedLlmContext
    {
        $id = Str::after($reference, 'direct:');
        $target = Str::isUuid($id) ? app(ProviderCatalogRepository::class)->directTarget($id) : null;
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
