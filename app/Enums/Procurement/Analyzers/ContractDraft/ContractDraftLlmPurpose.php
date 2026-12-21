<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Analyzers\ContractDraft;

use ControLlm\Contracts\Prompts\LlmPurpose;

enum ContractDraftLlmPurpose: string implements LlmPurpose
{
    case ExtractContractDraft = 'extract_contract_draft';

    public function defaultTemperature(): float
    {
        return 0.0;
    }

    public function label(): string
    {
        return match ($this) {
            self::ExtractContractDraft => 'Извлечение условий проекта договора',
        };
    }
}
