<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Llm;

use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;
use ControLlm\Infrastructure\Eloquent\LlmModel;

#[RequiresGrant]
#[Resource(model: LlmModel::class)]
enum LlmModelPermission: string
{
    case ViewAny = 'llm_model.view_any';
    case View = 'llm_model.view';
    case Create = 'llm_model.create';
    case Update = 'llm_model.update';
    case Delete = 'llm_model.delete';
    case Restore = 'llm_model.restore';
    case ForceDelete = 'llm_model.force_delete';
    case Replicate = 'llm_model.replicate';
    case Reorder = 'llm_model.reorder';
}
