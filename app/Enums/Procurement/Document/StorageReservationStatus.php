<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum StorageReservationStatus: string
{
    case Reserved = 'reserved';
    case Writing = 'writing';
    case Staged = 'staged';
    case Cleaning = 'cleaning';
    case Cleaned = 'cleaned';
    case Transferred = 'transferred';
}
