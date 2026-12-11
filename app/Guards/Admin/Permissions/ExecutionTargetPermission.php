<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions;

use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;

#[RequiresGrant]
#[Resource(model: ExecutionTarget::class)]
enum ExecutionTargetPermission: string
{
    case ViewAny = 'execution_target.view_any';
    case View = 'execution_target.view';
    case Update = 'execution_target.update';
}
