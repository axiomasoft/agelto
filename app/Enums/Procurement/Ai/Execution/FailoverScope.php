<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum FailoverScope: string
{
    case ScreeningSecondOpinion = 'screening_second_opinion';
    case ExtractionSecondOpinion = 'extraction_second_opinion';
    case ExtractionRepair = 'extraction_repair';
    case ColumnMapper = 'column_mapper';
}
