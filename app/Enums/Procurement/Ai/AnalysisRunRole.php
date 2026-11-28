<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum AnalysisRunRole: string
{
    case Default = 'default';
    case Candidate = 'candidate';
}
