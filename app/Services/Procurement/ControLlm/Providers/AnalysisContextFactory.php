<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Providers;

use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;

/** Preserve the host driver's snapshot when composing an analysis request. */
final class AnalysisContextFactory
{
    public static function fromTarget(ResolvedExecutionTarget $target): PinnedLlmContext
    {
        return SmartTargetResolver::toPinnedContext($target, drivers: app(ProviderDriverRegistry::class));
    }

    /** @param array<string, bool|int|string|null> $options */
    public static function withOptions(PinnedLlmContext $context, array $options): PinnedLlmContext
    {
        return new PinnedLlmContext(
            provider: $context->provider,
            account: $context->account,
            apiVersion: $context->apiVersion,
            model: $context->model,
            routePolicyVersion: $context->routePolicyVersion,
            options: [...$context->options, ...$options],
            thinking: $context->thinking,
            catalogAccountId: $context->catalogAccountId,
            billingMode: $context->billingMode,
            billingTier: $context->billingTier,
        );
    }
}
