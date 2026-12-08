<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Process;

use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;

final class PublicationDeferred extends \RuntimeException
{
    public function __construct(
        public readonly DeferralReason $reason,
        public readonly RetryAt $retryAt,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $reason->value);
    }
}
