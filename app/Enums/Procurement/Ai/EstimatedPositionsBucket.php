<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Оценка масштаба числа позиций документа на этапе скрининга (`small | medium | large | huge`).
 */
enum EstimatedPositionsBucket: string
{
    case Small = 'small';
    case Medium = 'medium';
    case Large = 'large';
    case Huge = 'huge';
}
