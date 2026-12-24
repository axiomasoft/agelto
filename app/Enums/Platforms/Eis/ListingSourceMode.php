<?php

declare(strict_types=1);

namespace App\Enums\Platforms\Eis;

enum ListingSourceMode: string
{
    case Csv = 'csv';
    case Rss = 'rss';
}
