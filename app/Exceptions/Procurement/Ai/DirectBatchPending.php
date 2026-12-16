<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Ai;

use App\Dto\Procurement\Process\Outcomes\StageDeferred;

final class DirectBatchPending extends \RuntimeException
{
    public function __construct(public readonly StageDeferred $outcome)
    {
        parent::__construct($outcome->reason->value);
    }
}
