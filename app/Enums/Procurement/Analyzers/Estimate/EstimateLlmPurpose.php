<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\Estimate;

use ControLlm\Contracts\Prompts\LlmPurpose;

/**
 * Собственные назначения вызова анализатора сметы — принадлежат
 * `AiDocumentType::Estimate`, ядро о них не знает.
 */
enum EstimateLlmPurpose: string implements LlmPurpose
{
    case Discovery = 'discovery';
    case ExtractPassport = 'extract_passport';
    case ExtractRows = 'extract_rows';
    case ExtractTotals = 'extract_totals';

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
            self::Discovery => 'Поиск структуры',
            self::ExtractPassport => 'Паспорт документа',
            self::ExtractRows => 'Извлечение позиций',
            self::ExtractTotals => 'Извлечение итогов',
        };
    }
}
