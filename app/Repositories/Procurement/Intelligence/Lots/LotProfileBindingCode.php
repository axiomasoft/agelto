<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Lots;

/**
 * Способ привязки профиля лота в `intel.intel_lot_profiles` (S11 §3 табл. 8).
 */
enum LotProfileBindingCode: int
{
    case ExplicitLot = 1;
    case SingleProcurementScope = 2;
}
