<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Security;

use App\Guards\Admin\Permissions\Llm\ExecutionTargetPermission;
use App\Guards\Admin\Permissions\Llm\LlmAccountPermission;
use App\Guards\Admin\Permissions\Llm\LlmModelPermission;
use App\Guards\Admin\Permissions\Llm\LlmRoutingPolicyPermission;
use App\Guards\Admin\Permissions\Llm\PromptPermission;
use App\Guards\Admin\Permissions\Llm\ProviderPermission;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use BackedEnum;
use ControLlm\Contracts\Authorization\Authorizer;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Fail-closed AzGuard permission adapter for ControLlm core panels and Filament surfaces.
 */
final readonly class AgeltoControLlmAuthorizer implements Authorizer
{
    /** @var array<string, BackedEnum> */
    private const array ABILITY_MAP = [
        'provider.viewAny' => ProviderPermission::ViewAny,
        'provider.view_any' => ProviderPermission::ViewAny,
        'provider.view' => ProviderPermission::View,
        'provider.create' => ProviderPermission::Create,
        'provider.update' => ProviderPermission::Update,
        'provider.delete' => ProviderPermission::Delete,
        'llm_model.viewAny' => LlmModelPermission::ViewAny,
        'llm_model.view_any' => LlmModelPermission::ViewAny,
        'llm_model.view' => LlmModelPermission::View,
        'llm_model.create' => LlmModelPermission::Create,
        'llm_model.update' => LlmModelPermission::Update,
        'llm_model.delete' => LlmModelPermission::Delete,
        'llm_account.viewAny' => LlmAccountPermission::ViewAny,
        'llm_account.view_any' => LlmAccountPermission::ViewAny,
        'llm_account.view' => LlmAccountPermission::View,
        'llm_account.create' => LlmAccountPermission::Create,
        'llm_account.update' => LlmAccountPermission::Update,
        'llm_account.delete' => LlmAccountPermission::Delete,
        'llm_routing_policy.viewAny' => LlmRoutingPolicyPermission::ViewAny,
        'llm_routing_policy.view_any' => LlmRoutingPolicyPermission::ViewAny,
        'llm_routing_policy.view' => LlmRoutingPolicyPermission::View,
        'llm_routing_policy.create' => LlmRoutingPolicyPermission::Create,
        'llm_routing_policy.update' => LlmRoutingPolicyPermission::Update,
        'llm_routing_policy.delete' => LlmRoutingPolicyPermission::Delete,
        'execution_target.viewAny' => ExecutionTargetPermission::ViewAny,
        'execution_target.view_any' => ExecutionTargetPermission::ViewAny,
        'execution_target.view' => ExecutionTargetPermission::View,
        'execution_target.update' => ExecutionTargetPermission::Update,
        'prompt.viewAny' => PromptPermission::ViewAny,
        'prompt.view_any' => PromptPermission::ViewAny,
        'prompt.view' => PromptPermission::View,
        'prompt.create' => PromptPermission::Create,
        'prompt.update' => PromptPermission::Update,
        'prompt.delete' => PromptPermission::Delete,
        'prompt_composition.view' => ProcessControlPermission::PromptCompositionPageView,
        'spend_chart.view' => ProcessControlPermission::LlmSpendChartWidgetView,
        'controllm.panel.view' => LlmAccountPermission::ViewAny,
        'controllm.panel.manage' => LlmRoutingPolicyPermission::Update,
        'controllm.panel.execute' => LlmAccountPermission::Update,
    ];

    public function allows(?Authenticatable $user, string $ability, ?Model $record = null): bool
    {
        $actor = $user ?? Auth::user();
        if (! $actor instanceof User) {
            return false;
        }

        $permission = self::ABILITY_MAP[$ability] ?? null;
        if ($permission === null) {
            return false;
        }

        // PromptPolicy учитывает is_protected на конкретной записи.
        if ($permission === PromptPermission::Update || $permission === PromptPermission::Delete) {
            return $record instanceof Prompt && $actor->can($permission === PromptPermission::Update ? 'update' : 'delete', $record);
        }

        return $actor->hasPermission($permission, panelId: 'admin');
    }
}
