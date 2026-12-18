<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub\Security;

use App\Guards\Admin\Permissions\System\ProxyPermission;
use App\Models\User;
use App\Repositories\Admin\AdministratorRepository;
use BrowseHub\Contracts\Authorization\Authorizer;
use Illuminate\Support\Facades\Auth;
use Override;
use RuntimeException;

/**
 * Fail-closed AzGuard permission adapter for BrowseHub workstation Filament surfaces.
 */
final readonly class AgeltoBrowseHubAuthorizer implements Authorizer
{
    public function __construct(private AdministratorRepository $admins = new AdministratorRepository) {}

    #[Override]
    public function authorize(string $actorKind, string $actorId, string $ability, ?string $resourceId = null): void
    {
        if ($actorKind !== 'user') {
            throw new RuntimeException("BrowseHub authorization denied for actor kind '{$actorKind}'.");
        }

        $actor = Auth::user();
        $authId = $actor instanceof User ? $actor->getAuthIdentifier() : null;
        if (! $actor instanceof User || (! is_string($authId) && ! is_int($authId)) || (string) $authId !== $actorId) {
            $actor = $this->admins->byId($actorId);
        }

        if (! $actor instanceof User) {
            throw new RuntimeException("BrowseHub authorization denied: user '{$actorId}' not found.");
        }

        $permission = match ($ability) {
            'workstation.create' => ProxyPermission::Create,
            'workstation.update' => ProxyPermission::Update,
            'workstation.view' => $resourceId === null ? ProxyPermission::ViewAny : ProxyPermission::View,
            default => throw new RuntimeException("BrowseHub authorization denied for unsupported ability '{$ability}'."),
        };

        if (! $actor->hasPermission($permission, panelId: 'admin')) {
            throw new RuntimeException("BrowseHub authorization denied for ability '{$ability}'.");
        }
    }
}
