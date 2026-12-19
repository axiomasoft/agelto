<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Execution;

use App\Enums\Procurement\Process\Delivery\ProcessQueue;
use LogicException;

final readonly class QueueName
{
    private function __construct(public string $value) {}

    public static function forGroup(ProcessQueue $base, string $suffix): self
    {
        return new self($base->value.'-'.$suffix);
    }

    /** @param list<string> $queues */
    public static function registered(string $name, array $queues): self
    {
        if (! in_array($name, $queues, true)) {
            throw new LogicException('Unregistered process delivery queue.');
        }

        return new self($name);
    }
}
