<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Допустимый уровень сложности документа на этапе скрининга (`low | medium | high`).
 */
enum ScreeningComplexityTier: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
