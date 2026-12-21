<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

/**
 * Статус выполнения / повторного открытия сохранённого поиска (06.2, S06).
 */
enum SavedSearchExecutionStatus: string
{
    case Ok = 'ok';
    case Partial = 'partial';
    case Retracted = 'retracted';
    case Unavailable = 'unavailable';
}
