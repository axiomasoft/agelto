<?php

declare(strict_types=1);

namespace App\Enums\Procurement\BrowseHub;

enum ExpectedFormat: string
{
    case Csv = 'csv';
    case Rss = 'rss';
    case Html = 'html';
    case Xml = 'xml';
}
