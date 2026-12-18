<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Services\Ops\Data\Channel;

final readonly class DeliveryLease
{
    public function __construct(
        public string $id,
        public string $token,
        public int $attempt,
        public string $eventId,
        public string $recipientId,
        public Channel $channel,
    ) {}
}
