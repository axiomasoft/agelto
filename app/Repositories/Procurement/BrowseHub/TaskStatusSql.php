<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Enums\Procurement\Document\DesktopTaskError;
use BrowseHub\Domain\Enums\TaskStatus;

/** SQL-литералы для постоянных условий IN, включая предикаты частичных индексов. */
final class TaskStatusSql
{
    public const string ACTIVE =
        "'".TaskStatus::Pending->value
        ."', '".TaskStatus::Leased->value
        ."', '".TaskStatus::Uploaded->value
        ."'";

    public const string OBSOLETE_ERRORS =
        "'".DesktopTaskError::OwnerTerminal->value
        ."', '".DesktopTaskError::SupersededReading->value
        ."'";
}
