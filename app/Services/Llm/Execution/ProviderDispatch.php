<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Repositories\Llm\Request\RequestRepository;
use Illuminate\Support\Facades\DB;

final readonly class ProviderDispatch
{
    public function __construct(private RequestRepository $requests) {}

    /**
     * The pinned Proxyma has no typed "dispatch window expired" signal, so a claimed send that
     * fails is always interrupted as unknown; releasing the reserve on a proved non-dispatch
     * needs that signal from Proxyma first (see QUALITY-PROPOSALS.md).
     */
    public function send(AuthorizedProviderOperation $operation, ProviderWireRequest $wire, ProviderSendGate $gate): ProviderTransportOutcome|SendClaimResult
    {
        try {
            $claim = $gate->claimSend($operation, $wire);

            return $claim->transport?->sendOnce($wire) ?? $claim;
        } catch (\Throwable $failure) {
            if (isset($claim) && $claim->transport !== null) {
                DB::transaction(fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)));
            }

            throw $failure;
        }
    }
}
