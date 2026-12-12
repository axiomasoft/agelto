<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\Estimate;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use ControLlm\Contracts\Prompts\PromptStep;

/**
 * Собственные шаги композиции анализатора сметы — принадлежат
 * `AiDocumentType::Estimate`, ядро о них не знает.
 */
enum EstimatePromptStep: string implements PromptStep
{
    case ExtractionGlobal = 'extraction:global';
    case ExtractionDiscovery = 'extraction:discovery';
    case ExtractionRows = 'extraction:rows';
    case ExtractionColumnMapper = 'extraction:column_mapper';
    case ExtractionAttachedFull = 'extraction:attached_full';
    case ExtractionRepair = 'extraction:repair';

    public function compositionChain(): array
    {
        return match ($this) {
            self::ExtractionGlobal => [CorePromptStep::Global, self::ExtractionGlobal],
            self::ExtractionColumnMapper => [CorePromptStep::Global, self::ExtractionColumnMapper],
            self::ExtractionDiscovery,
            self::ExtractionRows,
            self::ExtractionAttachedFull,
            self::ExtractionRepair => [CorePromptStep::Global, self::ExtractionGlobal, $this],
        };
    }

    public function documentTypeScope(): AiDocumentType
    {
        return AiDocumentType::Estimate;
    }
}
