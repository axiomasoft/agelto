<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

/** Platform-owned fallback canonical card URL resolution for document referer headers. */
interface DocumentRefererResolver
{
    public function canonicalCardUrl(
        string $regNumber,
        ?string $procedureType = null,
        ?string $procedureTypeRaw = null,
        string $tab = 'common-info',
    ): ?string;

    public function defaultRefererUrl(): ?string;
}
