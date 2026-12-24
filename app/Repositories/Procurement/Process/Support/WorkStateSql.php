<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Support;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;

/** SQL-литералы для постоянных условий IN, включая предикаты частичных индексов. */
final class WorkStateSql
{
    public const string TERMINAL =
        "'".WorkState::Succeeded->value
        ."','".WorkState::FailedItem->value
        ."','".WorkState::Cancelled->value
        ."','".WorkState::Superseded->value
        ."'";

    public const string OUTSTANDING =
        "'".WorkState::Ready->value
        ."','".WorkState::Admitted->value
        ."','".WorkState::Running->value
        ."','".WorkState::Deferred->value
        ."','".WorkState::Blocked->value
        ."'";

    public const string RUNNABLE = "'".WorkState::Ready->value."','".WorkState::Deferred->value."'";

    public const string OPEN_INTENTS = "'".IntentState::Active->value."','".IntentState::Pending->value."'";
}
