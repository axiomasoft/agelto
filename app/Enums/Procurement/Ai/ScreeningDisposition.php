<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum ScreeningDisposition: string
{
    case Extract = 'extract';
    case Retain = 'retain';
    case Review = 'review';
    case Ignore = 'ignore';

    public function label(): string
    {
        return match ($this) {
            self::Extract => 'Извлечь данные',
            self::Retain => 'Сохранить документ',
            self::Review => 'Проверить вручную',
            self::Ignore => 'Пропустить документ',
        };
    }
}
