<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Enums\Llm\ProviderSendDenial;
use App\Repositories\Llm\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\DispatchWindowExpired;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class ProviderDispatch
{
    public function __construct(private RequestRepository $requests) {}

    public function send(AuthorizedProviderOperation $operation, ProviderWireRequest $wire, ProviderSendGate $gate): ProviderTransportOutcome|SendClaimResult
    {
        try {
            $claim = $gate->claimSend($operation, $wire);

            return $claim->transport?->sendOnce($wire) ?? $claim;
        } catch (DispatchWindowExpired $expired) {
            return DB::transaction(function () use ($operation, $expired): SendClaimResult {
                $id = $operation->physicalCallId;
                $call = $this->requests->get($id);
                $proved = $call->authorization == $operation && $call->claimed && $expired->physicalAttemptId->value === $id
                    && DB::table(PackageSchema::tables()['attempts'])
                        ->where('operation_id', $id)->where('physical_attempt_id', $id)
                        ->where('dispatch_outcome', 'not_dispatched')->whereNotNull('dispatch_refused_at')->exists();
                $this->requests->interruptLocked($call, provedNotSent: $proved);

                return new SendClaimResult(null, $proved ? ProviderSendDenial::Dependency : ProviderSendDenial::PolicyReview);
            });
        } catch (\Throwable $failure) {
            if (isset($claim) && $claim->transport !== null) {
                DB::transaction(fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)));
            }

            throw $failure;
        }
    }
}
