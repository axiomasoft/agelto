<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use App\Dto\Procurement\Document\Storage\DocumentRevision;

/**
 * Результат публикации версии документа вместе с вычисленными дельтами `hash_changed`.
 */
final readonly class DocumentRevisionWithDelta
{
    /**
     * @param  list<MembershipEvent>  $membershipEvents
     */
    public function __construct(
        public DocumentRevision $revision,
        public array $membershipEvents,
    ) {}
}
