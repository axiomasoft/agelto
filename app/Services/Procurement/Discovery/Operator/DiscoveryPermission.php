<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Operator;

use App\Models\Procurement\Discovery\Analysis;
use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;

#[RequiresGrant]
#[Resource(model: Analysis::class)]
enum DiscoveryPermission: string
{
    case ViewAny = 'document_discovery.view_any';
    case View = 'document_discovery.view';
    case Submit = 'document_discovery.submit';
    case Decide = 'document_discovery.decide';
    case Run = 'document_discovery.run';
}
