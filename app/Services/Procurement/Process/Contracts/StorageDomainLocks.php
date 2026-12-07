<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Contracts;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;

/**
 * Publication lock bundle, декларирующий storage_domain_id для слияния в единый отсортированный
 * вызов lockStorageDomains() до lockIdentities() без риска AB-BA дедлока.
 */
interface StorageDomainLocks extends PublicationLocks
{
    /** @return list<ProcessUuid> */
    public function storageDomains(): array;
}
