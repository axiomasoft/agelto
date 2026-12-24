<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Platform;

enum CardTab: string
{
    case CommonInfo = 'common-info';
    case Documents = 'documents';
    case EventJournal = 'event-journal';
    case SupplierResults = 'supplier-results';
}
