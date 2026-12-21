<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

/**
 * Стабильный SMALLINT-код типа связи в `intel.intel_link_decisions` (S11 §3 табл. 10).
 */
enum LinkRelationCode: int
{
    case Confirms = 1;
    case Clarifies = 2;
    case ComponentOf = 3;
    case Alternative = 4;
    case DuplicateFormat = 5;
    case Supersedes = 6;
    case Contradicts = 7;

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): int => $case->value, self::cases());
    }

    public function key(): string
    {
        return match ($this) {
            self::Confirms => 'confirms',
            self::Clarifies => 'clarifies',
            self::ComponentOf => 'component_of',
            self::Alternative => 'alternative',
            self::DuplicateFormat => 'duplicate_format',
            self::Supersedes => 'supersedes',
            self::Contradicts => 'contradicts',
        };
    }
}
