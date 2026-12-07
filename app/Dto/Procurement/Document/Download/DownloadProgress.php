<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Download;

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class DownloadProgress implements StageCheckpoint
{
    public function __construct(
        public int $httpWafFailures = 0,
        public int $varnishEmptyRetries = 0,
        public ?string $desktopTaskId = null,
    ) {
        if ($httpWafFailures < 0 || $varnishEmptyRetries < 0) {
            throw new \InvalidArgumentException('Download progress counters cannot be negative.');
        }
        if ($desktopTaskId !== null && $desktopTaskId === '') {
            throw new \InvalidArgumentException('Desktop task ID cannot be empty.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Download;
    }
}
