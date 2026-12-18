<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Llm;

use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;
use ControLlm\Infrastructure\Eloquent\LlmAccount;

#[RequiresGrant]
#[Resource(model: LlmAccount::class)]
enum LlmAccountPermission: string
{
    case ViewAny = 'llm_account.view_any';
    case View = 'llm_account.view';
    case Create = 'llm_account.create';
    case Update = 'llm_account.update';
    case Delete = 'llm_account.delete';
    case Restore = 'llm_account.restore';
    case ForceDelete = 'llm_account.force_delete';
    case Replicate = 'llm_account.replicate';
    case Reorder = 'llm_account.reorder';
}
