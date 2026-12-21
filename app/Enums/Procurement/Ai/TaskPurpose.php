<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

use ControLlm\Contracts\Prompts\LlmPurpose;

enum TaskPurpose: string implements LlmPurpose
{
    case Screening = 'screening';
    case Discovery = 'discovery';
    case Rows = 'rows';
    case Repair = 'repair';
    case ColumnMapper = 'column_mapper';
    case AttachedFull = 'attached_full';
    case ExtractTechSpecProposal = 'extract_tech_spec_proposal';
    case ExtractContractDraft = 'extract_contract_draft';

    public static function fromPurpose(LlmPurpose|string $purpose): self
    {
        if ($purpose instanceof self) {
            return $purpose;
        }

        return self::from($purpose instanceof LlmPurpose ? $purpose->value : $purpose);
    }

    public function defaultTemperature(): float
    {
        return 0.0;
    }

    public function label(): string
    {
        return match ($this) {
            self::Screening => 'Скрининг документа',
            self::Discovery => 'Поиск границ смет',
            self::Rows => 'Построчное извлечение позиций',
            self::Repair => 'Исправление (повторный запрос)',
            self::ColumnMapper => 'Маппинг колонок таблицы',
            self::AttachedFull => 'Полное извлечение вложения',
            self::ExtractTechSpecProposal => 'Извлечение требований технического задания',
            self::ExtractContractDraft => 'Извлечение условий проекта договора',
        };
    }
}
