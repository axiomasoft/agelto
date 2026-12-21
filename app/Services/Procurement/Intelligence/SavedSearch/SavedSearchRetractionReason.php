<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

/**
 * Причина скрытия (retraction) ранее видимых сущностей в сохранённом поиске (06.2, AC-2).
 */
enum SavedSearchRetractionReason: string
{
    case PermissionRevoked = 'permission_revoked';
    case LegalTakedown = 'takedown_152fz';
    case SourceRemoved = 'removed_at';
}
