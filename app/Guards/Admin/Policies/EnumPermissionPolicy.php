<?php

declare(strict_types=1);

namespace App\Guards\Admin\Policies;

use App\Models\User;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Общая основа для enum-RBAC политик с FiltersAccessQueries:
 * устраняет дублирование predicate() и bulk-методов, сохраняя явные #[Decides] в подклассах.
 */
abstract class EnumPermissionPolicy implements FiltersAccessQueries
{
    /**
     * @return class-string<BackedEnum>
     */
    abstract protected static function permissionEnum(): string;

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        $user = $context->subjectModel();
        if (! $user instanceof User) {
            return AccessPredicate::policyResult(false);
        }

        $permission = static::permissionEnum()::tryFrom($request->permission()->local());
        if (! $permission instanceof BackedEnum) {
            return AccessPredicate::policyResult(false);
        }

        return AccessPredicate::policyResult(match ($permission->name) {
            'ViewAny' => $this->viewAny($user),
            'View' => $this->view($user),
            'ViewNotes' => $this->viewNotes($user),
            'Create' => $this->create($user),
            'Update' => $this->update($user),
            'Delete' => $this->delete($user),
            'Restore' => $this->restore($user),
            'ForceDelete' => $this->forceDelete($user),
            'Replicate' => $this->replicate($user),
            'Reorder' => $this->reorder($user),
            default => false,
        });
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return $this->restore($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->forceDelete($user);
    }

    abstract public function viewAny(User $user): bool;

    abstract public function view(User $user, ?Model $record = null): bool;

    public function viewNotes(User $user, ?Model $record = null): bool
    {
        return false;
    }

    abstract public function create(User $user): bool;

    abstract public function update(User $user): bool;

    abstract public function delete(User $user): bool;

    abstract public function restore(User $user): bool;

    abstract public function forceDelete(User $user): bool;

    abstract public function replicate(User $user): bool;

    abstract public function reorder(User $user): bool;
}
