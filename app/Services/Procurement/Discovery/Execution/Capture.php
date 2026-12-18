<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

interface Capture
{
    // This interface deliberately has no submit operation.
    public function fetch(Work $work): Receipt|MissingReceipt;
}
