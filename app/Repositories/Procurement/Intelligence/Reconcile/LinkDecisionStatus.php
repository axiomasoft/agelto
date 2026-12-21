<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

/**
 * Канонический статус решения сверки в `intel.intel_link_decisions` (05.3, S05).
 */
enum LinkDecisionStatus: string
{
    case Linked = 'linked';
    case Conflict = 'conflict';
    case Unresolved = 'unresolved';
    case ExcludedDuplicate = 'excluded_duplicate';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
