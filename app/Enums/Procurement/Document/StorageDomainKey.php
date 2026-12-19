<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum StorageDomainKey: string
{
    case Originals = 'documents.originals';
    case Temporary = 'documents.temporary';
}
