<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Requests;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\Execution\RuntimeNamespace;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Errors\OperationDenied;

final readonly class AnalysisRoutingStateRepository
{
    private const string ROUTING_INPUTS_GROUP = RuntimeNamespace::LlmDocRoutingInputs->value;

    private const string EXTRACTION_CONTEXT_GROUP = RuntimeNamespace::LlmRunExtractionContext->value;

    private const string COLUMN_MAPPER_CONTEXT_GROUP = RuntimeNamespace::LlmRunColumnMapperContext->value;

    private const string FAILOVER_STATE_GROUP = RuntimeNamespace::LlmWorkFailover->value;

    private const string CAPACITY_RETRY_EPOCH_GROUP = RuntimeNamespace::LlmWorkCapacityEpoch->value;

    private const string ESCALATED_CONTEXT_GROUP = RuntimeNamespace::LlmWorkEscalatedContext->value;

    public function __construct(
        private PipelineRunStateRepository $runStates,
    ) {}

    public function storeDocumentRoutingInputs(int $documentVersionId, TargetSelectionRequest $request): void
    {
        $now = now();
        $payload = json_encode([
            'doc_type' => $request->docType,
            'tier' => $request->tierValue,
            'requires_raw_pdf_vision' => $request->requiresRawPdfVision,
            'page_count' => $request->pageCount,
            'is_scanned' => $request->isScanned,
            'estimated_input_tokens' => $request->estimatedInputTokens,
            'expected_prefix_reuses' => $request->expectedPrefixReuses,
            'preferred_mode' => $request->preferredMode,
        ], JSON_THROW_ON_ERROR);

        $this->runStates->putDocumentVersionState($documentVersionId, self::ROUTING_INPUTS_GROUP, $payload, at: $now);
    }

    /**
     * @return ?array{
     *   doc_type: string,
     *   tier: ComplexityTier,
     *   requires_raw_pdf_vision: bool,
     *   page_count: int,
     *   is_scanned: bool,
     *   estimated_input_tokens: int,
     *   expected_prefix_reuses: int,
     *   preferred_mode: ?string,
     * }
     */
    public function readDocumentRoutingInputs(int $documentVersionId): ?array
    {
        $raw = $this->runStates->getDocumentVersionState($documentVersionId, self::ROUTING_INPUTS_GROUP);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        $rawTier = $decoded['tier'] ?? null;
        $rawPages = $decoded['page_count'] ?? null;
        $rawInputTokens = $decoded['estimated_input_tokens'] ?? null;
        $rawPrefixReuses = $decoded['expected_prefix_reuses'] ?? null;

        return [
            'doc_type' => is_string($decoded['doc_type'] ?? null) && $decoded['doc_type'] !== '' ? $decoded['doc_type'] : 'any',
            'tier' => is_string($rawTier) ? (ComplexityTier::tryFrom($rawTier) ?? ComplexityTier::Triage) : ComplexityTier::Triage,
            'requires_raw_pdf_vision' => (bool) ($decoded['requires_raw_pdf_vision'] ?? false),
            'page_count' => is_int($rawPages) || is_numeric($rawPages) ? max(1, (int) $rawPages) : 1,
            'is_scanned' => (bool) ($decoded['is_scanned'] ?? false),
            'estimated_input_tokens' => is_int($rawInputTokens) || is_numeric($rawInputTokens) ? max(0, (int) $rawInputTokens) : 0,
            'expected_prefix_reuses' => is_int($rawPrefixReuses) || is_numeric($rawPrefixReuses) ? max(0, (int) $rawPrefixReuses) : 0,
            'preferred_mode' => is_string($decoded['preferred_mode'] ?? null) ? $decoded['preferred_mode'] : null,
        ];
    }

    /**
     * @param  list<string>  $excludedAccountIds
     */
    public function persistFailoverState(
        WorkId $workId,
        PinnedLlmContext $context,
        int $hopCount,
        array $excludedAccountIds,
        TaskPurpose|string|null $purpose = null,
    ): void {
        $now = now();
        $payload = json_encode([
            'context' => json_decode($context->json, true, flags: JSON_THROW_ON_ERROR),
            'hop_count' => max(0, $hopCount),
            'excluded_account_ids' => array_values(array_unique(array_map('strval', $excludedAccountIds))),
            'updated_at' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $this->runStates->putWorkState($workId->value->value, self::FAILOVER_STATE_GROUP, $payload, $this->failoverStateScope($purpose), at: $now);
    }

    /**
     * @return ?array{context: PinnedLlmContext, hop_count: int, excluded_account_ids: list<string>}
     */
    public function failoverState(WorkId $workId, TaskPurpose|string|null $purpose = null): ?array
    {
        $raw = $this->runStates->getWorkState($workId->value->value, self::FAILOVER_STATE_GROUP, $this->failoverStateScope($purpose));

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_array($decoded['context'] ?? null)) {
            return null;
        }

        $excluded = [];
        foreach ((array) ($decoded['excluded_account_ids'] ?? []) as $id) {
            if (is_string($id) && $id !== '') {
                $excluded[] = $id;
            }
        }

        $rawHopCount = $decoded['hop_count'] ?? null;

        return [
            'context' => PinnedLlmContext::restore(json_encode($decoded['context'], JSON_THROW_ON_ERROR)),
            'hop_count' => is_int($rawHopCount) || is_numeric($rawHopCount) ? max(0, (int) $rawHopCount) : 0,
            'excluded_account_ids' => array_values(array_unique($excluded)),
        ];
    }

    public function storeExtractionContext(ProcessUuid $runId, PinnedLlmContext $context): void
    {
        $this->runStates->putRunState($runId->value, self::EXTRACTION_CONTEXT_GROUP, $context->json);
    }

    public function extractionContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        $raw = $this->runStates->getRunState($runId->value, self::EXTRACTION_CONTEXT_GROUP);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return PinnedLlmContext::restore($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function effectiveInputMode(AnalysisRunSnapshot $run, ?WorkId $workId = null): AnalysisInputMode
    {
        // Транспорт больше не определяет формат результата и маршрут публикации.
        if (! $run->recipe->supportsLegacyAttachment()) {
            return AnalysisInputMode::WindowedStructured;
        }
        if ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue) {
            return AnalysisInputMode::AttachedDocumentDialogue;
        }

        $context = $workId !== null ? $this->effectiveContext($run, $workId) : ($this->extractionContext($run->id) ?? $run->recipe->llm);
        $mode = $context->options['input_mode'] ?? null;

        return is_string($mode) ? (AnalysisInputMode::tryFrom($mode) ?? $run->inputMode) : $run->inputMode;
    }

    public function storeColumnMapperContext(ProcessUuid $runId, PinnedLlmContext $context): void
    {
        $this->runStates->putRunState($runId->value, self::COLUMN_MAPPER_CONTEXT_GROUP, $context->json);
    }

    public function columnMapperContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        $raw = $this->runStates->getRunState($runId->value, self::COLUMN_MAPPER_CONTEXT_GROUP);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return PinnedLlmContext::restore($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function storeWorkEscalatedContext(WorkId $workId, string $scope, PinnedLlmContext $context): void
    {
        $this->runStates->putWorkState($workId->value->value, self::ESCALATED_CONTEXT_GROUP, $context->json, $scope);
    }

    public function workEscalatedContext(WorkId $workId, string $scope): ?PinnedLlmContext
    {
        $raw = $this->runStates->getWorkState($workId->value->value, self::ESCALATED_CONTEXT_GROUP, $scope);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return PinnedLlmContext::restore($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function effectiveContext(AnalysisRunSnapshot $run, ?WorkId $workId, TaskPurpose|string|null $purpose = null): PinnedLlmContext
    {
        if ($purpose === TaskPurpose::ColumnMapper || $purpose === TaskPurpose::ColumnMapper->value) {
            if ($workId !== null && ($mapperFailover = $this->failoverState($workId, TaskPurpose::ColumnMapper)) !== null) {
                return $mapperFailover['context'];
            }

            if (($mapper = $this->columnMapperContext($run->id)) !== null) {
                return $mapper;
            }

            throw new OperationDenied('column_mapper_context_missing');
        }

        if ($workId === null) {
            return $run->recipe->llm;
        }

        if (($failover = $this->failoverState($workId, $purpose)) !== null) {
            return $failover['context'];
        }

        $scope = $this->failoverStateScope($purpose);
        if (in_array($scope, [FailoverScope::ScreeningSecondOpinion->value, FailoverScope::ExtractionSecondOpinion->value, FailoverScope::ExtractionRepair->value], true)) {
            if (($escalated = $this->workEscalatedContext($workId, $scope)) !== null) {
                return $escalated;
            }
            if ($scope === FailoverScope::ScreeningSecondOpinion->value) {
                throw new OperationDenied('second_opinion_context_missing');
            }
        }

        if ($this->isExtractionWork($workId) && ($resolved = $this->extractionContext($run->id)) !== null) {
            return $resolved;
        }

        return $run->recipe->llm;
    }

    private function failoverStateScope(TaskPurpose|string|null $purpose = null): string
    {
        return match ($purpose) {
            TaskPurpose::ColumnMapper, TaskPurpose::ColumnMapper->value => FailoverScope::ColumnMapper->value,
            EscalatedPurpose::ScreeningSecondOpinion->value,
            FailoverScope::ScreeningSecondOpinion->value => FailoverScope::ScreeningSecondOpinion->value,
            EscalatedPurpose::ExtractionSecondOpinion->value,
            FailoverScope::ExtractionSecondOpinion->value => FailoverScope::ExtractionSecondOpinion->value,
            EscalatedPurpose::ExtractionRepairEscalated->value, FailoverScope::ExtractionRepair->value => FailoverScope::ExtractionRepair->value,
            default => '',
        };
    }

    private function isExtractionWork(WorkId $workId): bool
    {
        return LedgerRow::one(
            "SELECT 1 AS ok FROM prc_process_work WHERE id = ? AND stage = 'extraction' LIMIT 1",
            [$workId->value->value],
        ) !== null;
    }

    public function capacityRetryEpoch(WorkId $workId, TaskPurpose|string|null $purpose = null): int
    {
        $raw = $this->runStates->getWorkState($workId->value->value, self::CAPACITY_RETRY_EPOCH_GROUP, $this->failoverStateScope($purpose));
        if (! is_string($raw) || $raw === '') {
            return 0;
        }

        $decoded = json_decode($raw, true);
        $epoch = is_array($decoded) ? ($decoded['epoch'] ?? 0) : 0;

        return is_int($epoch) && $epoch >= 0 ? $epoch : 0;
    }

    public function advanceCapacityRetryEpoch(WorkId $workId, TaskPurpose|string|null $purpose = null): int
    {
        $next = $this->capacityRetryEpoch($workId, $purpose) + 1;
        $now = now();
        $this->runStates->putWorkState(
            $workId->value->value,
            self::CAPACITY_RETRY_EPOCH_GROUP,
            json_encode(['epoch' => $next, 'updated_at' => $now->toIso8601String()], JSON_THROW_ON_ERROR),
            $this->failoverStateScope($purpose),
            at: $now,
        );

        return $next;
    }

    public function effectiveReplayIntentId(ProcessUuid $runId, WorkId $workId, TaskPurpose|string|null $purpose = null): string
    {
        $scope = $this->failoverStateScope($purpose);
        $failover = $this->failoverState($workId, $purpose);
        if ($failover === null || $failover['hop_count'] <= 0) {
            $base = in_array($scope, [FailoverScope::ScreeningSecondOpinion->value, FailoverScope::ExtractionSecondOpinion->value, FailoverScope::ExtractionRepair->value], true)
                ? ProcessUuid::derived('escalated:'.$runId->value.':'.$workId->value->value.':'.$scope)->value
                : $runId->value;
        } else {
            $suffix = $scope !== ''
                ? ':'.$scope
                : '';

            $base = ProcessUuid::derived('failover:'.$runId->value.':'.$workId->value->value.$suffix.':'.$failover['hop_count'])->value;
        }

        $capacityEpoch = $this->capacityRetryEpoch($workId, $purpose);
        if ($capacityEpoch > 0) {
            return ProcessUuid::derived('capacity:'.$base.':'.$capacityEpoch)->value;
        }

        return $base;
    }
}
