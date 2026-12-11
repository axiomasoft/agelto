<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Filament;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use ControLlm\Filament\Contracts\ResourceActionExtension;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Actions\Action;

/**
 * Contributes Agelto's Golden Eval Gate action to ControLlm Prompt and LlmRoutingPolicy Filament tables.
 */
final readonly class GoldenEvalGateFilamentExtension implements ResourceActionExtension
{
    /** @return list<Action> */
    public function headerActionsFor(string $resourceClass): array
    {
        return [];
    }

    /** @return list<Action> */
    public function recordActionsFor(string $resourceClass): array
    {
        return match ($resourceClass) {
            PromptResource::class,
            LlmRoutingPolicyResource::class => [GoldenEvalGateAction::make()],
            default => [],
        };
    }

    /** @return list<Action> */
    public function tableActionsFor(string $resourceClass): array
    {
        return [];
    }
}
