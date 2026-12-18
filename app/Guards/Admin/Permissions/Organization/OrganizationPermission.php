<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Organization;

use App\Models\Organization\Organization;
use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;

#[RequiresGrant]
#[Resource(model: Organization::class)]
enum OrganizationPermission: string
{
    case ViewAny = 'organization.view_any';
    case View = 'organization.view';
}
