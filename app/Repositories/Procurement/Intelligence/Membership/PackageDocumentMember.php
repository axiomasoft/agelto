<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use DateTimeImmutable;

/**
 * Состояние корневого документа в пакете закупки, восстановленное на дату `asOf` (`05.4` PackageDiff / `06.1a`).
 */
final readonly class PackageDocumentMember
{
    public function __construct(
        public int $documentId,
        public ?int $documentVersionId,
        public ?string $contentHash,
        public MembershipEventKind $lastEventKind,
        public DateTimeImmutable $lastObservedAt,
        public ?string $sourceRevisionRef,
        public int $lastEventId,
    ) {}
}
