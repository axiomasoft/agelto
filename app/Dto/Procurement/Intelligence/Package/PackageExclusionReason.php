<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Безопасные причины исключения документа из рабочего состава текущей закупки.
 * Скрытые площадки, чужие закупки и недоступные предки сюда никогда не попадают (I9).
 */
enum PackageExclusionReason: string
{
    case RemovedDocument = 'removed_document';
    case RemovedLink = 'removed_link';
    case DeduplicatedSibling = 'deduplicated_sibling';
    case UnverifiedParentChain = 'unverified_parent_chain';
}
