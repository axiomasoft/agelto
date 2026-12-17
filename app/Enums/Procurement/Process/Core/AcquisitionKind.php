<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

/** Вид listing обхода из intent (не ProcessRun.kind): входит в scheduled trigger identity. */
enum AcquisitionKind: string
{
    case Fresh = 'fresh';
    case Archive = 'archive';
    case Delta = 'delta';

    public function label(): string
    {
        return match ($this) {
            self::Fresh => 'Новые закупки',
            self::Archive => 'Архив за период',
            self::Delta => 'Изменения закупок',
        };
    }
}
