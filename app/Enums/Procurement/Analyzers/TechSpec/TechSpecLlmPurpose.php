<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\TechSpec;

use ControLlm\Contracts\Prompts\LlmPurpose;

enum TechSpecLlmPurpose: string implements LlmPurpose
{
    case ExtractTechSpecSummary = 'extract_tech_spec_summary';
    case ExtractTechSpecProposal = 'extract_tech_spec_proposal';

    public function defaultTemperature(): float
    {
        return 0.0;
    }

    public function label(): string
    {
        return match ($this) {
            self::ExtractTechSpecSummary => 'Извлечение резюме технического задания',
            self::ExtractTechSpecProposal => 'Извлечение требований технического задания',
        };
    }
}
