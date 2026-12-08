<?php

declare(strict_types=1);

namespace App\Contracts\Procurement\Platform;

use App\Models\Procurement\Procurement;

/**
 * Optional platform UI seam capability for resolving platform-specific external card URLs
 * without leaking platform implementation types into generic Procurement resources.
 */
interface ResolvesExternalCardUrl
{
    public function procurementExternalCardUrl(Procurement $procurement): ?string;
}
