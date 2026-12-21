<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

/**
 * Классификатор видов конфликтов и пробелов сверки пакета закупки (05.3, S05).
 */
enum ConflictKind: string
{
    case MissingInEstimate = 'missing_in_estimate';
    case QuantityMismatch = 'quantity_mismatch';
    case UnitMismatch = 'unit_mismatch';
    case ActorConflict = 'actor_conflict';
    case DisputedDuplicate = 'disputed_duplicate';
    case ScheduleConflict = 'schedule_conflict';
}
