<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Network;

use App\Dto\Procurement\Network\AdapterValidation\AdapterContractRef;
use App\Dto\Procurement\Network\Control\NetworkChangeResult;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Repositories\Procurement\Network\AdapterHealthRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ResetAdapterHealth
{
    public function __construct(private AdapterHealthRepository $adapters, private ProcessTransaction $transaction) {}

    public function execute(User $actor, AdapterContractRef $contract, int $expectedVersion, string $reason): NetworkChangeResult
    {
        if (! $actor->hasPermission(permission: ProcessControlPermission::ValidateAdapter, panelId: 'admin')) {
            throw new AuthorizationException('Adapter recovery is not permitted.');
        }

        return $this->transaction->run(fn (): NetworkChangeResult => $this->adapters->reset($contract, $expectedVersion, $actor->id, $reason));
    }
}
