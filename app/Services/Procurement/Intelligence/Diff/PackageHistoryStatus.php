<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Статус зафиксированной истории состава пакета при сравнении редакций (05.4, D05).
 */
enum PackageHistoryStatus: string
{
    case Available = 'available';
    case UnavailableBeforeH3Min = 'unavailable_before_h3_min';
    case NoPreviousRevision = 'no_previous_revision';
    case IntelUnavailable = 'intel_unavailable';
    case RestrictedByPermissions = 'restricted_by_permissions';
    case TakedownBlocked = 'takedown_blocked';
}
