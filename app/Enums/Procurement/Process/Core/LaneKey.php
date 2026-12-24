<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

enum LaneKey: string
{
    case Acquisition = 'acquisition';
    case AcquisitionListing = 'acquisition.listing';
    case AcquisitionDetail = 'acquisition.detail';
    case AcquisitionStatusRefresh = 'acquisition.status_refresh';
    case Download = 'download';
    case Prepare = 'prepare';
    case Analysis = 'analysis';
    case AnalysisScreening = 'analysis.screening';
    case AnalysisExtraction = 'analysis.extraction';
    case Publication = 'publication';
}
