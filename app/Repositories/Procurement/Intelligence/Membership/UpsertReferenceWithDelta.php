<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use App\Dto\Procurement\Document\Storage\ReferenceUpsertResult;

/**
 * Результат upsert ссылки документа вместе с вычисленной дельтой членства (если состояние изменилось).
 */
final readonly class UpsertReferenceWithDelta
{
    public function __construct(
        public ReferenceUpsertResult $result,
        public ?MembershipEvent $membershipEvent,
    ) {}
}
