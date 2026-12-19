<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Container\Container;

final class AnalysisRoutingLookup
{
    public static function resolver(?SmartTargetResolver $explicit): ?SmartTargetResolver
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $container = Container::getInstance();

        return $container->bound(SmartTargetResolver::class)
            ? $container->make(SmartTargetResolver::class)
            : null;
    }

    public static function account(AnalysisCatalogRepository $catalog, PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        return $catalog->account($context);
    }
}
