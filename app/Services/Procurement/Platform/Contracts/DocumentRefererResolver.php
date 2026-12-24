<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

use App\Enums\Procurement\Platform\CardTab;

/** Platform-owned fallback canonical card URL resolution for document referer headers. */
interface DocumentRefererResolver
{
    public function canonicalCardUrl(
        string $regNumber,
        ?string $procedureType = null,
        ?string $procedureTypeRaw = null,
        string $tab = CardTab::CommonInfo->value,
    ): ?string;

    public function defaultRefererUrl(): ?string;
}
