<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Enums\Cleanup\CleanupHandlerStatus;
use App\Enums\Cleanup\CleanupReason;

final readonly class CleanupResult
{
    public function __construct(
        public int $eligible = 0,
        public int $deleted = 0,
        public int $archived = 0,
        public int $failed = 0,
        public ?string $reason = null,
        public int $bytes = 0,
        public int $skipped = 0,
        public int $orphans = 0,
    ) {}

    public static function counted(int $count, bool $dryRun): self
    {
        return new self($count, $dryRun ? 0 : $count);
    }

    public function status(): string
    {
        return $this->handlerStatus()->value;
    }

    public function handlerStatus(): CleanupHandlerStatus
    {
        return match (true) {
            $this->failed > 0 => CleanupHandlerStatus::Failed,
            $this->reason !== null => CleanupHandlerStatus::Skipped,
            default => CleanupHandlerStatus::Success,
        };
    }

    public static function skippedFor(CleanupReason $reason): self
    {
        return new self(reason: $reason->value);
    }
}
