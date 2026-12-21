<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\ContractDraft;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use ControLlm\Contracts\Prompts\PromptStep;

enum ContractDraftPromptStep: string implements PromptStep
{
    case ExtractionContractDraft = 'extraction:contract_draft';

    public function compositionChain(): array
    {
        return [CorePromptStep::Global, $this];
    }

    public function documentTypeScope(): AiDocumentType
    {
        return AiDocumentType::ContractDraft;
    }

    public function label(): string
    {
        return match ($this) {
            self::ExtractionContractDraft => 'Извлечение проекта договора и графика',
        };
    }
}
