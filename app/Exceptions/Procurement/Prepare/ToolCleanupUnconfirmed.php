<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Prepare;

use App\Enums\Procurement\Prepare\ToolCleanupReason;

final class ToolCleanupUnconfirmed extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ToolCleanupReason $reason = ToolCleanupReason::ConfirmationInvalid,
        public readonly ?int $supervisorPid = null,
        public readonly ?int $markerAgeMs = null,
    ) {
        parent::__construct($message);
    }
}
