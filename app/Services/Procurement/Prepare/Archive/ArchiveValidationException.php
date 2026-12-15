<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Enums\Procurement\Document\ArchiveViolation;
use RuntimeException;

final class ArchiveValidationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ArchiveViolation $violation,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
