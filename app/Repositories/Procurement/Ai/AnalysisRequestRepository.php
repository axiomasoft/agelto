<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Dto\Procurement\Ai\Execution\AnalysisRequestLink;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\ComplexityTier;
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

    private const string FAILOVER_STATE_GROUP = 'llm_work_failover';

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
    public function persistFailoverState(WorkId $workId, PinnedLlmContext $context, int $hopCount, array $excludedAccountIds): void
    {
        $now = now();
        $payload = json_encode([
            'context' => json_decode($context->json, true, flags: JSON_THROW_ON_ERROR),
            'hop_count' => max(0, $hopCount),
            'excluded_account_ids' => array_values(array_unique(array_map('strval', $excludedAccountIds))),
            'updated_at' => $now->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::FAILOVER_STATE_GROUP, 'name' => $workId->value->value],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    /**
     * @return ?array{context: PinnedLlmContext, hop_count: int, excluded_account_ids: list<string>}
     */
    public function failoverState(WorkId $workId): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::FAILOVER_STATE_GROUP)
            ->where('name', $workId->value->value)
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

    public function effectiveContext(AnalysisRunSnapshot $run, ?WorkId $workId): PinnedLlmContext
    {
        if ($workId === null) {
            return $run->recipe->llm;
        }

        if (($failover = $this->failoverState($workId)) !== null) {
            return $failover['context'];
        }

        if ($this->isExtractionWork($workId) && ($resolved = $this->extractionContext($run->id)) !== null) {
            return $resolved;
        }

        return $run->recipe->llm;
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

    public function effectiveReplayIntentId(ProcessUuid $runId, WorkId $workId): string
    {
        $failover = $this->failoverState($workId);
        if ($failover === null || $failover['hop_count'] <= 0) {
            return $runId->value;
        }

        return ProcessUuid::derived('failover:'.$runId->value.':'.$workId->value->value.':'.$failover['hop_count'])->value;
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
