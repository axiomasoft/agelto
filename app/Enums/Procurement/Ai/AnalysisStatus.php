<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Состояние принятой проекции AI-анализа (`prc_ai_analyses`).
 * Исполнение и сбои отслеживаются в `prc_process_work`.
 */
enum AnalysisStatus: string
{
    case Succeeded = 'succeeded';

    public function label(): string
    {
        return match ($this) {
            self::Succeeded => 'Завершён',
        };
    }
}
