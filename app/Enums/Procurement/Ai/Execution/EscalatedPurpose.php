<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum EscalatedPurpose: string
{
    case ScreeningSecondOpinion = 'screening:second_opinion';
    case ExtractionSecondOpinion = 'extraction:second_opinion';
    case ExtractionRepairEscalated = 'extraction:repair_escalated';
}
