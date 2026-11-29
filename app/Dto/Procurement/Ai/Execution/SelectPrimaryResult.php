<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

final readonly class SelectPrimaryResult
{
    public function __construct(
        public int $documentVersionId,
        public ?string $previousRunId,
        public string $activeRunId,
        public int $selectionRevision,
        public bool $alreadyApplied,
    ) {}
}
