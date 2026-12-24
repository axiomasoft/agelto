<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Services\Ops\Data\DeliveryOutcomeKey;
use App\Services\Ops\Data\DeliveryState;

final readonly class DeliveryResult
{
    private const array BACKOFF = [1 => 60, 2 => 300, 3 => 900];

    public function __construct(
        public DeliveryState $state,
        public string $reason,
        public int $retryAfter = 0,
    ) {}

    public function forAttempt(int $attempt): self
    {
        if ($this->state !== DeliveryState::RetryWait) {
            return $this;
        }

        $delay = self::BACKOFF[$attempt] ?? null;

        return $delay === null
            ? new self(DeliveryState::Failed, 'retries_exhausted')
            : new self(DeliveryState::RetryWait, $this->reason, max($this->retryAfter, $delay + random_int(0, 5)));
    }

    public function outcome(): string
    {
        return match ($this->state) {
            DeliveryState::Accepted => DeliveryOutcomeKey::Sent->value,
            DeliveryState::Cancelled => DeliveryOutcomeKey::Suppressed->value,
            default => $this->state->value,
        };
    }
}
