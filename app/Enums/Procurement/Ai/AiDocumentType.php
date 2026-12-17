<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

use ControLlm\Contracts\Prompts\DocumentScope;

/**
 * Тип документа, определённый LLM-скринингом (шаг screening, docs/dev/document-pipeline.md).
 * - Estimate: смета (ЛСР, КС-2, ведомость ресурсов, дефектная ведомость).
 * - TechSpec: техническое задание.
 * - ContractDraft: проект контракта/договора.
 * - Protocol: протокол (рассмотрения заявок, подведения итогов и т. п.).
 * - Unknown: тип не распознан.
 */
enum AiDocumentType: string implements DocumentScope
{
    case Estimate = 'estimate';
    case TechSpec = 'tech_spec';
    case ContractDraft = 'contract_draft';
    case Protocol = 'protocol';
    case Unknown = 'unknown';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function key(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Estimate => 'Смета',
            self::TechSpec => 'Техническое задание',
            self::ContractDraft => 'Проект договора',
            self::Protocol => 'Протокол',
            self::Unknown => 'Не определён',
        };
    }
}
