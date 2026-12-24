<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum BudgetReservationState: string
{
    case Reserved = 'reserved';
    case Settled = 'settled';
    case Released = 'released';
}
