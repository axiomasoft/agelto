<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\InteractionScope;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ProviderApiSurface;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

final readonly class GeminiInteractions
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private StructuredCallExecutor $executor,
        private AnalysisCatalogRepository $catalog,
    ) {}

    /**
     * @return ?array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int}
     */
    public function continuationForReceipt(
        AnalysisRunSnapshot $run,
        VerifiedReceipt $receipt,
        WorkId $workId,
        TaskPurpose $purpose,
    ): ?array {
        if ($purpose === TaskPurpose::Screening) {
            return null;
        }
        $context = $receipt->call->context;
        if ($context->provider !== BuiltinProvider::Gemini->value || ($context->options['api_surface'] ?? null) !== ProviderApiSurface::Interactions->value) {
            return null;
        }

        $physicalCallId = $receipt->call->authorization->physicalCallId;
        $record = $this->mapping->callInteraction($physicalCallId);
        if ($record === null) {
            $this->restoreInteractionFromReceipt($run, $context, $workId, $purpose, $receipt);
            $record = $this->mapping->callInteraction($physicalCallId);
        }
        if ($record === null) {
            return null;
        }

        return [
            'account' => $record['account'],
            'catalog_account_id' => $record['catalog_account_id'],
            'model' => $record['model'],
            'predecessor_id' => $record['predecessor_id'],
            'interaction_id' => $record['interaction_id'],
            'document_bearing' => $record['document_bearing'],
            'scope' => $record['scope'],
            'used_tokens' => $record['used_tokens'],
        ];
    }

    /**
     * @return array{interaction_id: ?string, used_tokens: ?int}
     */
    public function resolveScopedPredecessorInteraction(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionLease $lease,
        TaskPurpose $purpose,
    ): array {
        $stageProgress = $lease->checkpoint?->stageProgress;
        $checkpointContinuation = match (true) {
            $stageProgress instanceof ScreeningProgress => $stageProgress->geminiContinuation,
            $stageProgress instanceof ExtractionProgress => $stageProgress->geminiContinuation,
            default => null,
        };
        $expectedScope = $purpose === TaskPurpose::Discovery ? InteractionScope::discovery()->value : InteractionScope::work($lease->workId)->value;
        if (is_array($checkpointContinuation)
            && $checkpointContinuation['document_bearing'] === true
            && $checkpointContinuation['account'] === $llmContext->account
            && ($checkpointContinuation['catalog_account_id'] ?? null) === $llmContext->catalogAccountId
            && $checkpointContinuation['model'] === $llmContext->model
            && $checkpointContinuation['scope'] === $expectedScope
            && $checkpointContinuation['interaction_id'] !== '') {
            return [
                'interaction_id' => $checkpointContinuation['interaction_id'],
                'used_tokens' => is_int($checkpointContinuation['used_tokens'] ?? null)
                    ? $checkpointContinuation['used_tokens']
                    : null,
            ];
        }

        $record = $this->mapping->interactionRecord(
            runId: $run->id,
            account: $llmContext->account,
            model: $llmContext->model,
            scope: $expectedScope,
            catalogAccountId: $llmContext->catalogAccountId,
        );
        if ($record === null && $purpose !== TaskPurpose::Discovery) {
            $record = $this->mapping->interactionRecord(
                runId: $run->id,
                account: $llmContext->account,
                model: $llmContext->model,
                scope: InteractionScope::discovery()->value,
                catalogAccountId: $llmContext->catalogAccountId,
            );
        }

        return [
            'interaction_id' => $record['interaction_id'] ?? null,
            'used_tokens' => $record['used_tokens'] ?? null,
        ];
    }

    public function restoreInteractionFromReceipt(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        WorkId $workId,
        TaskPurpose $purpose,
        VerifiedReceipt $receipt,
    ): void {
        try {
            $physicalCallId = $receipt->call->authorization->physicalCallId;
            if ($this->mapping->callInteraction($physicalCallId) !== null) {
                return;
            }
            $decoded = $this->executor->decodeGeneration($receipt);
            if ($decoded->interactionId === null) {
                return;
            }
            $scope = $purpose === TaskPurpose::Discovery ? InteractionScope::discovery()->value : InteractionScope::work($workId)->value;
            $predecessorId = $this->extractPredecessorFromCallWire($physicalCallId);
            if ($predecessorId === null) {
                $acceptedPredecessor = $this->mapping->interactionRecord(
                    runId: $run->id,
                    account: $llmContext->account,
                    model: $llmContext->model,
                    scope: $scope,
                    catalogAccountId: $llmContext->catalogAccountId,
                );
                if ($acceptedPredecessor === null && $purpose !== TaskPurpose::Discovery) {
                    $acceptedPredecessor = $this->mapping->interactionRecord(
                        runId: $run->id,
                        account: $llmContext->account,
                        model: $llmContext->model,
                        scope: InteractionScope::discovery()->value,
                        catalogAccountId: $llmContext->catalogAccountId,
                    );
                }
                $predecessorId = $acceptedPredecessor['interaction_id'] ?? null;
                if ($predecessorId === $decoded->interactionId) {
                    $predecessorId = null;
                }
            }
            $this->mapping->storeCallInteraction(
                physicalCallId: $physicalCallId,
                runId: $run->id,
                interactionId: $decoded->interactionId,
                account: $llmContext->account,
                catalogAccountId: $llmContext->catalogAccountId,
                model: $llmContext->model,
                predecessorId: $predecessorId,
                scope: $scope,
                documentBearing: true,
                usedTokens: $this->receiptUsedTokens($receipt),
            );
        } catch (\Throwable) {
            // Interaction ID restore from receipt is best-effort.
        }
    }

    private function extractPredecessorFromCallWire(string $physicalCallId): ?string
    {
        $row = $this->catalog->requestWire($physicalCallId);
        $rawWire = $row?->nullableString('wire_json');
        if ($rawWire === null || $rawWire === '') {
            return null;
        }
        $wire = json_decode($rawWire, true);
        if (! is_array($wire)) {
            return null;
        }
        $body = $wire['body'] ?? null;
        if (is_string($body)) {
            $decodedBody = json_decode($body, true);
            $prev = is_array($decodedBody) ? ($decodedBody['previous_interaction_id'] ?? null) : null;

            return is_string($prev) && $prev !== '' ? $prev : null;
        }

        return null;
    }

    private function receiptUsedTokens(VerifiedReceipt $receipt): ?int
    {
        $usage = $receipt->assessment->usage;
        if ($usage === null || $usage->unknown) {
            return null;
        }
        $total = $usage->uncachedInput + $usage->cachedInput + $usage->output + $usage->thinking;

        return $total > 0 ? $total : null;
    }

    public function captureInteraction(
        VerifiedReceipt $receipt,
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ?string $previousInteractionId,
        string $interactionScope,
    ): void {
        try {
            $decoded = $this->executor->decodeGeneration($receipt);
            if ($decoded->interactionId !== null) {
                $this->mapping->storeCallInteraction(
                    physicalCallId: $receipt->call->authorization->physicalCallId,
                    runId: $run->id,
                    interactionId: $decoded->interactionId,
                    account: $llmContext->account,
                    catalogAccountId: $llmContext->catalogAccountId,
                    model: $llmContext->model,
                    predecessorId: $previousInteractionId,
                    scope: $interactionScope,
                    documentBearing: true,
                    usedTokens: $this->receiptUsedTokens($receipt),
                );
            }
        } catch (\Throwable) {
            // Interaction ID capture is best-effort for multi-turn chaining; never fail a valid receipt.
        }
    }
}
