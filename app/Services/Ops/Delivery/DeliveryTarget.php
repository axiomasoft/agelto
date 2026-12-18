<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use Illuminate\Notifications\AnonymousNotifiable;

// Laravel clones each notification. The single routed target retains the synchronous receipt.
final class DeliveryTarget extends AnonymousNotifiable
{
    public ?DeliveryResult $result = null;
}
