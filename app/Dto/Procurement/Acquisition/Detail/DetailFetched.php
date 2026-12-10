<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Acquisition\Detail;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;

final readonly class DetailFetched implements DetailFetchResult
{
    public function __construct(
        public ProcurementSnapshot $snapshot,
        public ?ProcessUuid $desktopTaskId = null,
    ) {}
}
