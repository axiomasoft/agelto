<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Contracts;

use App\Dto\Procurement\Process\Primitives\WorkId;

interface WorkQueueGroup
{
    /** @return list<string> */
    public static function queues(): array;

    public function forWork(WorkId $id): ?string;
}
