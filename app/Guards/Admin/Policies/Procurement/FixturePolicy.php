<?php

declare(strict_types=1);

namespace App\Guards\Admin\Policies\Procurement;

use App\Guards\Admin\Permissions\Procurement\FixturePermission;
use App\Models\Procurement\Ai\Fixture;
use App\Models\User;
use AzGuard\Policies\PolicyFor;
use Illuminate\Database\Eloquent\Model;

#[PolicyFor(FixturePermission::class)]
final class FixturePolicy extends EnumPermissionPolicy
{
    protected static function permissionEnum(): string
    {
        return FixturePermission::class;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission(FixturePermission::ViewAny);
    }

    public function view(User $user, ?Model $record = null): bool
    {
        return $user->hasPermission(FixturePermission::View);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(FixturePermission::Create);
    }

    public function update(User $user, ?Fixture $fixture = null): bool
    {
        return $user->hasPermission(FixturePermission::Update);
    }

    public function delete(User $user, ?Fixture $fixture = null): bool
    {
        return $user->hasPermission(FixturePermission::Delete);
    }

    public function restore(User $user, ?Fixture $fixture = null): bool
    {
        return $user->hasPermission(FixturePermission::Restore);
    }

    public function forceDelete(User $user, ?Fixture $fixture = null): bool
    {
        return $user->hasPermission(FixturePermission::ForceDelete);
    }

    public function replicate(User $user, ?Fixture $fixture = null): bool
    {
        return $user->hasPermission(FixturePermission::Replicate);
    }

    public function reorder(User $user): bool
    {
        return $user->hasPermission(FixturePermission::Reorder);
    }
}
