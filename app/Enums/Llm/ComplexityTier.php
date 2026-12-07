<?php

declare(strict_types=1);

namespace App\Enums\Llm;

/**
 * Уровень сложности документа/шага для маршрутизации моделей (`llm_routing_policies.complexity_tier`).
 */
enum ComplexityTier: string
{
    case Triage = 'triage';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Any = 'any';

    public function label(): string
    {
        return match ($this) {
            self::Triage => 'Первичный отбор (Triage)',
            self::Low => 'Низкая сложность',
            self::Medium => 'Средняя сложность',
            self::High => 'Высокая сложность',
            self::Any => 'Любой уровень',
        };
    }
}
