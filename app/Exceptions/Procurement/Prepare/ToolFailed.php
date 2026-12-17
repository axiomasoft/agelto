<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Prepare;

final class ToolFailed extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $reason = null,
        public readonly ?int $exitCode = null,
        public readonly ?string $tool = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
