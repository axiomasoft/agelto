<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Download;

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class DownloadProgress implements StageCheckpoint
{
    /**
     * @param  list<string>  $excludedEgressIds
     */
    public function __construct(
        public int $httpWafFailures = 0,
        public int $varnishEmptyRetries = 0,
        public ?string $desktopTaskId = null,
        public array $excludedEgressIds = [],
        public int $desktopUploadRetries = 0,
        public ?string $ignoredFailedDesktopTaskId = null,
    ) {
        if ($httpWafFailures < 0 || $varnishEmptyRetries < 0 || $desktopUploadRetries < 0) {
            throw new \InvalidArgumentException('Download progress counters cannot be negative.');
        }
        if ($desktopTaskId !== null && $desktopTaskId === '') {
            throw new \InvalidArgumentException('Desktop task ID cannot be empty.');
        }
        foreach ($excludedEgressIds as $egressId) {
            if ($egressId === '') {
                throw new \InvalidArgumentException('Excluded egress IDs must be non-empty strings.');
            }
        }
        if ($ignoredFailedDesktopTaskId !== null && $ignoredFailedDesktopTaskId === '') {
            throw new \InvalidArgumentException('Ignored failed desktop task ID cannot be empty.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Download;
    }
}
