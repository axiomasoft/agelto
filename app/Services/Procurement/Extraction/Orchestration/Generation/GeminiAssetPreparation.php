<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\ProviderApiSurface;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Support\Database\TransactionGuard;
use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Providers\GeminiAssetClient;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class GeminiAssetPreparation
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private AnalysisCallCoordinator $coordinator,
        private StructuredCallExecutor $executor,
        private AnalysisProviderConnections $connections,
        private SourceCatalogRepository $targets,
        private FinancialReservationRepository $finance,
        private ?AssetRepository $assets,
        private AnalysisInputRepository $inputs,
        private GenerationSourceFiles $files,
    ) {}

    /**
     * Uploads or reuses a Gemini Files API asset (`ACTIVE` state, 48h TTL) using GA `/upload/v1/files`
     * and free Implicit Caching (-95%) ONLY — NEVER creates or refreshes `cachedContents`.
     */
    public function prepareGeminiAssets(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionContext $context,
        ?AnalysisProviderConnection $connection = null,
        bool $requirePdfMagic = false,
        ?int $sliceStart = null,
        ?int $sliceEnd = null,
    ): ?ProviderFileAsset {
        if ($llmContext->provider !== BuiltinProvider::Gemini->value) {
            return null;
        }
        if (GeminiGenerateContentClient::isGemini4($llmContext->model) && $llmContext->apiVersion !== 'v1') {
            throw new OperationDenied('gemini4_requires_ga_v1');
        }

        $blob = $this->inputs->sourceBlob($run->documentVersionId);
        if ($blob === null) {
            return null;
        }

        $mime = $this->assetMimeForFilename($blob->string('filename'));
        if ($mime === null) {
            return null;
        }
        if ($sliceStart !== null && $mime !== 'application/pdf') {
            return null;
        }

        $sizeBytes = $blob->int('size_bytes');
        if ($sizeBytes < 1 || ($sliceStart === null && $sizeBytes > ProviderCapabilities::MAX_ALLOWED_FILE_BYTES)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }

        $connection ??= $this->connections->for($llmContext);
        $uploadCapabilities = $this->geminiCapabilities($llmContext, ProviderApiSurface::GenerateContent->value);
        $assetRepo = $this->resolveAssetRepository();

        $sliceBytes = null;
        $contentHash = $blob->string('blob_hash');
        if ($sliceStart !== null && $sliceEnd !== null) {
            TransactionGuard::forbidActive('Gemini PDF slice object read');
            $deadlineAt = microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0);
            $sliceBytes = $this->files->slicePdfBytesForWindow(
                disk: $blob->string('disk'),
                objectKey: $blob->string('object_key'),
                expectedHash: $blob->string('blob_hash'),
                sliceStart: $sliceStart,
                sliceEnd: $sliceEnd,
                maxBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
                deadlineAt: $deadlineAt,
                execution: $context,
            );
            if ($sliceBytes === null) {
                return null;
            }
            $contentHash = hash('sha256', $sliceBytes);
        }

        $fileKey = new FileAssetKey($llmContext, $contentHash, $mime);

        $existing = $assetRepo->findFile($fileKey);
        if ($existing !== null && $existing->usable()) {
            return $existing;
        }

        $lease = $context->lease();
        $target = $this->targets->targetForCall(
            platformId: null,
            providerKey: $llmContext->provider,
            capability: 'provider',
            origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
        ) ?? throw new OperationDenied(OperationDenialCode::ProviderTargetMissing->value);
        $period = $connection->periodId !== ''
            ? $connection->periodId
            : $this->finance->currentPeriod(account: $llmContext->account, currency: $connection->pricing->currency);

        $gate = app()->make(
            abstract: AnalysisProviderSendGate::class,
            parameters: [
                'context' => $context,
                'runId' => $run->id,
                'target' => new ProcessUuid($target->string('id')),
                'profile' => $connection->profile,
                'urlPolicy' => $connection->urlPolicy,
                'apiKey' => $connection->credential(),
            ],
        );
        $client = new GeminiAssetClient($connection->origin);

        if ($existing !== null && $existing->state === 'PROCESSING') {
            $pollOrdinal = $this->mapping->filePollOrdinal($run->id, $lease->workId, $fileKey->hash);
            if ($pollOrdinal >= 10) {
                throw new OperationDenied(OperationDenialCode::FileAssetUnavailable->value);
            }
            $resource = 'files/'.basename($existing->uri);
            $replayIntent = $this->mapping->filePollReplayIntentId($run->id, $lease->workId, $fileKey->hash, $pollOrdinal);
            $lookupPlan = $this->assetOperationPlan($run, $llmContext, $lease, $connection, OperationPurpose::Lookup, $fileKey->hash, $replayIntent);
            $lookupWire = $client->lookup($lookupPlan, $uploadCapabilities, $fileKey, $resource);
            $refreshed = $this->executeAssetWire(
                lease: $context->lease(),
                run: $run,
                plan: $lookupPlan,
                periodId: $period,
                wire: $lookupWire,
                gate: $gate,
                pollFileKeyHash: $fileKey->hash,
                completedPollOrdinal: $pollOrdinal,
                execution: $context,
            );
            if ($refreshed->usable()) {
                return $refreshed;
            }

            throw new OperationDenied(OperationDenialCode::ProviderFileProcessing->value, retryAfterSeconds: 3);
        }

        if ($sliceBytes === null) {
            TransactionGuard::forbidActive('Gemini Files API object read');
            $disk = $blob->string('disk');
            $objectKey = $blob->string('object_key');
            $sliceBytes = $this->files->streamVerifiedBlobBytes(
                disk: $disk,
                objectKey: $objectKey,
                expectedHash: $blob->string('blob_hash'),
                requirePdfMagic: $requirePdfMagic && $mime === 'application/pdf',
                execution: $context,
            );
            if ($sliceBytes === null) {
                return null;
            }
        }

        $uploadPlan = $this->assetOperationPlan($run, $llmContext, $lease, $connection, OperationPurpose::FileUpload, $fileKey->hash);
        $uploadWire = $client->upload($uploadPlan, $uploadCapabilities, $fileKey, $sliceBytes);
        $stored = $this->executeAssetWire(
            lease: $context->lease(),
            run: $run,
            plan: $uploadPlan,
            periodId: $period,
            wire: $uploadWire,
            gate: $gate,
            pollFileKeyHash: $fileKey->hash,
            completedPollOrdinal: null,
            execution: $context,
        );
        if ($stored->usable()) {
            return $stored;
        }
        if ($stored->state === 'PROCESSING') {
            throw new OperationDenied(OperationDenialCode::ProviderFileProcessing->value, retryAfterSeconds: 3);
        }

        throw new OperationDenied(OperationDenialCode::FileAssetUnavailable->value);
    }

    private function executeAssetWire(
        ExecutionLease $lease,
        AnalysisRunSnapshot $run,
        ProviderOperationPlan $plan,
        string $periodId,
        ProviderWireRequest $wire,
        AnalysisProviderSendGate $gate,
        string $pollFileKeyHash,
        ?int $completedPollOrdinal,
        ?ExecutionContext $execution = null,
    ): ProviderFileAsset {
        $operation = $this->coordinator->authorize(
            lease: $lease,
            runId: $run->id,
            plan: $plan,
            periodId: $periodId,
            wire: $wire,
            execution: $execution,
        );
        $executionResult = $this->executor->execute(operation: $operation, wire: $wire, gate: $gate, deferAssetRestore: true);
        $call = $this->requests->get($operation->physicalCallId);
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            if ($executionResult instanceof SendClaimResult) {
                throw new AnalysisSendDenied($executionResult);
            }

            throw new OperationDenied(OperationDenialCode::ProviderSendNotSent->value, retryAfterSeconds: $receipt?->assessment->retryAfterSeconds);
        }

        $asset = $this->coordinator->settleFileAssetOperation(
            lease: $execution?->lease() ?? $lease,
            call: $call,
            receipt: $receipt,
            assetManager: app(ProviderAssetManager::class),
            runId: $run->id,
            pollFileKeyHash: $pollFileKeyHash,
            completedPollOrdinal: $completedPollOrdinal,
            execution: $execution,
        );
        if (! $asset instanceof ProviderFileAsset) {
            throw new OperationDenied(OperationDenialCode::FileAssetUnavailable->value);
        }

        return $asset;
    }

    private function assetOperationPlan(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionLease $lease,
        AnalysisProviderConnection $connection,
        OperationPurpose $purpose,
        string $inputHash,
        ?string $replayIntentOverride = null,
    ): ProviderOperationPlan {
        $pinnedMaxOutput = is_int($llmContext->options['max_output_tokens'] ?? null)
            ? max(4096, $llmContext->options['max_output_tokens'])
            : 4096;
        $pricing = new PricingSnapshot(
            currency: $connection->pricing->currency,
            version: $connection->pricing->version,
            purpose: $purpose,
            inputMaxTokens: 0,
            outputMaxTokens: max($pinnedMaxOutput, $connection->pricing->outputMaxTokens),
            thinkingMaxTokens: 0,
            thinkingIncludedInOutput: true,
            inputPerMillion: 0,
            outputPerMillion: 0,
            thinkingPerMillion: 0,
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'gemini4:files_api_free_storage',
            validUntil: $connection->pricing->validUntil,
        );

        return new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $inputHash,
                purpose: $purpose,
                semanticReaskOrdinal: 0,
                replayIntentId: $replayIntentOverride ?? $this->mapping->effectiveReplayIntentId($run->id, $lease->workId),
            ),
            context: $llmContext,
            pricing: $pricing,
            consumerCorrelationId: $lease->workId->value->value,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );
    }

    public function geminiCapabilities(PinnedLlmContext $context, string $apiSurface): ProviderCapabilities
    {
        return new ProviderCapabilities(
            context: $context,
            apiSurface: $apiSurface,
            version: 'catalog/2',
            validUntil: gmdate('c', time() + 86400),
            files: true,
            explicitCache: false,
            implicitCache: true,
            minimumCacheTokens: 4096,
            maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
            maximumTtlSeconds: 172800,
            evidence: 'gemini4:files_api_implicit_only',
        );
    }

    private function assetMimeForFilename(string $filename): ?string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            default => null,
        };
    }

    private function resolveAssetRepository(): AssetRepository
    {
        return $this->assets ?? new AssetRepository($this->requests);
    }
}
