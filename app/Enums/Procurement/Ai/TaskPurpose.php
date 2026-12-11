<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum TaskPurpose: string
{
    case Screening = 'screening';
    case Discovery = 'discovery';
    case Rows = 'rows';
    case Repair = 'repair';
    case ColumnMapper = 'column_mapper';
    case AttachedFull = 'attached_full';

    public function label(): string
    {
        return match ($this) {
            self::Screening => 'Скрининг документа',
            self::Discovery => 'Поиск границ смет',
            self::Rows => 'Построчное извлечение позиций',
            self::Repair => 'Исправление (повторный запрос)',
            self::ColumnMapper => 'Маппинг колонок таблицы',
            self::AttachedFull => 'Полное извлечение вложения',
        };
    }
}
