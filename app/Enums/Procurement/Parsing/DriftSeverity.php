<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Parsing;

/**
 * Насколько сигнал дрейфа вёрстки угрожает данным: warning — часть полей не найдена,
 * critical — блок страницы не распознан целиком.
 */
enum DriftSeverity: string
{
    case Warning = 'warning';
    case Critical = 'critical';
}
