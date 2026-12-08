<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Dto\Procurement\Ai\Execution\AnalysisRequestLink;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\ComplexityTier;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Exceptions\Llm\OperationDenied;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Explicit active linkage, never ORDER BY latest call. Historical physical rows remain immutable. */
final class AnalysisRequestRepository
{
    private const string WORK_LINK = "((r.run_role='default' AND w.stage='screening' AND w.document_version_id=r.document_version_id)
        OR w.analysis_run_id=r.id OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=r.id))";

    private const string CURRENT_RUN = "(r.run_role='candidate' OR (v.current_analysis_run_id=r.id AND v.analysis_generation=r.expected_analysis_generation))";

    private const string ROUTING_INPUTS_GROUP = 'llm_doc_routing_inputs';

    private const string EXTRACTION_CONTEXT_GROUP = 'llm_run_extraction_context';

    private const string COLUMN_MAPPER_CONTEXT_GROUP = 'llm_run_column_mapper_context';

    private const string INTERACTION_ID_GROUP = 'llm_run_gemini_interaction';

    private const string CALL_INTERACTION_GROUP = 'llm_call_gemini_interaction';

    private const string FILE_POLL_GROUP = 'llm_gemini_file_poll';

    private const string FAILOVER_STATE_GROUP = 'llm_work_failover';

    private const string HYBRID_EXCEL_RESULT_GROUP = 'hybrid_excel_result';

    private const string HYBRID_EXCEL_ESCALATION_GROUP = 'hybrid_excel_escalation';

    private const int MAX_FILE_POLLS = 10;

    private const string RUN_REPAIR_STATE_GROUP = 'llm_run_repair_state';

    private const string DOC_REPAIR_STATE_GROUP = 'llm_doc_repair_state';

    private const string BUDGET_FRACTION = '0.35';

    public function __construct(private readonly ProcessPayloadCodec $codec) {}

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

    public function physical(string $physical): AnalysisRequestLink
    {
        $row = LedgerRow::one("SELECT *,encode(expected_input_hash,'hex') AS input_hex,encode(recipe_hash,'hex') AS recipe_hex
            FROM prc_analysis_llm_requests WHERE physical_call_id=?", [$physical]) ?? throw new \LogicException('Missing exact analysis provider mapping.');

        return $this->link($row);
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
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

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

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::ROUTING_INPUTS_GROUP, 'name' => (string) $documentVersionId],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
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
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::ROUTING_INPUTS_GROUP)
            ->where('name', (string) $documentVersionId)
            ->value('payload');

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
        ?TaskPurpose $purpose = null,
    ): void {
        $now = now();
        $payload = json_encode([
            'context' => json_decode($context->json, true, flags: JSON_THROW_ON_ERROR),
            'hop_count' => max(0, $hopCount),
            'excluded_account_ids' => array_values(array_unique(array_map('strval', $excludedAccountIds))),
            'updated_at' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::FAILOVER_STATE_GROUP, 'name' => $this->failoverStateKey($workId, $purpose)],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    /**
     * @return ?array{context: PinnedLlmContext, hop_count: int, excluded_account_ids: list<string>}
     */
    public function failoverState(WorkId $workId, ?TaskPurpose $purpose = null): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::FAILOVER_STATE_GROUP)
            ->where('name', $this->failoverStateKey($workId, $purpose))
            ->value('payload');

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
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::EXTRACTION_CONTEXT_GROUP, 'name' => $runId->value],
            ['locked' => false, 'payload' => $context->json, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    public function extractionContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::EXTRACTION_CONTEXT_GROUP)
            ->where('name', $runId->value)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return PinnedLlmContext::restore($raw);
        } catch (\Throwable) {
            return null;
        }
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
        if ($physicalCallId === '' || $interactionId === '' || ! $documentBearing || $scope === 'screening' || ! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::CALL_INTERACTION_GROUP, 'name' => $physicalCallId],
            [
                'locked' => false,
                'payload' => json_encode([
                    'run_id' => $runId->value,
                    'physical_call_id' => $physicalCallId,
                    'account' => $account,
                    'catalog_account_id' => $catalogAccountId,
                    'model' => $model,
                    'scope' => $scope,
                    'predecessor_id' => $predecessorId,
                    'interaction_id' => $interactionId,
                    'document_bearing' => true,
                    'used_tokens' => $usedTokens,
                    'updated_at' => $now->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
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
        if ($physicalCallId === '' || ! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::CALL_INTERACTION_GROUP)
            ->where('name', $physicalCallId)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)
            || ! is_string($decoded['run_id'] ?? null)
            || ! is_string($decoded['account'] ?? null)
            || ! is_string($decoded['model'] ?? null)
            || ! is_string($decoded['scope'] ?? null)
            || ! is_string($decoded['interaction_id'] ?? null)
            || $decoded['interaction_id'] === ''
            || ($decoded['document_bearing'] ?? true) !== true) {
            return null;
        }

        return [
            'run_id' => $decoded['run_id'],
            'physical_call_id' => $physicalCallId,
            'account' => $decoded['account'],
            'catalog_account_id' => is_string($decoded['catalog_account_id'] ?? null) ? $decoded['catalog_account_id'] : null,
            'model' => $decoded['model'],
            'scope' => $decoded['scope'],
            'predecessor_id' => is_string($decoded['predecessor_id'] ?? null) ? $decoded['predecessor_id'] : null,
            'interaction_id' => $decoded['interaction_id'],
            'document_bearing' => true,
            'used_tokens' => is_int($decoded['used_tokens'] ?? null) ? $decoded['used_tokens'] : null,
        ];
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
        if ($interactionId === '' || ! $documentBearing || $scopeOverride === 'screening' || ! Schema::hasTable('prc_settings')) {
            return;
        }

        $scope = $scopeOverride ?? ($workId !== null ? 'work:'.$workId->value->value : ($account !== null || $model !== null ? 'discovery' : null));
        $name = $this->interactionKey($runId, $account, $model, $scope, $catalogAccountId);
        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::INTERACTION_ID_GROUP, 'name' => $name],
            [
                'locked' => false,
                'payload' => json_encode([
                    'run_id' => $runId->value,
                    'account' => $account,
                    'catalog_account_id' => $catalogAccountId,
                    'model' => $model,
                    'scope' => $scope,
                    'predecessor_id' => $predecessorId,
                    'interaction_id' => $interactionId,
                    'document_bearing' => true,
                    'used_tokens' => $usedTokens,
                    'updated_at' => $now->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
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
        CallerTransaction::require('Gemini continuation checkpoint');
        $this->storeInteractionId(
            runId: $runId,
            interactionId: $interactionId,
            account: $account,
            model: $model,
            predecessorId: $predecessorId,
            documentBearing: $documentBearing,
            scopeOverride: $scope,
            catalogAccountId: $catalogAccountId,
            usedTokens: $usedTokens,
        );
    }

    public function interactionId(
        ProcessUuid $runId,
        ?string $account = null,
        ?string $model = null,
        ?WorkId $workId = null,
        ?string $catalogAccountId = null,
    ): ?string {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        if ($account === null && $model === null && $workId === null && $catalogAccountId === null) {
            return $this->readScopedInteractionId($runId->value, null, null, null);
        }

        if ($workId !== null) {
            $workScoped = $this->readScopedInteractionId(
                $this->interactionKey($runId, $account, $model, 'work:'.$workId->value->value, $catalogAccountId),
                $account,
                $model,
                $catalogAccountId,
            );
            if ($workScoped !== null) {
                return $workScoped;
            }
        }

        return $this->readScopedInteractionId(
            $this->interactionKey($runId, $account, $model, 'discovery', $catalogAccountId),
            $account,
            $model,
            $catalogAccountId,
        );
    }

    /**
     * @return ?array{run_id: ?string, account: string, catalog_account_id: ?string, model: string, scope: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, used_tokens: ?int}
     */
    public function interactionRecord(ProcessUuid $runId, string $account, string $model, string $scope, ?string $catalogAccountId = null): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::INTERACTION_ID_GROUP)
            ->where('name', $this->interactionKey($runId, $account, $model, $scope, $catalogAccountId))
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_string($decoded['interaction_id'] ?? null) || $decoded['interaction_id'] === '') {
            return null;
        }
        if (($decoded['document_bearing'] ?? true) !== true) {
            return null;
        }
        if (($decoded['account'] ?? null) !== $account
            || ($decoded['catalog_account_id'] ?? null) !== $catalogAccountId
            || ($decoded['model'] ?? null) !== $model) {
            return null;
        }

        return [
            'run_id' => is_string($decoded['run_id'] ?? null) ? $decoded['run_id'] : null,
            'account' => $account,
            'catalog_account_id' => is_string($decoded['catalog_account_id'] ?? null) ? $decoded['catalog_account_id'] : null,
            'model' => $model,
            'scope' => is_string($decoded['scope'] ?? null) ? $decoded['scope'] : $scope,
            'predecessor_id' => is_string($decoded['predecessor_id'] ?? null) ? $decoded['predecessor_id'] : null,
            'interaction_id' => $decoded['interaction_id'],
            'document_bearing' => true,
            'used_tokens' => is_int($decoded['used_tokens'] ?? null) ? $decoded['used_tokens'] : null,
        ];
    }

    private function readScopedInteractionId(string $name, ?string $expectedAccount, ?string $expectedModel, ?string $expectedCatalogAccountId): ?string
    {
        $raw = DB::table('prc_settings')
            ->where('group', self::INTERACTION_ID_GROUP)
            ->where('name', $name)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_string($decoded['interaction_id'] ?? null) || $decoded['interaction_id'] === '') {
            return null;
        }
        if (($decoded['document_bearing'] ?? true) === false) {
            return null;
        }
        if ($expectedAccount !== null && ($decoded['account'] ?? null) !== $expectedAccount) {
            return null;
        }
        if (($decoded['catalog_account_id'] ?? null) !== $expectedCatalogAccountId) {
            return null;
        }
        if ($expectedModel !== null && ($decoded['model'] ?? null) !== $expectedModel) {
            return null;
        }

        return $decoded['interaction_id'];
    }

    private function interactionKey(ProcessUuid $runId, ?string $account, ?string $model, ?string $scope, ?string $catalogAccountId = null): string
    {
        if ($account === null && $model === null && $scope === null && $catalogAccountId === null) {
            return $runId->value;
        }
        if ($catalogAccountId !== null && $catalogAccountId !== '') {
            return $runId->value.':'.sha1((string) $account."\0".$catalogAccountId."\0".(string) $model."\0".($scope ?? 'discovery'));
        }

        return $runId->value.':'.sha1((string) $account."\0".(string) $model."\0".($scope ?? 'discovery'));
    }

    public function filePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): int
    {
        if (! Schema::hasTable('prc_settings')) {
            return 0;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::FILE_POLL_GROUP)
            ->where('name', $runId->value.':'.$workId->value->value.':'.$fileKeyHash)
            ->value('payload');
        if (! is_string($raw) || $raw === '') {
            return 0;
        }
        $decoded = json_decode($raw, true);
        $ordinal = is_array($decoded) ? ($decoded['ordinal'] ?? 0) : 0;

        return is_int($ordinal) && $ordinal >= 0 ? $ordinal : 0;
    }

    public function advanceFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $completedOrdinal): void
    {
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::FILE_POLL_GROUP, 'name' => $runId->value.':'.$workId->value->value.':'.$fileKeyHash],
            [
                'locked' => false,
                'payload' => json_encode(['ordinal' => $completedOrdinal + 1, 'updated_at' => $now->toIso8601String()], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function clearFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): void
    {
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        DB::table('prc_settings')
            ->where('group', self::FILE_POLL_GROUP)
            ->where('name', $runId->value.':'.$workId->value->value.':'.$fileKeyHash)
            ->delete();
    }

    public function filePollReplayIntentId(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $ordinal): string
    {
        return ProcessUuid::derived('file-poll:'.$runId->value.':'.$workId->value->value.':'.$fileKeyHash.':'.$ordinal)->value;
    }

    public function isAuthorizedFilePollReplayIntent(ProcessUuid $runId, WorkId $workId, RequestIdentity $identity): bool
    {
        if ($identity->purpose !== OperationPurpose::Lookup) {
            return false;
        }
        $ordinal = $this->filePollOrdinal($runId, $workId, $identity->inputHash);
        if ($ordinal < 0 || $ordinal >= self::MAX_FILE_POLLS) {
            return false;
        }

        return hash_equals(
            $this->filePollReplayIntentId($runId, $workId, $identity->inputHash, $ordinal),
            $identity->replayIntentId,
        );
    }

    public function effectiveInputMode(AnalysisRunSnapshot $run, ?WorkId $workId = null): AnalysisInputMode
    {
        if ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue) {
            return AnalysisInputMode::AttachedDocumentDialogue;
        }

        $context = $workId !== null ? $this->effectiveContext($run, $workId) : ($this->extractionContext($run->id) ?? $run->recipe->llm);
        $mode = $context->options['input_mode'] ?? null;

        return is_string($mode) ? (AnalysisInputMode::tryFrom($mode) ?? $run->inputMode) : $run->inputMode;
    }

    public function storeColumnMapperContext(ProcessUuid $runId, PinnedLlmContext $context): void
    {
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::COLUMN_MAPPER_CONTEXT_GROUP, 'name' => $runId->value],
            ['locked' => false, 'payload' => $context->json, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    public function columnMapperContext(ProcessUuid $runId): ?PinnedLlmContext
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::COLUMN_MAPPER_CONTEXT_GROUP)
            ->where('name', $runId->value)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return PinnedLlmContext::restore($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function effectiveContext(AnalysisRunSnapshot $run, ?WorkId $workId, ?TaskPurpose $purpose = null): PinnedLlmContext
    {
        if ($purpose === TaskPurpose::ColumnMapper) {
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

        if ($this->isExtractionWork($workId) && ($resolved = $this->extractionContext($run->id)) !== null) {
            return $resolved;
        }

        return $run->recipe->llm;
    }

    private function failoverStateKey(WorkId $workId, ?TaskPurpose $purpose = null): string
    {
        if ($purpose === TaskPurpose::ColumnMapper) {
            return $workId->value->value.':'.$purpose->value;
        }

        return $workId->value->value;
    }

    private function isExtractionWork(WorkId $workId): bool
    {
        if (! Schema::hasTable('prc_process_work')) {
            return false;
        }

        return LedgerRow::one(
            "SELECT 1 AS ok FROM prc_process_work WHERE id = ? AND stage = 'extraction' LIMIT 1",
            [$workId->value->value],
        ) !== null;
    }

    public function effectiveReplayIntentId(ProcessUuid $runId, WorkId $workId, ?TaskPurpose $purpose = null): string
    {
        $failover = $this->failoverState($workId, $purpose);
        if ($failover === null || $failover['hop_count'] <= 0) {
            return $runId->value;
        }

        $suffix = $purpose === TaskPurpose::ColumnMapper
            ? ':'.$purpose->value
            : '';

        return ProcessUuid::derived('failover:'.$runId->value.':'.$workId->value->value.$suffix.':'.$failover['hop_count'])->value;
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
        CallerTransaction::require('Hybrid excel result commit');
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $existing = $this->hybridExcelResult($runId);
        if ($existing !== null) {
            $sameHash = ($existing['output_hash'] ?? null) === ($payload['output_hash'] ?? null);
            $sameCall = ($existing['physical_call_id'] ?? null) === ($payload['physical_call_id'] ?? null);
            if ($sameHash && $sameCall) {
                return;
            }
            throw new \LogicException('Hybrid excel result conflict: accepted payload cannot be overwritten.');
        }

        $now = now();
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $inserted = DB::table('prc_settings')->insertOrIgnore([
            'group' => self::HYBRID_EXCEL_RESULT_GROUP,
            'name' => $runId->value,
            'locked' => true,
            'payload' => $encoded,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted !== 1) {
            throw new \LogicException('Hybrid excel result conflict: concurrent commit already accepted.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function storeHybridExcelResult(ProcessUuid $runId, array $payload): void
    {
        $this->storeHybridExcelResultLocked($runId, $payload);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridExcelResult(ProcessUuid $runId): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::HYBRID_EXCEL_RESULT_GROUP)
            ->where('name', $runId->value)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return null;
            }

            $out = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $out[$key] = $value;
                }
            }

            return $out;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    public function storeHybridEscalationLocked(ProcessUuid $runId, array $telemetry): void
    {
        CallerTransaction::require('Hybrid excel escalation commit');
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        if ($this->hybridExcelResult($runId) !== null) {
            throw new \LogicException('Hybrid escalation conflict: accepted hybrid result already exists.');
        }

        $existing = $this->hybridEscalation($runId);
        if ($existing !== null) {
            $existingCall = $existing['physical_call_id'] ?? null;
            $newCall = $telemetry['physical_call_id'] ?? null;
            if ($existingCall !== null && $newCall !== null && $existingCall !== $newCall) {
                throw new \LogicException('Hybrid escalation conflict: escalation already committed for another call.');
            }
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::HYBRID_EXCEL_ESCALATION_GROUP, 'name' => $runId->value],
            ['locked' => true, 'payload' => json_encode($telemetry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now],
        );
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    public function storeHybridEscalation(ProcessUuid $runId, array $telemetry): void
    {
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::HYBRID_EXCEL_ESCALATION_GROUP, 'name' => $runId->value],
            ['locked' => false, 'payload' => json_encode($telemetry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridEscalation(ProcessUuid $runId): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::HYBRID_EXCEL_ESCALATION_GROUP)
            ->where('name', $runId->value)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return null;
            }

            $out = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $out[$key] = $value;
                }
            }

            return $out;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Settled cumulative cost (USD, scale 8) for primary (non-repair) calls of a document version.
     * Returns null when no priced primary call has settled yet.
     */
    public function settledPrimaryCostUsd(int $documentVersionId): ?string
    {
        if (! Schema::hasTable('llm_provider_calls')
            || ! Schema::hasTable('prc_analysis_llm_requests')
            || ! Schema::hasTable('prc_analysis_runs')) {
            return null;
        }

        $repairCallIds = $this->docRepairState($documentVersionId)['physical_call_ids'];
        /** @var list<\stdClass> $rows */
        $rows = DB::select(
            'SELECT DISTINCT c.physical_call_id::text AS physical_call_id,
                    COALESCE(c.cost_actual, b.settled_amount)::text AS settled_cost
             FROM llm_provider_calls c
             JOIN prc_analysis_llm_requests l ON l.physical_call_id = c.physical_call_id
             JOIN prc_analysis_runs r ON r.id = l.analysis_run_id
             LEFT JOIN llm_budget_reservations b ON b.operation_id = c.physical_call_id
             WHERE r.document_version_id = ?
               AND (c.cost_actual IS NOT NULL OR b.settled_amount IS NOT NULL)',
            [$documentVersionId],
        );

        $sum = '0.00000000';
        $counted = 0;
        foreach ($rows as $row) {
            $callId = is_string($row->physical_call_id ?? null) ? $row->physical_call_id : '';
            if (in_array($callId, $repairCallIds, true)) {
                continue;
            }
            $settledCost = is_string($row->settled_cost ?? null) && is_numeric($row->settled_cost)
                ? $row->settled_cost
                : null;
            if ($settledCost === null) {
                continue;
            }
            $sum = bcadd($sum, $settledCost, 8);
            $counted++;
        }

        return $counted > 0 ? $sum : null;
    }

    /** @return numeric-string */
    public function cumulativeRepairCostUsd(int $documentVersionId): string
    {
        $state = $this->docRepairState($documentVersionId);
        $sum = '0.00000000';
        $resolvedIds = [];

        if ($state['physical_call_ids'] !== []
            && Schema::hasTable('llm_provider_calls')) {
            $placeholders = implode(',', array_fill(0, count($state['physical_call_ids']), '?'));
            /** @var list<\stdClass> $rows */
            $rows = DB::select(
                "SELECT c.physical_call_id::text AS physical_call_id,
                        COALESCE(c.cost_actual, b.settled_amount, b.upper_bound)::text AS cost
                 FROM llm_provider_calls c
                 LEFT JOIN llm_budget_reservations b ON b.operation_id = c.physical_call_id
                 WHERE c.physical_call_id::text IN ({$placeholders})",
                $state['physical_call_ids'],
            );
            foreach ($rows as $row) {
                $callId = is_string($row->physical_call_id ?? null) ? $row->physical_call_id : '';
                if ($callId !== '') {
                    $resolvedIds[$callId] = true;
                }
                if (is_string($row->cost ?? null) && is_numeric($row->cost)) {
                    $sum = bcadd($sum, $row->cost, 8);
                }
            }
        }

        if ($resolvedIds === []) {
            return $state['reserved_cost_usd'];
        }

        // Add any pre-reserved amounts whose physical calls are not yet in the ledger.
        $unresolvedCost = $state['reserved_by_key_cost_usd'];

        return bccomp($sum, $unresolvedCost, 8) >= 0 ? $sum : $unresolvedCost;
    }

    public function documentRepairAttempts(int $documentVersionId): int
    {
        return $this->docRepairState($documentVersionId)['attempts'];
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
    ): array {
        if (! Schema::hasTable('prc_settings')) {
            return [
                'allowed' => false,
                'reason' => 'budget_pricing_unavailable',
                'attempts' => 0,
                'cumulative_cost_usd' => '0.00000000',
            ];
        }

        $runner = function () use ($documentVersionId, $repairKey, $primaryCostUsd, $repairUpperBoundUsd, $maxReasks, $physicalCallId): array {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [7_100_000_000 + $documentVersionId]);
            }

            $state = $this->docRepairState($documentVersionId);
            $effectiveLimit = min(1, max(0, $maxReasks));
            $cumulative = $this->cumulativeRepairCostUsd($documentVersionId);

            if ($repairKey !== '' && in_array($repairKey, $state['reserved_keys'], true)) {
                if ($physicalCallId !== null && $physicalCallId !== '' && ! in_array($physicalCallId, $state['physical_call_ids'], true)) {
                    $state['physical_call_ids'][] = $physicalCallId;
                    $this->persistDocRepairState($documentVersionId, $state);
                }

                return [
                    'allowed' => true,
                    'reason' => 'reask_approved',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            if ($state['attempts'] >= $effectiveLimit) {
                $state['last_reason'] = 'reask_exhausted';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'reask_exhausted',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            if ($primaryCostUsd === null || $repairUpperBoundUsd === null
                || ! is_numeric($primaryCostUsd) || ! is_numeric($repairUpperBoundUsd)
                || bccomp($primaryCostUsd, '0', 8) < 0 || bccomp($repairUpperBoundUsd, '0', 8) < 0
                || (bccomp($primaryCostUsd, '0', 8) === 0 && bccomp($repairUpperBoundUsd, '0', 8) === 0)) {
                $state['last_reason'] = 'budget_pricing_unavailable';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'budget_pricing_unavailable',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            $allowance = bcmul($primaryCostUsd, self::BUDGET_FRACTION, 8);
            $projected = bcadd($cumulative, $repairUpperBoundUsd, 8);
            if (bccomp($projected, $allowance, 8) > 0) {
                $state['last_reason'] = 'budget_cap_exceeded';
                $this->persistDocRepairState($documentVersionId, $state);

                return [
                    'allowed' => false,
                    'reason' => 'budget_cap_exceeded',
                    'attempts' => $state['attempts'],
                    'cumulative_cost_usd' => $cumulative,
                ];
            }

            $state['attempts']++;
            $state['reserved_cost_usd'] = $projected;
            $state['reserved_by_key_cost_usd'] = $projected;
            $state['last_reason'] = 'reask_approved';
            if ($repairKey !== '') {
                $state['reserved_keys'][] = $repairKey;
            }
            if ($physicalCallId !== null && $physicalCallId !== '' && ! in_array($physicalCallId, $state['physical_call_ids'], true)) {
                $state['physical_call_ids'][] = $physicalCallId;
            }
            $this->persistDocRepairState($documentVersionId, $state);

            return [
                'allowed' => true,
                'reason' => 'reask_approved',
                'attempts' => $state['attempts'],
                'cumulative_cost_usd' => $projected,
            ];
        };

        return DB::transactionLevel() > 0 ? $runner() : DB::transaction($runner);
    }

    public function recordRepairPhysicalCall(int $documentVersionId, string $physicalCallId): void
    {
        if ($physicalCallId === '' || ! Schema::hasTable('prc_settings')) {
            return;
        }
        $state = $this->docRepairState($documentVersionId);
        if (! in_array($physicalCallId, $state['physical_call_ids'], true)) {
            $state['physical_call_ids'][] = $physicalCallId;
            $this->persistDocRepairState($documentVersionId, $state);
        }
    }

    public function recordRunRepairState(ProcessUuid $runId, int $attempts, ?string $reason): void
    {
        if (! Schema::hasTable('prc_settings')) {
            return;
        }

        $now = now();
        $payload = json_encode([
            'attempts' => max(0, $attempts),
            'reason' => $reason,
            'updated_at' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::RUN_REPAIR_STATE_GROUP, 'name' => $runId->value],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    /** @return ?array{attempts: int, reason: ?string} */
    public function runRepairState(ProcessUuid $runId): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::RUN_REPAIR_STATE_GROUP)
            ->where('name', $runId->value)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        $rawAttempts = $decoded['attempts'] ?? 0;

        return [
            'attempts' => max(0, is_int($rawAttempts) || is_numeric($rawAttempts) ? (int) $rawAttempts : 0),
            'reason' => is_string($decoded['reason'] ?? null) && $decoded['reason'] !== '' ? $decoded['reason'] : null,
        ];
    }

    /**
     * @return array{
     *     attempts: int,
     *     reserved_cost_usd: numeric-string,
     *     reserved_by_key_cost_usd: numeric-string,
     *     last_reason: ?string,
     *     reserved_keys: list<string>,
     *     physical_call_ids: list<string>
     * }
     */
    private function docRepairState(int $documentVersionId): array
    {
        $empty = [
            'attempts' => 0,
            'reserved_cost_usd' => '0.00000000',
            'reserved_by_key_cost_usd' => '0.00000000',
            'last_reason' => null,
            'reserved_keys' => [],
            'physical_call_ids' => [],
        ];

        if (! Schema::hasTable('prc_settings')) {
            return $empty;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::DOC_REPAIR_STATE_GROUP)
            ->where('name', (string) $documentVersionId)
            ->value('payload');

        if (! is_string($raw) || $raw === '') {
            return $empty;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $empty;
        }

        $rawReserved = $decoded['reserved_cost_usd'] ?? null;
        $reservedCost = is_string($rawReserved) && is_numeric($rawReserved)
            ? bcadd($rawReserved, '0', 8)
            : '0.00000000';
        $rawByKey = $decoded['reserved_by_key_cost_usd'] ?? null;
        $byKeyCost = is_string($rawByKey) && is_numeric($rawByKey)
            ? bcadd($rawByKey, '0', 8)
            : $reservedCost;
        $rawAttempts = $decoded['attempts'] ?? 0;

        return [
            'attempts' => max(0, is_int($rawAttempts) || is_numeric($rawAttempts) ? (int) $rawAttempts : 0),
            'reserved_cost_usd' => $reservedCost,
            'reserved_by_key_cost_usd' => $byKeyCost,
            'last_reason' => is_string($decoded['last_reason'] ?? null) && $decoded['last_reason'] !== '' ? $decoded['last_reason'] : null,
            'reserved_keys' => array_values(array_filter(
                array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($decoded['reserved_keys'] ?? null) ? $decoded['reserved_keys'] : []),
                static fn (string $v): bool => $v !== '',
            )),
            'physical_call_ids' => array_values(array_filter(
                array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($decoded['physical_call_ids'] ?? null) ? $decoded['physical_call_ids'] : []),
                static fn (string $v): bool => $v !== '',
            )),
        ];
    }

    /**
     * @param  array{
     *     attempts: int,
     *     reserved_cost_usd: string,
     *     reserved_by_key_cost_usd: string,
     *     last_reason: ?string,
     *     reserved_keys: list<string>,
     *     physical_call_ids: list<string>
     * }  $state
     */
    private function persistDocRepairState(int $documentVersionId, array $state): void
    {
        $now = now();
        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::DOC_REPAIR_STATE_GROUP, 'name' => (string) $documentVersionId],
            ['locked' => false, 'payload' => json_encode($state, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now],
        );
    }

    private function link(LedgerRow $row): AnalysisRequestLink
    {
        return new AnalysisRequestLink(
            analysisRunId: new ProcessUuid($row->string('analysis_run_id')),
            workId: new WorkId(new ProcessUuid($row->string('work_id'))),
            logicalRequestId: $row->string('logical_request_id'),
            physicalCallId: $row->string('physical_call_id'),
            expectedWorkInputHash: new ContentHash($row->string('input_hex')),
            recipeHash: new ContentHash($row->string('recipe_hex')),
        );
    }
}
