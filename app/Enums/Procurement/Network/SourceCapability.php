<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum SourceCapability: string
{
    case Listing = 'listing';
    case Detail = 'detail';
    case Download = 'download';
    case ReferenceSync = 'reference_sync';
    case Diagnostic = 'diagnostic';
    case Provider = 'provider';
    case Notification = 'notification';
}
