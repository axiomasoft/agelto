<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Projection;

enum MetricKey: string
{
    case WorkTransitionTotal = 'work_transition_total';
    case StageDeferredTotal = 'stage_deferred_total';
    case RunTransitionTotal = 'run_transition_total';
    case ControlTransitionTotal = 'control_transition_total';
    case IncidentTransitionTotal = 'incident_transition_total';
}
