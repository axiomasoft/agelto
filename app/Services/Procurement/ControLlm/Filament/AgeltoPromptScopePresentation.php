<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Filament;

use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Filament\Contracts\PromptScopePresentation;

/**
 * Localized Russian presentation adapter for Agelto document scopes and prompt steps in ControLlm Filament UI.
 */
final readonly class AgeltoPromptScopePresentation implements PromptScopePresentation
{
    private const array SCOPE_LABELS = [
        'any' => 'Любой тип документа',
        'estimate' => 'Смета',
        'tech_spec' => 'Техническое задание',
        'contract_draft' => 'Проект договора',
        'protocol' => 'Протокол',
        'unknown' => 'Не определён',
    ];

    private const array STEP_LABELS = [
        'global' => 'Общие правила',
        'screening:global' => 'Общие правила скрининга',
        'screening:classify' => 'Определение типа документа',
        'prompt:critic' => 'Проверка инструкций',
        'extraction:global' => 'Общие правила извлечения',
        'extraction:discovery' => 'Поиск структуры сметы',
        'extraction:rows' => 'Позиции сметы',
        'tech_spec:summary' => 'Резюме технического задания',
    ];

    public function __construct(
        private PromptScopeRegistry $registry,
    ) {}

    public function documentTypeLabel(DocumentScope $scope): string
    {
        return self::SCOPE_LABELS[$scope->key()] ?? $scope->key();
    }

    public function promptStepLabel(PromptStep $step): string
    {
        return self::STEP_LABELS[$step->value] ?? $step->value;
    }

    /** @return array<string, string> */
    public function scopeOptions(): array
    {
        $options = [];
        foreach ($this->registry->scopes() as $scope) {
            $options[$scope->key()] = $this->documentTypeLabel($scope);
        }

        if ($options === []) {
            foreach (self::SCOPE_LABELS as $key => $label) {
                $options[$key] = $label;
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    public function stepOptionsFor(DocumentScope $scope): array
    {
        $steps = array_map(
            static fn (CorePromptStep $step): string => $step->value,
            CorePromptStep::cases(),
        );

        if ($scope->key() === AiDocumentType::Estimate->value) {
            $steps = [
                ...$steps,
                ...array_map(static fn (EstimatePromptStep $step): string => $step->value, EstimatePromptStep::cases()),
            ];
        } elseif ($scope->key() === AiDocumentType::TechSpec->value) {
            $steps = [
                ...$steps,
                ...array_map(static fn (TechSpecPromptStep $step): string => $step->value, TechSpecPromptStep::cases()),
            ];
        }

        $options = [];
        foreach ($steps as $value) {
            $options[$value] = self::STEP_LABELS[$value] ?? $value;
        }

        return $options;
    }
}
