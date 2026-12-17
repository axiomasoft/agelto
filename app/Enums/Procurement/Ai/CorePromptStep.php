<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Кросс-документные шаги композиции — не принадлежат ни одному типу
 * документа, `documentTypeScope` всегда `DocumentTypeScope::Any`. Шаги извлечения объявляет
 * анализатор типа (`App\Enums\Procurement\Analyzers\<Type>\*PromptStep`).
 */
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;

enum CorePromptStep: string implements PromptStep
{
    case Global = 'global';
    case ScreeningGlobal = 'screening:global';
    case ScreeningClassify = 'screening:classify';
    case PromptCritic = 'prompt:critic';

    public function compositionChain(): array
    {
        return match ($this) {
            self::Global => [self::Global],
            self::ScreeningGlobal => [self::Global, self::ScreeningGlobal],
            self::ScreeningClassify => [self::Global, self::ScreeningGlobal, self::ScreeningClassify],
            self::PromptCritic => [self::Global, self::PromptCritic],
        };
    }

    public function documentTypeScope(): DocumentScope
    {
        return DocumentTypeScope::Any;
    }

    public function label(): string
    {
        return match ($this) {
            self::Global => 'Общие правила',
            self::ScreeningGlobal => 'Общие правила скрининга',
            self::ScreeningClassify => 'Определение типа документа',
            self::PromptCritic => 'Проверка инструкций',
        };
    }
}
