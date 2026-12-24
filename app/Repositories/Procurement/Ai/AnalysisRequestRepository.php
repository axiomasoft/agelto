<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRequestLink;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\ProviderReceiptState;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Ai\Requests\AnalysisRepairRepository;
use App\Repositories\Procurement\Ai\Requests\AnalysisRoutingStateRepository;
use App\Repositories\Procurement\Ai\Requests\AnalysisRunDecisionRepository;
use App\Repositories\Procurement\Ai\Requests\GeminiInteractionRepository;
use App\Repositories\Procurement\Ai\Requests\GenerationCapacityRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Support\Facades\DB;

/** Explicit active linkage, never ORDER BY latest call. Historical physical rows remain immutable. */
final class AnalysisRequestRepository
{
    private const string BUDGET_FRACTION = AnalysisRepairRepository::BUDGET_FRACTION;

    private const string WORK_LINK = "((r.run_role='".AnalysisRunRole::Default->value."' AND w.stage='".StageCode::Screening->value."' AND w.document_version_id=r.document_version_id)
        OR w.analysis_run_id=r.id OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=r.id))";

    private const string CURRENT_RUN = "(r.run_role='".AnalysisRunRole::Candidate->value."' OR (v.current_analysis_run_id=r.id AND v.analysis_generation=r.expected_analysis_generation))";

    private readonly GenerationCapacityRepository $capacity;

    private readonly AnalysisRunDecisionRepository $state;

    private readonly AnalysisRoutingStateRepository $routing;

    private readonly GeminiInteractionRepository $interactions;

    private readonly AnalysisRepairRepository $repairs;

    public function __construct(
        private readonly ProcessPayloadCodec $codec,
        PipelineRunStateRepository $runStates = new PipelineRunStateRepository,
    ) {
        $this->capacity = new GenerationCapacityRepository;
        $this->state = new AnalysisRunDecisionRepository($runStates);
        $this->routing = new AnalysisRoutingStateRepository($runStates);
        $this->interactions = new GeminiInteractionRepository($runStates);
        $this->repairs = new AnalysisRepairRepository($runStates);
    }

    public function linkLocked(ExecutionLease $lease, ProcessUuid $run, AuthorizedProviderOperation $operation, ProcessUuid $linkId): void
    {
        CallerTransaction::require('Analysis request linking');
        $inserted = DB::affectingStatement('INSERT INTO prc_analysis_llm_requests(id,analysis_run_id,work_id,attempt_id,logical_request_id,physical_call_id,expected_input_hash,recipe_hash)
            SELECT ?,r.id,w.id,a.id,c.logical_request_id,c.physical_call_id,w.input_hash,r.recipe_hash
            FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_documents d ON d.id=v.document_id JOIN prc_process_work w ON
                '.self::WORK_LINK."
            JOIN prc_process_attempts a ON a.work_id=w.id JOIN llm_provider_calls c ON c.owner_attempt_id=a.id
            JOIN llm_provider_requests q ON q.logical_request_id=c.logical_request_id
            WHERE r.id=? AND w.id=? AND a.id=? AND a.generation=? AND c.physical_call_id=? AND c.owner_work_generation=a.generation
              AND w.input_hash=decode(?,'hex') AND q.recipe_hash=r.recipe_hash
              AND d.current_version_id=v.id AND d.head_generation=r.expected_document_head_generation
              AND ".self::CURRENT_RUN.'
            ON CONFLICT(physical_call_id) DO UPDATE SET recovery_active=prc_analysis_llm_requests.recovery_active
            WHERE prc_analysis_llm_requests.analysis_run_id=excluded.analysis_run_id AND prc_analysis_llm_requests.work_id=excluded.work_id
                AND prc_analysis_llm_requests.attempt_id=excluded.attempt_id AND prc_analysis_llm_requests.recovery_active', [
            $linkId->value, $run->value, $lease->workId->value->value, $lease->attemptId->value, $lease->generation, $operation->physicalCallId, $lease->inputHash->hex,
        ]);
        if ($inserted !== 1) {
            throw new \LogicException('Exact analysis/work/attempt/request linkage mismatch.');
        }
    }

    public function active(WorkId $work): ?AnalysisRequestLink
    {
        $row = LedgerRow::one("SELECT *,encode(expected_input_hash,'hex') AS input_hex,encode(recipe_hash,'hex') AS recipe_hex
            FROM prc_analysis_llm_requests WHERE work_id=? AND recovery_active", [$work->value->value]);

        return $row === null ? null : $this->link($row);
    }

    public function findPhysical(string $physical): ?AnalysisRequestLink
    {
        $row = LedgerRow::one("SELECT *,encode(expected_input_hash,'hex') AS input_hex,encode(recipe_hash,'hex') AS recipe_hex
            FROM prc_analysis_llm_requests WHERE physical_call_id=?", [$physical]);

        return $row === null ? null : $this->link($row);
    }

    public function physical(string $physical): AnalysisRequestLink
    {
        return $this->findPhysical($physical) ?? throw new \LogicException('Missing exact analysis provider mapping.');
    }

    /** Missing physical identity is an invariant failure; a different immutable input is not a match. */
    public function physicalForInput(string $physical, AnalysisRunSnapshot $run, WorkInput $input): ?AnalysisRequestLink
    {
        $link = $this->physical($physical);
        $inputHash = WorkStoreRepository::inputHash($this->codec->encodeInput($input)->json ?? '');
        if ($link->analysisRunId != $run->id || $link->expectedWorkInputHash != $inputHash || $link->recipeHash != $run->recipe->hash) {
            return null;
        }

        return $link;
    }

    /** Rechecked while the joint owner holds document/version subjects; no latest-call heuristic. */
    public function current(string $physical): bool
    {
        return LedgerRow::one('SELECT 1 AS current FROM prc_analysis_llm_requests m
            JOIN prc_analysis_runs r ON r.id=m.analysis_run_id JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_documents d ON d.id=v.document_id
            JOIN prc_process_work w ON w.id=m.work_id AND w.input_hash=m.expected_input_hash AND '.self::WORK_LINK.'
            JOIN prc_process_attempts a ON a.id=m.attempt_id AND a.work_id=w.id
            JOIN llm_provider_calls c ON c.physical_call_id=m.physical_call_id AND c.owner_attempt_id=a.id AND c.owner_work_generation=a.generation
            WHERE m.physical_call_id=? AND m.recovery_active AND m.recipe_hash=r.recipe_hash
              AND d.current_version_id=v.id AND d.head_generation=r.expected_document_head_generation
              AND '.self::CURRENT_RUN, [$physical]) !== null;
    }

    /** Counts attempted non-capacity generation calls for a work item and logical input across retries and failover hops. */
    public function countAttemptedGenerationCalls(WorkId $workId, string $inputHashHex, string $logicalRequestId): int
    {
        return $this->capacity->countAttemptedGenerationCalls($workId, $inputHashHex, $logicalRequestId);
    }

    public function logicalRequestIdForKey(string $logicalKeyHex): ?string
    {
        return $this->capacity->logicalRequestIdForKey($logicalKeyHex);
    }

    /**
     * @return array{spent_attempts: int, max_physical_attempts: int, has_capacity_rejection: bool, last_capacity_code: ?string}
     */
    public function logicalRequestCapacityState(string $logicalRequestId): array
    {
        return $this->capacity->logicalRequestCapacityState($logicalRequestId);
    }

    /** Caller has committed the associated chunk/progress or explicit next workflow step. */
    public function consumeLocked(WorkId $work, string $physical): void
    {
        CallerTransaction::require('Analysis provider recovery consumption');
        if (DB::update('UPDATE prc_analysis_llm_requests SET recovery_active=false WHERE work_id=? AND physical_call_id=? AND recovery_active', [$work->value->value, $physical]) !== 1) {
            throw new \LogicException('Provider directive consumption conflict.');
        }
    }

    public function storeDocumentRoutingInputs(int $documentVersionId, TargetSelectionRequest $request): void
    {
        $this->routing->storeDocumentRoutingInputs($documentVersionId, $request);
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
        return $this->routing->readDocumentRoutingInputs($documentVersionId);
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
        $this->routing->persistFailoverState($workId, $context, $hopCount, $excludedAccountIds, $purpose);
    }

    /**
     * @return ?array{context: PinnedLlmContext, hop_count: int, excluded_account_ids: list<string>}
     */
    public function failoverState(WorkId $workId, TaskPurpose|string|null $purpose = null): ?array
    {
        return $this->routing->failoverState($workId, $purpose);
    }

    public function storeExtractionContext(ProcessUuid $runId, PinnedLlmContext $context): void
    {
        $this->routing->storeExtractionContext($runId, $context);
    }

    public function extractionContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        return $this->routing->extractionContext($runId);
    }

    public function storeCallInteraction(
        string $physicalCallId,
        ProcessUuid $runId,
        string $interactionId,
        string $account,
        ?string $catalogAccountId,
        string $model,
        ?string $predecessorId,
        string $scope,
        bool $documentBearing = true,
        ?int $usedTokens = null,
    ): void {
        $this->interactions->storeCallInteraction(
            $physicalCallId,
            $runId,
            $interactionId,
            $account,
            $catalogAccountId,
            $model,
            $predecessorId,
            $scope,
            $documentBearing,
            $usedTokens,
        );
    }

    /**
     * @return ?array{
     *     run_id: string,
     *     physical_call_id: string,
     *     account: string,
     *     catalog_account_id: ?string,
     *     model: string,
     *     scope: string,
     *     predecessor_id: ?string,
     *     interaction_id: string,
     *     document_bearing: bool,
     *     used_tokens: ?int
     * }
     */
    public function callInteraction(string $physicalCallId): ?array
    {
        return $this->interactions->callInteraction($physicalCallId);
    }

    public function storeInteractionId(
        ProcessUuid $runId,
        string $interactionId,
        ?string $account = null,
        ?string $model = null,
        ?WorkId $workId = null,
        ?string $predecessorId = null,
        bool $documentBearing = true,
        ?string $scopeOverride = null,
        ?string $catalogAccountId = null,
        ?int $usedTokens = null,
    ): void {
        $this->interactions->storeInteractionId(
            $runId,
            $interactionId,
            $account,
            $model,
            $workId,
            $predecessorId,
            $documentBearing,
            $scopeOverride,
            $catalogAccountId,
            $usedTokens,
        );
    }

    public function storeInteractionCheckpointLocked(
        ProcessUuid $runId,
        string $interactionId,
        string $account,
        string $model,
        ?string $predecessorId,
        string $scope,
        bool $documentBearing = true,
        ?string $catalogAccountId = null,
        ?int $usedTokens = null,
    ): void {
        $this->interactions->storeInteractionCheckpointLocked(
            $runId,
            $interactionId,
            $account,
            $model,
            $predecessorId,
            $scope,
            $documentBearing,
            $catalogAccountId,
            $usedTokens,
        );
    }

    public function interactionId(
        ProcessUuid $runId,
        ?string $account = null,
        ?string $model = null,
        ?WorkId $workId = null,
        ?string $catalogAccountId = null,
    ): ?string {
        return $this->interactions->interactionId($runId, $account, $model, $workId, $catalogAccountId);
    }

    /**
     * @return ?array{run_id: ?string, account: string, catalog_account_id: ?string, model: string, scope: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, used_tokens: ?int}
     */
    public function interactionRecord(ProcessUuid $runId, string $account, string $model, string $scope, ?string $catalogAccountId = null): ?array
    {
        return $this->interactions->interactionRecord($runId, $account, $model, $scope, $catalogAccountId);
    }

    public function filePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): int
    {
        return $this->interactions->filePollOrdinal($runId, $workId, $fileKeyHash);
    }

    public function advanceFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $completedOrdinal): void
    {
        $this->interactions->advanceFilePollOrdinal($runId, $workId, $fileKeyHash, $completedOrdinal);
    }

    public function clearFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): void
    {
        $this->interactions->clearFilePollOrdinal($runId, $workId, $fileKeyHash);
    }

    public function filePollReplayIntentId(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $ordinal): string
    {
        return $this->interactions->filePollReplayIntentId($runId, $workId, $fileKeyHash, $ordinal);
    }

    public function isAuthorizedFilePollReplayIntent(ProcessUuid $runId, WorkId $workId, RequestIdentity $identity): bool
    {
        return $this->interactions->isAuthorizedFilePollReplayIntent($runId, $workId, $identity);
    }

    public function effectiveInputMode(AnalysisRunSnapshot $run, ?WorkId $workId = null): AnalysisInputMode
    {
        return $this->routing->effectiveInputMode($run, $workId);
    }

    public function storeColumnMapperContext(ProcessUuid $runId, PinnedLlmContext $context): void
    {
        $this->routing->storeColumnMapperContext($runId, $context);
    }

    public function columnMapperContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        return $this->routing->columnMapperContext($runId);
    }

    public function storeWorkEscalatedContext(WorkId $workId, string $scope, PinnedLlmContext $context): void
    {
        $this->routing->storeWorkEscalatedContext($workId, $scope, $context);
    }

    public function workEscalatedContext(WorkId $workId, string $scope): ?PinnedLlmContext
    {
        return $this->routing->workEscalatedContext($workId, $scope);
    }

    /**
     * Атомарный предохранитель: не более одного второго мнения на стадию в рамках прогона.
     */
    public function authorizeSecondOpinion(ProcessUuid $runId, string $stage, string $authKey): bool
    {
        return $this->state->authorizeSecondOpinion($runId, $stage, $authKey);
    }

    public function effectiveContext(AnalysisRunSnapshot $run, ?WorkId $workId, TaskPurpose|string|null $purpose = null): PinnedLlmContext
    {
        return $this->routing->effectiveContext($run, $workId, $purpose);
    }

    public function capacityRetryEpoch(WorkId $workId, TaskPurpose|string|null $purpose = null): int
    {
        return $this->routing->capacityRetryEpoch($workId, $purpose);
    }

    public function advanceCapacityRetryEpoch(WorkId $workId, TaskPurpose|string|null $purpose = null): int
    {
        return $this->routing->advanceCapacityRetryEpoch($workId, $purpose);
    }

    public function effectiveReplayIntentId(ProcessUuid $runId, WorkId $workId, TaskPurpose|string|null $purpose = null): string
    {
        return $this->routing->effectiveReplayIntentId($runId, $workId, $purpose);
    }

    /**
     * Atomically commits the Track 2a hybrid result bound to its receipt & output hash
     * inside an active WorkFinalizer transaction so an expired worker can never overwrite
     * an already-accepted payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function storeHybridExcelResultLocked(ProcessUuid $runId, array $payload): void
    {
        $this->state->storeHybridExcelResultLocked($runId, $payload);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridExcelResult(ProcessUuid $runId): ?array
    {
        return $this->state->hybridExcelResult($runId);
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    public function storeHybridEscalationLocked(ProcessUuid $runId, array $telemetry): void
    {
        $this->state->storeHybridEscalationLocked($runId, $telemetry);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridEscalation(ProcessUuid $runId): ?array
    {
        return $this->state->hybridEscalation($runId);
    }

    /**
     * Попытки и обе суммы используют один и тот же список физических вызовов ремонта.
     * Проверку допуска перед отправкой повторяет authorizeAndReserveRepair под блокировкой.
     *
     * @return array{attempts: int, primary_cost_usd: ?string, cumulative_cost_usd: numeric-string}
     */
    public function documentRepairBudget(int $documentVersionId): array
    {
        return $this->repairs->documentRepairBudget($documentVersionId);
    }

    public function settledPrimaryCostUsd(int $documentVersionId): ?string
    {
        return $this->repairs->settledPrimaryCostUsd($documentVersionId);
    }

    /** @return numeric-string */
    public function cumulativeRepairCostUsd(int $documentVersionId): string
    {
        return $this->repairs->cumulativeRepairCostUsd($documentVersionId);
    }

    public function documentRepairAttempts(int $documentVersionId): int
    {
        return $this->repairs->documentRepairAttempts($documentVersionId);
    }

    public function hasConsumedPrimaryGeneration(ProcessUuid $runId, ContentHash $recipeHash, ContentHash $inputHash): bool
    {
        return LedgerRow::one(
            "SELECT 1 AS ok
             FROM prc_analysis_llm_requests l
             JOIN llm_provider_calls c ON c.physical_call_id = l.physical_call_id
             WHERE l.analysis_run_id = ?
               AND NOT l.recovery_active
               AND c.recipe_hash = decode(?, 'hex')
               AND c.purpose = 'generate'
               AND c.input_hash = decode(?, 'hex')
               AND c.outcome = '".ReceiptOutcome::Success->value."'
             LIMIT 1",
            [$runId->value, $recipeHash->hex, $inputHash->hex],
        ) !== null;
    }

    public function completedCallIdForRemoteJob(ProcessUuid $runId, WorkId $workId, string $remoteJobId): ?string
    {
        $receiptOutcomeSuccess = ReceiptOutcome::Success->value;
        $receiptStateVerified = ProviderReceiptState::Verified->value;
        $asyncCompleted = AsyncOperationStatus::Completed->value;

        return LedgerRow::one(
            "SELECT l.physical_call_id::text AS physical_call_id
             FROM prc_analysis_llm_requests l
             JOIN llm_provider_calls c ON c.physical_call_id = l.physical_call_id
             JOIN llm_async_operations a ON a.physical_call_id = l.physical_call_id
             WHERE l.analysis_run_id = ?
               AND l.work_id = ?
               AND a.remote_job_id = ?
               AND a.remote_status = '{$asyncCompleted}'
               AND c.receipt_state = '{$receiptStateVerified}'
               AND c.outcome = '{$receiptOutcomeSuccess}'
             ORDER BY a.created_at DESC, c.ordinal DESC
             LIMIT 1",
            [$runId->value, $workId->value->value, $remoteJobId],
        )?->nullableString('physical_call_id');
    }

    /**
     * Atomically checks document-level max-1 repair limit and 35% budget allowance, and reserves
     * before dispatching to the provider ledger. Idempotent for an identical `$repairKey`.
     *
     * @return array{allowed: bool, reason: string, attempts: int, cumulative_cost_usd: string}
     */
    public function authorizeAndReserveRepair(
        int $documentVersionId,
        string $repairKey,
        ?string $primaryCostUsd,
        ?string $repairUpperBoundUsd,
        int $maxReasks = 1,
        ?string $physicalCallId = null,
        string $budgetFraction = self::BUDGET_FRACTION,
        bool $resolvePrimaryCost = false,
    ): array {
        return $this->repairs->authorizeAndReserveRepair(
            $documentVersionId,
            $repairKey,
            $primaryCostUsd,
            $repairUpperBoundUsd,
            $maxReasks,
            $physicalCallId,
            $budgetFraction,
            $resolvePrimaryCost,
        );
    }

    public function recordRepairPhysicalCall(int $documentVersionId, string $physicalCallId): void
    {
        $this->repairs->recordRepairPhysicalCall($documentVersionId, $physicalCallId);
    }

    public function recordRunRepairState(ProcessUuid $runId, int $attempts, ?string $reason): void
    {
        $this->repairs->recordRunRepairState($runId, $attempts, $reason);
    }

    /** @return ?array{attempts: int, reason: ?string} */
    public function runRepairState(ProcessUuid $runId): ?array
    {
        return $this->repairs->runRepairState($runId);
    }

    private function link(LedgerRow $row): AnalysisRequestLink
    {
        $attemptId = $row->nullableString('attempt_id');

        return new AnalysisRequestLink(
            analysisRunId: new ProcessUuid($row->string('analysis_run_id')),
            workId: new WorkId(new ProcessUuid($row->string('work_id'))),
            logicalRequestId: $row->string('logical_request_id'),
            physicalCallId: $row->string('physical_call_id'),
            expectedWorkInputHash: new ContentHash($row->string('input_hex')),
            recipeHash: new ContentHash($row->string('recipe_hex')),
            attemptId: $attemptId !== null ? new ProcessUuid($attemptId) : null,
        );
    }
}
