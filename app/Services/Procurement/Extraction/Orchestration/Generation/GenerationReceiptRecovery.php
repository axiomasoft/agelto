<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class GenerationReceiptRecovery
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private GenerationFailureHandler $failures,
    ) {}

    private function assertPinnedReceiptMatches(ProviderRecoveryPlan|NoProviderRecovery|null $pinned, ProviderCall $call, VerifiedReceipt $receipt): void
    {
        if (! $pinned instanceof ProviderRecoveryPlan) {
            return;
        }
        if ($pinned->physicalCallId->value !== $call->authorization->physicalCallId
            || $pinned->logicalRequestId->value !== $call->authorization->logicalRequestId
            || $pinned->requestEpoch !== $call->authorization->requestEpoch
            || $pinned->receipt?->sha256->hex !== $receipt->hash
            || $pinned->receipt->id->value !== $call->receiptId
            || $pinned->receipt->disk !== $call->receiptDisk
            || $pinned->receipt->key !== $call->receiptUploadKey) {
            throw new OperationDenied('pinned_receipt_drift');
        }
    }

    public function recoveredReceipt(AnalysisRunSnapshot $run, ContentHash $inputHash, ExecutionLease $lease, TaskPurpose $purpose, ?ExecutionContext $execution = null, TaskPurpose|string|null $contextScope = null): ?VerifiedReceipt
    {
        $pinned = $lease->checkpoint?->providerRecoveryPlan;
        $mapping = $this->mapping->active($lease->workId);
        if ($pinned instanceof ProviderRecoveryPlan && $pinned->mode !== ProviderRecoveryMode::ResumeFromReceipt
            && $pinned->mode !== ProviderRecoveryMode::KnownRetryEligible) {
            throw new OperationDenied('non_generation_recovery');
        }
        if ($mapping !== null) {
            $call = $this->requests->get($mapping->physicalCallId);
            $expectedLlm = $this->mapping->effectiveContext($run, $lease->workId, $contextScope ?? $purpose);
            if ($mapping->analysisRunId->value !== $run->id->value || $mapping->expectedWorkInputHash->hex !== $lease->inputHash->hex
                || $call->recipeHash !== $run->recipe->hash->hex || $call->context != $expectedLlm
                || $call->inputHash !== $inputHash->hex || $call->purpose !== OperationPurpose::Generate) {
                throw new OperationDenied(OperationDenialCode::ProviderReceiptIdentityDrift->value);
            }
            $receipt = $this->receipts->inspect($call);
            if ($receipt !== null && $receipt->assessment->outcome === ReceiptOutcome::Success) {
                $this->assertPinnedReceiptMatches($pinned, $call, $receipt);

                return $receipt;
            }
            if ($receipt !== null && $receipt->assessment->outcome === ReceiptOutcome::BilledError) {
                $this->assertPinnedReceiptMatches($pinned, $call, $receipt);
                $this->failures->handleNonSuccessReceipt(
                    llmContext: $expectedLlm,
                    purpose: $purpose,
                    run: $run,
                    lease: $lease,
                    call: $call,
                    receipt: $receipt,
                    claimResult: null,
                    headers: [],
                    execution: $execution,
                );
            }
            if ($call->claimed && ! in_array($call->outcome, ['not_sent', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable'], true)) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
        } elseif ($pinned instanceof ProviderRecoveryPlan) {
            throw new OperationDenied('pinned_mapping_missing');
        }

        return null;
    }
}
