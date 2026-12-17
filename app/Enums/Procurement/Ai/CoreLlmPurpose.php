<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Кросс-документные назначения вызова — не принадлежат ни одному типу
 * документа. Назначения извлечения объявляет анализатор типа
 * (`App\Enums\Procurement\Analyzers\<Type>\*LlmPurpose`).
 */
use ControLlm\Contracts\Prompts\LlmPurpose;

enum CoreLlmPurpose: string implements LlmPurpose
{
    case Screening = 'screening';
    case Eval = 'eval';
    case Shadow = 'shadow';
    case PromptCritic = 'prompt_critic';

    /**
     * Температура вызова по умолчанию (0.0 для детерминированного структурированного вывода).
     */
    public function defaultTemperature(): float
    {
        return 0.0;
    }

    public function label(): string
    {
        return match ($this) {
            self::Screening => 'Скрининг документа',
            self::Eval => 'Проверка качества',
            self::Shadow => 'Теневая проверка',
            self::PromptCritic => 'Проверка инструкций',
        };
    }
}
