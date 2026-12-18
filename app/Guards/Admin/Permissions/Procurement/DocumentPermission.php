<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Procurement;

use App\Models\Procurement\Document\Document;
use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;

#[RequiresGrant]
#[Resource(model: Document::class)]
enum DocumentPermission: string
{
    case ViewAny = 'document.view_any';
    case View = 'document.view';
}
