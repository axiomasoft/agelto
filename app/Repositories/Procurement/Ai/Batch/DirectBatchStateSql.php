<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Batch;

use App\Enums\Procurement\Ai\Batch\DirectBatchState;

/** SQL-литералы для постоянных условий IN, включая предикаты частичных индексов. */
final class DirectBatchStateSql
{
    public const string TERMINAL =
        "'".DirectBatchState::Completed->value
        ."', '".DirectBatchState::Failed->value
        ."', '".DirectBatchState::Expired->value
        ."', '".DirectBatchState::CancelledBeforeSubmit->value
        ."', '".DirectBatchState::AmbiguousUnknown->value
        ."'";
}
