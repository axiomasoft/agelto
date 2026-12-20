<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

use InvalidArgumentException;

/**
 * Идентификатор субъекта чтения в аналитическом контуре (S02, I9).
 *
 * Жёсткий инвариант v1: в выборки и индекс попадают только строки с `tenant_id IS NULL`.
 */
final readonly class SubjectRef
{
    public function __construct(
        public SubjectKind $subjectKind,
        public int $subjectId,
        public ?int $tenantId = null,
    ) {
        if ($this->subjectId <= 0) {
            throw new InvalidArgumentException('Subject ID must be a positive integer.');
        }

        if ($this->tenantId !== null && $this->tenantId <= 0) {
            throw new InvalidArgumentException('Tenant ID must be null or a positive integer.');
        }
    }

    public static function procurement(int $procurementId, ?int $tenantId = null): self
    {
        return new self(
            subjectKind: SubjectKind::Procurement,
            subjectId: $procurementId,
            tenantId: $tenantId,
        );
    }

    public function isGlobalTenant(): bool
    {
        return $this->tenantId === null;
    }

    public function assertV1TenantNull(): void
    {
        if ($this->tenantId !== null) {
            throw new InvalidArgumentException('v1 package read invariant violated: tenant_id must be NULL.');
        }
    }
}
