<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\TechSpec;

use ControLlm\Contracts\Prompts\LlmPurpose;

enum TechSpecLlmPurpose: string implements LlmPurpose
{
    case ExtractTechSpecSummary = 'extract_tech_spec_summary';

    public function defaultTemperature(): float
    {
        return 0.0;
    }

    public function label(): string
    {
        return match ($this) {
            self::ExtractTechSpecSummary => 'Извлечение резюме технического задания',
        };
    }
}
