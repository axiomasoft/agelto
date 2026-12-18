<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Llm;

use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;

#[RequiresGrant]
#[Resource(model: LlmRoutingPolicy::class)]
enum LlmRoutingPolicyPermission: string
{
    case ViewAny = 'llm_routing_policy.view_any';
    case View = 'llm_routing_policy.view';
    case Create = 'llm_routing_policy.create';
    case Update = 'llm_routing_policy.update';
    case Delete = 'llm_routing_policy.delete';
    case Restore = 'llm_routing_policy.restore';
    case ForceDelete = 'llm_routing_policy.force_delete';
    case Replicate = 'llm_routing_policy.replicate';
    case Reorder = 'llm_routing_policy.reorder';
}
