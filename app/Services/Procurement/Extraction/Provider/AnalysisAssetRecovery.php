<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\RecoveredProviderAsset;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\FileAssetState;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

/** Asset recovery is a progress commit, never a model response or a new provider authorization. */
final readonly class AnalysisAssetRecovery
{
    public function __construct(private AnalysisRequestRepository $mapping, private RequestRepository $requests,
        private ReceiptStore $receipts, private ProviderAssetManager $assets) {}

    public function inspect(AnalysisRunSnapshot $run, ExecutionContext $context): ?RecoveredProviderAsset
    {
        $lease = $context->lease();
        $plan = $lease->checkpoint?->providerRecoveryPlan;
        if (! $plan instanceof ProviderRecoveryPlan || $plan->mode !== ProviderRecoveryMode::ResumeProviderAsset) {
            return null;
        }
        $mapping = $this->mapping->active($lease->workId);
        if ($mapping === null || $mapping->physicalCallId !== $plan->physicalCallId->value
            || $mapping->logicalRequestId !== $plan->logicalRequestId->value || $mapping->recipeHash->hex !== $run->recipe->hash->hex
            || $mapping->analysisRunId->value !== $run->id->value || $mapping->expectedWorkInputHash->hex !== $lease->inputHash->hex
            || $plan->recipeHash != $run->recipe->hash || $plan->expectedInputHash != $lease->inputHash) {
            throw new OperationDenied('asset_recovery_linkage_drift');
        }
        $call = $this->requests->get($plan->physicalCallId->value);
        $purpose = match ($call->purpose) {
            OperationPurpose::FileUpload => ProviderOperationPurpose::File,
            OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh, OperationPurpose::CacheStorage => ProviderOperationPurpose::Cache,
            OperationPurpose::Lookup, OperationPurpose::Delete, OperationPurpose::InputTokenCount => ProviderOperationPurpose::Lookup,
            OperationPurpose::Generate => ProviderOperationPurpose::Generation,
        };
        $expectedLlm = $this->mapping->effectiveContext($run, $lease->workId);
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null || $call->authorization->logicalRequestId !== $plan->logicalRequestId->value
            || $call->authorization->requestEpoch !== $plan->requestEpoch || $plan->purpose !== $purpose || $call->context != $expectedLlm
            || $call->recipeHash !== $run->recipe->hash->hex || $plan->receipt?->sha256->hex !== $receipt->hash
            || $plan->receipt->id->value !== $call->receiptId || $plan->receipt->disk !== $call->receiptDisk
            || $plan->receipt->key !== $call->receiptUploadKey || $plan->receipt->schemaVersion !== 1) {
            throw new OperationDenied('pinned_asset_receipt_drift');
        }

        return new RecoveredProviderAsset($receipt, $this->assets->prepareRecovery($receipt));
    }

    public function storeLocked(WorkInput $input, AnalysisRunSnapshot $run, RecoveredProviderAsset $recovery): void
    {
        CallerTransaction::require('Analysis asset recovery progress');
        $call = $recovery->receipt->call;
        $mapping = $this->mapping->physicalForInput(
            physical: $call->authorization->physicalCallId,
            run: $run,
            input: $input,
        );
        $expectedLlm = $mapping !== null ? $this->mapping->effectiveContext($run, $mapping->workId) : $run->recipe->llm;
        if ($mapping === null || $call->recipeHash !== $run->recipe->hash->hex
            || $call->context != $expectedLlm) {
            throw new OperationDenied('asset_recovery_linkage_drift');
        }
        $this->assets->restoreLocked($recovery->asset, $recovery->receipt);
        if ($recovery->asset instanceof ProviderFileAsset) {
            $fileKeyHash = $recovery->asset->key->hash;
            if ($recovery->asset->usable()) {
                $this->mapping->clearFilePollOrdinal($run->id, $mapping->workId, $fileKeyHash);
            } elseif ($recovery->asset->state === FileAssetState::Processing->value && $call->purpose === OperationPurpose::Lookup) {
                $pollOrdinal = $this->mapping->filePollOrdinal($run->id, $mapping->workId, $fileKeyHash);
                $this->mapping->advanceFilePollOrdinal($run->id, $mapping->workId, $fileKeyHash, $pollOrdinal);
            }
        }
        $this->mapping->consumeLocked(work: $mapping->workId, physical: $call->authorization->physicalCallId);
    }
}
