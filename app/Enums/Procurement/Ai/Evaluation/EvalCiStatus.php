<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Evaluation;

enum EvalCiStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Pass = 'pass';
    case Fail = 'fail';
    case DryRun = 'dry_run';
    case InsufficientData = 'insufficient_data';
}
