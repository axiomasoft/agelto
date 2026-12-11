<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Enums\Procurement\Document\ArchiveViolation;
use RuntimeException;

final class ArchiveValidationException extends RuntimeException
{
    /**
     * По умолчанию — превышение лимитов: так исторически трактуются все места выброса;
     * остальные причины указываются явно там, где они известны.
     */
    public function __construct(
        string $message,
        public readonly ArchiveViolation $violation = ArchiveViolation::ResourceLimit,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
