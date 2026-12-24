<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;

final readonly class InteractionScope
{
    private function __construct(public string $value) {}

    public static function screening(): self
    {
        return new self(TaskPurpose::Screening->value);
    }

    public static function discovery(): self
    {
        return new self(TaskPurpose::Discovery->value);
    }

    public static function work(WorkId $id): self
    {
        return new self('work:'.$id->value->value);
    }
}
