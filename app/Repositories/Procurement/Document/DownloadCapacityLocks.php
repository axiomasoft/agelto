<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Services\Procurement\Process\Contracts\StorageDomainLocks;

/** Namespace order lane < storage. Domains are merged into AuthorityRepository's single sorted lockStorageDomains() pass. */
final readonly class DownloadCapacityLocks implements StorageDomainLocks
{
    /** @param list<ProcessUuid> $domains */
    public function __construct(private array $domains) {}

    /** @return list<ProcessUuid> */
    public function storageDomains(): array
    {
        return $this->domains;
    }

    public function lockIdentities(): void {}

    public function lockSubjects(): void {}
}
