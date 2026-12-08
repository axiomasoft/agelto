<?php

declare(strict_types=1);

namespace App\Guards\Admin\Policies;

use App\Guards\Admin\Permissions\EstimatePermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Policies\Decides;
use AzGuard\Policies\PolicyFor;
use Illuminate\Database\Eloquent\Model;

/**
 * Явный read-only gate витрины смет: без policy Filament разрешал гостю abilities по умолчанию,
 * несмотря на существующий каталог EstimatePermission.
 */
#[PolicyFor(EstimatePermission::class)]
final class EstimatePolicy implements FiltersAccessQueries
{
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

        return AccessPredicate::policyResult(match ($request->permission()->local()) {
            EstimatePermission::ViewAny->value => $this->viewAny($user),
            EstimatePermission::View->value => $this->view($user),
            EstimatePermission::Create->value => $this->create($user),
            EstimatePermission::Update->value => $this->update($user),
            EstimatePermission::Delete->value => $this->delete($user),
            EstimatePermission::Restore->value => $this->restore($user),
            EstimatePermission::ForceDelete->value => $this->forceDelete($user),
            EstimatePermission::Replicate->value => $this->replicate($user),
            EstimatePermission::Reorder->value => $this->reorder($user),
            default => false,
        });
    }

    #[Decides(EstimatePermission::ViewAny)]
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::ViewAny);
    }

    #[Decides(EstimatePermission::View)]
    public function view(User $user, ?Model $record = null): bool
    {
        return $user->hasPermission(EstimatePermission::View);
    }

    #[Decides(EstimatePermission::Create)]
    public function create(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::Create);
    }

    #[Decides(EstimatePermission::Update)]
    public function update(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Update);
    }

    #[Decides(EstimatePermission::Delete)]
    public function delete(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Delete);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    #[Decides(EstimatePermission::Restore)]
    public function restore(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Restore);
    }

    public function restoreAny(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::Restore);
    }

    #[Decides(EstimatePermission::ForceDelete)]
    public function forceDelete(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::ForceDelete);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::ForceDelete);
    }

    #[Decides(EstimatePermission::Replicate)]
    public function replicate(User $user, ?Estimate $estimate = null): bool
    {
        return $user->hasPermission(EstimatePermission::Replicate);
    }

    #[Decides(EstimatePermission::Reorder)]
    public function reorder(User $user): bool
    {
        return $user->hasPermission(EstimatePermission::Reorder);
    }
}
