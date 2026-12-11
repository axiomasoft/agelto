<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\TechSpec;

use App\Enums\Llm\CorePromptStep;
use App\Enums\Llm\PromptStep;
use App\Enums\Procurement\Ai\AiDocumentType;

enum TechSpecPromptStep: string implements PromptStep
{
    case ExtractionSummary = 'extraction:tech_spec_summary';

    public function compositionChain(): array
    {
        return [CorePromptStep::Global, $this];
    }

    public function documentTypeScope(): AiDocumentType
    {
        return AiDocumentType::TechSpec;
    }
}
