<?php

declare(strict_types=1);

namespace App\Dto\Platforms\Eis;

use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummaries;

final readonly class EisRssParseResult
{
    /**
     * @param  array<string, int>  $rejectionReasons
     */
    public function __construct(
        public ProcurementSummaries $summaries,
        public int $rawCount,
        public int $acceptedCount,
        public int $duplicateCount,
        public int $conflictingDuplicateCount,
        public int $rejectedCount,
        public array $rejectionReasons = [],
    ) {}

    public function hasDefects(): bool
    {
        return $this->rejectedCount > 0 || $this->conflictingDuplicateCount > 0;
    }
}
