<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\TechSpec;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use ControLlm\Contracts\Prompts\PromptStep;

enum TechSpecPromptStep: string implements PromptStep
{
    case ExtractionSummary = 'extraction:tech_spec_summary';
    case ExtractionProposalV2 = 'extraction:tech_spec_proposal_v2';

    public function compositionChain(): array
    {
        return [CorePromptStep::Global, $this];
    }

    public function documentTypeScope(): AiDocumentType
    {
        return AiDocumentType::TechSpec;
    }

    public function label(): string
    {
        return match ($this) {
            self::ExtractionSummary => 'Резюме технического задания',
            self::ExtractionProposalV2 => 'Извлечение требований технического задания (v2)',
        };
    }
}
