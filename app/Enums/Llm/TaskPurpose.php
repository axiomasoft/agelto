<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum TaskPurpose: string
{
    case Screening = 'screening';
    case Discovery = 'discovery';
    case Passport = 'passport';
    case Rows = 'rows';
    case Totals = 'totals';
    case Repair = 'repair';
    case ColumnMapper = 'column_mapper';
    case AttachedFull = 'attached_full';

    public function label(): string
    {
        return match ($this) {
            self::Screening => 'Скрининг документа',
            self::Discovery => 'Поиск границ смет',
            self::Passport => 'Извлечение паспорта сметы',
            self::Rows => 'Построчное извлечение позиций',
            self::Totals => 'Извлечение итогов (концевика)',
            self::Repair => 'Исправление (повторный запрос)',
            self::ColumnMapper => 'Маппинг колонок таблицы',
            self::AttachedFull => 'Полное извлечение вложения',
        };
    }
}
