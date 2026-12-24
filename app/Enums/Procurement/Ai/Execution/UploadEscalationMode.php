<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum UploadEscalationMode: string
{
    case RepairEscalated = 'repair_escalated';
    case SecondOpinion = 'second_opinion';
}
