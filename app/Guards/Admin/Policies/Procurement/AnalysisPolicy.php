<?php

declare(strict_types=1);

namespace App\Guards\Admin\Policies\Procurement;

use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Ai\Analysis;
use App\Models\User;
use AzGuard\Policies\PolicyFor;
use Illuminate\Database\Eloquent\Model;

/**
 * AnalysisResource прежде полагался на enum-RBAC discovery. При отсутствии policy Filament
 * дефолтит непокрытые abilities в allow, что открывало read-side аутентифицированному гостю.
 * Политика сохраняет тот же существующий enum-контракт и не добавляет ни одного права.
 */
#[PolicyFor(AnalysisPermission::class)]
final class AnalysisPolicy extends EnumPermissionPolicy
{
    protected static function permissionEnum(): string
    {
        return AnalysisPermission::class;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission(AnalysisPermission::ViewAny);
    }

    public function view(User $user, ?Model $record = null): bool
    {
        return $user->hasPermission(AnalysisPermission::View);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(AnalysisPermission::Create);
    }

    public function update(User $user, ?Analysis $analysis = null): bool
    {
        return $user->hasPermission(AnalysisPermission::Update);
    }

    public function delete(User $user, ?Analysis $analysis = null): bool
    {
        return $user->hasPermission(AnalysisPermission::Delete);
    }

    public function restore(User $user, ?Analysis $analysis = null): bool
    {
        return $user->hasPermission(AnalysisPermission::Restore);
    }

    public function forceDelete(User $user, ?Analysis $analysis = null): bool
    {
        return $user->hasPermission(AnalysisPermission::ForceDelete);
    }

    public function replicate(User $user, ?Analysis $analysis = null): bool
    {
        return $user->hasPermission(AnalysisPermission::Replicate);
    }

    public function reorder(User $user): bool
    {
        return $user->hasPermission(AnalysisPermission::Reorder);
    }
}
