<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

final readonly class SelectPrimaryCommand
{
    public function __construct(
        public string $commandId,
        public int $documentVersionId,
        public string $targetRunId,
        public int $expectedSelectionRevision,
        public ?int $actorId = null,
        public string $reason = 'manual_select_primary',
    ) {}
}
