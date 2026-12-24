<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Crawler;

enum ListingProofOutcome: string
{
    case Page = 'page';
    case Pass = 'pass';
    case Split = 'split';
    case Observed = 'observed';
    case Complete = 'complete';
    case Incomplete = 'incomplete';
}
