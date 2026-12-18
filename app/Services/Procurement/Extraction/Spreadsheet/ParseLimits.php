<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet;

final readonly class ParseLimits
{
    public const int MAX_ROWS_PER_SHEET = 50_000;

    public const int DEADLINE_CHECK_INTERVAL = 500;
}
