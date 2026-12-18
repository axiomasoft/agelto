<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Guards\Admin\Permissions\System\ProxyPermission;
use App\Models\User;
use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use BrowseHub\Filament\Widgets\WorkstationsOverviewWidget;
use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/** Проверки Filament, которые выполняются отдельно от Authorizer пакетов. */
final class PackagePanelAccess
{
    /** @param array<mixed> $arguments */
    public static function model(?object $user, string $ability, array $arguments): ?Response
    {
        $target = $arguments[0] ?? null;
        $model = $target instanceof Model ? $target::class : $target;

        // У ControLlm права на запись заданы enum AzGuard. Массовых прав у панели нет.
        if (in_array($ability, ['deleteAny', 'forceDeleteAny', 'restoreAny'], true)
            && in_array($model, [Provider::class, LlmModel::class, LlmAccount::class, LlmRoutingPolicy::class, ExecutionTarget::class, Prompt::class], true)) {
            return Response::deny();
        }

        // ProxyPermission привязан к EndpointRecord. Для моделей BrowseHub сопоставление явное.
        if ($model !== Workstation::class && $model !== ProfileBinding::class) {
            return null;
        }
        if (! $user instanceof User) {
            return Response::deny();
        }
        if ($model === ProfileBinding::class) {
            return $ability === 'viewAny' && $user->hasPermission(ProxyPermission::ViewAny, panelId: 'admin')
                && $user->hasPermission(ProxyPermission::View, panelId: 'admin')
                ? Response::allow() : Response::deny();
        }

        $permission = match ($ability) {
            'viewAny' => ProxyPermission::ViewAny,
            'view' => ProxyPermission::View,
            'create' => ProxyPermission::Create,
            'update' => ProxyPermission::Update,
            default => null,
        };
        if ($permission !== null && $user->hasPermission($permission, panelId: 'admin')) {
            return Response::allow();
        }

        return $ability === 'view' ? Response::denyAsNotFound() : Response::deny();
    }

    public static function widget(mixed $component): void
    {
        if ($component instanceof WorkstationsOverviewWidget) {
            abort_unless(WorkstationResource::canViewAny(), 403);
        }
        if ($component instanceof LlmSpendChartWidget) {
            abort_unless(LlmSpendChartWidget::canView(), 403);
        }
    }
}
