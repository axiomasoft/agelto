<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum ProxySlot: string
{
    case Listing = 'listing';
    case Detail = 'detail';
    case StatusRefresh = 'status_refresh';
    case Diagnostic = 'diagnostic';
    case DirectHealth = 'direct_health';
    case Download = 'download';
    case Reference = 'reference';
    case Llm = 'llm';
    case Notification = 'notification';
}
