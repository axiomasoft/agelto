<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

enum RunKind: string
{
    case Profile = 'profile';
    case Schedule = 'schedule';
    case Manual = 'manual';
    case Recovery = 'recovery';
    case Eval = 'eval';

    public function label(): string
    {
        return match ($this) {
            self::Profile => 'Сбор по настройкам',
            self::Schedule => 'По расписанию',
            self::Manual => 'Вручную',
            self::Recovery => 'Восстановление',
            self::Eval => 'Проверка анализа',
        };
    }
}
