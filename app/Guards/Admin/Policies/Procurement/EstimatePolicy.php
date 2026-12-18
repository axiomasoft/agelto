<?php

declare(strict_types=1);

namespace App\Guards\Admin\Policies\Procurement;

use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use AzGuard\Policies\PolicyFor;
use Illuminate\Database\Eloquent\Model;

/**
 * Явный read-only gate витрины смет: без policy Filament разрешал гостю abilities по умолчанию,
 * несмотря на существующий каталог EstimatePermission.
 */
#[PolicyFor(EstimatePermission::class)]
final class EstimatePolicy extends EnumPermissionPolicy
{
    protected static function permissionEnum(): string
    {
        return EstimatePermission::class;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::ViewAny);
    }

    public function view(User $user, ?Model $record = null): bool
    {
        return $user->hasPermission(EstimatePermission::View);
    }

    public function viewNotes(User $user, ?Model $record = null): bool
    {
        return $user->hasPermission(EstimatePermission::ViewNotes);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::Create);
    }

    public function update(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Update);
    }

    public function delete(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Delete);
    }

    public function restore(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Restore);
    }

    public function forceDelete(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::ForceDelete);
    }

    public function replicate(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Replicate);
    }

    public function reorder(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::Reorder);
    }
}
