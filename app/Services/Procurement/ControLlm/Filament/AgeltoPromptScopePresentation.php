<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Filament;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Filament\Support\LlmPresentation;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Filament\Contracts\PromptScopePresentation;

/**
 * Localized Russian presentation adapter for Agelto document scopes and prompt steps in ControLlm Filament UI.
 */
final readonly class AgeltoPromptScopePresentation implements PromptScopePresentation
{
    public function __construct(
        private PromptScopeRegistry $registry,
    ) {}

    public function documentTypeLabel(DocumentScope $scope): string
    {
        $key = $scope->key();
        $type = AiDocumentType::tryFrom($key) ?? DocumentTypeScope::tryFrom($key);

        return $type === null ? $key : LlmPresentation::documentType($type);
    }

    public function promptStepLabel(PromptStep $step): string
    {
        return LlmPresentation::promptStep($step);
    }

    /** @return array<string, string> */
    public function scopeOptions(): array
    {
        $options = [];
        foreach ($this->registry->scopes() as $scope) {
            $options[$scope->key()] = $this->documentTypeLabel($scope);
        }

        return $options !== [] ? $options : [
            DocumentTypeScope::Any->value => LlmPresentation::documentType(DocumentTypeScope::Any),
            ...LlmPresentation::documentTypeOptions(),
        ];
    }

    /** @return array<string, string> */
    public function stepOptionsFor(DocumentScope $scope): array
    {
        $steps = match ($scope->key()) {
            AiDocumentType::Estimate->value => EstimatePromptStep::cases(),
            AiDocumentType::TechSpec->value => TechSpecPromptStep::cases(),
            AiDocumentType::ContractDraft->value => ContractDraftPromptStep::cases(),
            default => [],
        };

        return LlmPresentation::promptStepOptions([...CorePromptStep::cases(), ...$steps]);
    }
}
