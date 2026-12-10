<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Acquisition\Listing;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;

final readonly class ListingFetched implements ListingFetchResult
{
    public function __construct(
        public ListingPage $page,
        public ?ProcessUuid $desktopTaskId = null,
    ) {}
}
