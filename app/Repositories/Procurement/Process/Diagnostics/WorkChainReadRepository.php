<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Telemetry\TraceId;
use BrowseHub\Database\SchemaTables;

/**
 * Read-only запросы для сборки графа цепочки работ (prc_process_work), попыток,
 * задач BrowseHub и вызовов LLM без декартова произведения.
 *
 * @phpstan-type WorkChainRow array{
 *     id: string,
 *     stage: string,
 *     state: string,
 *     reason_code: ?string,
 *     last_error_code: ?string,
 *     last_failure_attempt_id: ?string,
 *     quarantine_tier: ?string,
 *     origin_run_id: ?string,
 *     procurement_id: ?int,
 *     document_id: ?int,
 *     document_version_id: ?int,
 *     analysis_run_id: ?string,
 *     analysis_window_id: ?string,
 *     execution_attempts: int,
 *     item_failures: int,
 *     consecutive_deferrals: int,
 *     created_at: string,
 *     updated_at: string,
 *     run_trace_id: ?string,
 *     parent_work_id: ?string,
 *     source_trace_id: ?string,
 *     analysis_run_role: ?string,
 *     analysis_publication_status: ?string,
 *     window_key: ?string,
 *     resolved_analysis_run_id: ?string,
 *     resolved_document_version_id: ?int,
 *     resolved_document_id: ?int,
 *     resolved_procurement_id: ?int,
 * }
 * @phpstan-type AttemptChainRow array{
 *     id: string,
 *     work_id: string,
 *     generation: int,
 *     terminal_kind: ?string,
 *     failure_class: ?string,
 *     error_code: ?string,
 *     error_summary: ?string,
 *     failure_context: ?string,
 *     started_at: string,
 *     finished_at: ?string,
 * }
 * @phpstan-type BrowseHubTaskChainRow array{
 *     task_id: string,
 *     work_id: string,
 *     task_kind: string,
 *     is_active: bool,
 *     status: string,
 *     transport_tier: ?string,
 *     attempts: int,
 *     error_code: ?string,
 *     error_detail: ?string,
 *     trace_id: ?string,
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type LlmCallChainRow array{
 *     physical_call_id: string,
 *     owner_attempt_id: string,
 *     model: string,
 *     api_surface: string,
 *     http_status: ?int,
 *     finish_reason: ?string,
 *     outcome: ?string,
 *     failure_code: ?string,
 *     timeout_phase: ?string,
 *     charge_evidence: ?string,
 *     sent_at: ?string,
 *     response_at: ?string,
 * }
 */
final readonly class WorkChainReadRepository
{
    /** @return list<WorkChainRow> */
    public function findWorksByWorkId(string $workId): array
    {
        if (! self::isUuid($workId)) {
            return [];
        }

        $normalizedWorkId = strtolower($workId);
        $target = LedgerRow::one(
            "SELECT w.id, w.origin_run_id, r.configuration_snapshot->>'trace_id' AS run_trace_id
             FROM prc_process_work w
             LEFT JOIN prc_process_runs r ON r.id = w.origin_run_id
             WHERE w.id = ?",
            [$normalizedWorkId],
        );

        if ($target === null) {
            return [];
        }

        $originRunId = $target->nullableString('origin_run_id');
        $traceId = TraceId::normalize($target->nullableString('run_trace_id'))
            ?? ($originRunId !== null ? TraceId::fromUuid($originRunId) : TraceId::fromUuid($normalizedWorkId));

        return $this->loadWorksForTraceId($traceId, $normalizedWorkId);
    }

    /** @return list<WorkChainRow> */
    public function findWorksByTraceId(string $traceId): array
    {
        $normalized = TraceId::normalize($traceId);
        if ($normalized === null) {
            return [];
        }

        return $this->loadWorksForTraceId($normalized, null);
    }

    /** @return list<WorkChainRow> */
    public function findWorksByProcurementId(int $procurementId, ?string $platformCode = null): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $normalizedPlatform = $platformCode !== null && trim($platformCode) !== '' ? trim($platformCode) : null;
        $procurement = LedgerRow::one(
            'SELECT p.id
             FROM prc_procurements p
             JOIN prc_platforms pl ON pl.id = p.platform_id
             WHERE p.id = ?
               AND (?::text IS NULL OR pl.code = ?)',
            [$procurementId, $normalizedPlatform, $normalizedPlatform],
        );

        if ($procurement === null) {
            return [];
        }

        $workIds = [];
        $detailRunIds = [];
        $fallbackRunIds = [];

        $directRows = LedgerRow::all(
            "SELECT id, origin_run_id, (stage = '".StageCode::Detail->value."') AS is_detail
             FROM prc_process_work
             WHERE procurement_id = ?",
            [$procurementId],
        );
        foreach ($directRows as $row) {
            $id = $row->string('id');
            $workIds[$id] = true;
            $originRunId = $row->nullableString('origin_run_id');
            if ($originRunId !== null) {
                $fallbackRunIds[$originRunId] = true;
                if ($row->bool('is_detail')) {
                    $detailRunIds[$originRunId] = true;
                }
            }
        }

        $documentRows = LedgerRow::all(
            'SELECT id FROM prc_documents WHERE procurement_id = ?
             UNION
             SELECT document_id AS id FROM prc_procurement_documents WHERE procurement_id = ?',
            [$procurementId, $procurementId],
        );
        $documentIds = array_map(static fn (LedgerRow $row): int => $row->int('id'), $documentRows);

        if ($documentIds !== []) {
            $docWorkRows = LedgerRow::all(
                'SELECT id, origin_run_id FROM prc_process_work WHERE document_id = ANY(?::bigint[])',
                [self::pgBigintArray($documentIds)],
            );
            foreach ($docWorkRows as $row) {
                $workIds[$row->string('id')] = true;
                if (($runId = $row->nullableString('origin_run_id')) !== null) {
                    $fallbackRunIds[$runId] = true;
                }
            }

            $versionRows = LedgerRow::all(
                'SELECT id FROM prc_document_versions WHERE document_id = ANY(?::bigint[])',
                [self::pgBigintArray($documentIds)],
            );
            $versionIds = array_map(static fn (LedgerRow $row): int => $row->int('id'), $versionRows);

            if ($versionIds !== []) {
                $versionWorkRows = LedgerRow::all(
                    'SELECT id, origin_run_id FROM prc_process_work WHERE document_version_id = ANY(?::bigint[])',
                    [self::pgBigintArray($versionIds)],
                );
                foreach ($versionWorkRows as $row) {
                    $workIds[$row->string('id')] = true;
                    if (($runId = $row->nullableString('origin_run_id')) !== null) {
                        $fallbackRunIds[$runId] = true;
                    }
                }

                $analysisRunRows = LedgerRow::all(
                    'SELECT id FROM prc_analysis_runs WHERE document_version_id = ANY(?::bigint[])',
                    [self::pgBigintArray($versionIds)],
                );
                $analysisRunIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $analysisRunRows);

                if ($analysisRunIds !== []) {
                    $windowRows = LedgerRow::all(
                        'SELECT id FROM prc_analysis_windows WHERE run_id = ANY(?::uuid[])',
                        [self::pgUuidArray($analysisRunIds)],
                    );
                    $windowIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $windowRows);

                    $analysisWorkRows = LedgerRow::all(
                        'SELECT id, origin_run_id
                         FROM prc_process_work
                         WHERE analysis_run_id = ANY(?::uuid[])
                            OR analysis_window_id = ANY(?::uuid[])',
                        [self::pgUuidArray($analysisRunIds), self::pgUuidArray($windowIds)],
                    );
                    foreach ($analysisWorkRows as $row) {
                        $workIds[$row->string('id')] = true;
                        if (($runId = $row->nullableString('origin_run_id')) !== null) {
                            $fallbackRunIds[$runId] = true;
                        }
                    }
                }
            }
        }

        $listingRunIds = array_keys($detailRunIds !== [] ? $detailRunIds : $fallbackRunIds);
        if ($listingRunIds !== []) {
            $pgRunArray = self::pgUuidArray($listingRunIds);
            $listingRows = LedgerRow::all(
                "SELECT w.id
                 FROM prc_process_work w
                 LEFT JOIN prc_crawl_blocks cb ON cb.id = w.crawl_block_id
                 LEFT JOIN prc_crawl_runs cr ON cr.id = cb.crawl_run_id
                 WHERE w.stage = '".StageCode::Listing->value."'
                   AND (w.origin_run_id = ANY(?::uuid[]) OR cr.process_run_id = ANY(?::uuid[]))",
                [$pgRunArray, $pgRunArray],
            );
            foreach ($listingRows as $row) {
                $workIds[$row->string('id')] = true;
            }
        }

        if ($workIds === []) {
            return [];
        }

        return $this->fetchWorksByIds(array_keys($workIds));
    }

    /**
     * @param  list<string>  $workIds
     * @param  list<string>  $lastFailureAttemptIds
     * @return list<AttemptChainRow>
     */
    public function attemptsForWorks(array $workIds, array $lastFailureAttemptIds): array
    {
        $validWorkIds = self::uniqueValidUuids($workIds);
        $validFailureIds = self::uniqueValidUuids($lastFailureAttemptIds);

        if ($validWorkIds === [] && $validFailureIds === []) {
            return [];
        }

        $rows = LedgerRow::all(
            'WITH latest AS (
                SELECT DISTINCT ON (work_id) id
                FROM prc_process_attempts
                WHERE work_id = ANY(?::uuid[])
                ORDER BY work_id, generation DESC, started_at DESC, id DESC
            )
            SELECT id,
                   work_id,
                   generation,
                   terminal_kind,
                   failure_class,
                   error_code,
                   error_summary,
                   failure_context::text AS failure_context,
                   started_at::text AS started_at,
                   finished_at::text AS finished_at
            FROM prc_process_attempts
            WHERE id IN (SELECT id FROM latest)
               OR id = ANY(?::uuid[])
            ORDER BY work_id ASC, generation DESC, started_at DESC, id DESC',
            [self::pgUuidArray($validWorkIds), self::pgUuidArray($validFailureIds)],
        );

        return array_map(static fn (LedgerRow $row): array => [
            'id' => $row->string('id'),
            'work_id' => $row->string('work_id'),
            'generation' => $row->int('generation'),
            'terminal_kind' => $row->nullableString('terminal_kind'),
            'failure_class' => $row->nullableString('failure_class'),
            'error_code' => $row->nullableString('error_code'),
            'error_summary' => $row->nullableString('error_summary'),
            'failure_context' => $row->nullableString('failure_context'),
            'started_at' => $row->string('started_at'),
            'finished_at' => $row->nullableString('finished_at'),
        ], $rows);
    }

    /**
     * @param  list<string>  $workIds
     * @return list<BrowseHubTaskChainRow>
     */
    public function browseHubTasksForWorks(array $workIds): array
    {
        $validWorkIds = self::uniqueValidUuids($workIds);
        if ($validWorkIds === []) {
            return [];
        }

        $tasksTable = SchemaTables::table('tasks');
        $rows = LedgerRow::all(
            "SELECT l.task_id,
                    l.work_id,
                    l.task_kind,
                    l.is_active,
                    t.status,
                    t.transport_tier,
                    t.attempts,
                    t.error_code,
                    t.error_detail,
                    t.context_payload->>'trace_id' AS trace_id,
                    t.created_at::text AS created_at,
                    t.updated_at::text AS updated_at
             FROM prc_browsehub_task_links l
             JOIN {$tasksTable} t ON t.id = l.task_id
             WHERE l.work_id = ANY(?::uuid[])
             ORDER BY l.work_id ASC, t.created_at ASC, l.task_id ASC",
            [self::pgUuidArray($validWorkIds)],
        );

        return array_map(static fn (LedgerRow $row): array => [
            'task_id' => $row->string('task_id'),
            'work_id' => $row->string('work_id'),
            'task_kind' => $row->string('task_kind'),
            'is_active' => $row->bool('is_active'),
            'status' => $row->string('status'),
            'transport_tier' => $row->nullableString('transport_tier'),
            'attempts' => $row->int('attempts'),
            'error_code' => $row->nullableString('error_code'),
            'error_detail' => $row->nullableString('error_detail'),
            'trace_id' => $row->nullableString('trace_id'),
            'created_at' => $row->string('created_at'),
            'updated_at' => $row->string('updated_at'),
        ], $rows);
    }

    /**
     * @param  list<string>  $attemptIds
     * @return list<LlmCallChainRow>
     */
    public function llmCallsForAttempts(array $attemptIds): array
    {
        $validAttemptIds = self::uniqueValidUuids($attemptIds);
        if ($validAttemptIds === []) {
            return [];
        }

        $rows = LedgerRow::all(
            'SELECT physical_call_id,
                    owner_attempt_id,
                    model,
                    api_surface,
                    http_status,
                    finish_reason,
                    outcome,
                    failure_code,
                    timeout_phase,
                    charge_evidence,
                    sent_at::text AS sent_at,
                    response_at::text AS response_at
             FROM llm_provider_calls
             WHERE owner_attempt_id = ANY(?::uuid[])
             ORDER BY owner_attempt_id ASC, ordinal ASC, physical_call_id ASC',
            [self::pgUuidArray($validAttemptIds)],
        );

        return array_map(static fn (LedgerRow $row): array => [
            'physical_call_id' => $row->string('physical_call_id'),
            'owner_attempt_id' => $row->string('owner_attempt_id'),
            'model' => $row->string('model'),
            'api_surface' => $row->string('api_surface'),
            'http_status' => $row->nullableInt('http_status'),
            'finish_reason' => $row->nullableString('finish_reason'),
            'outcome' => $row->nullableString('outcome'),
            'failure_code' => $row->nullableString('failure_code'),
            'timeout_phase' => $row->nullableString('timeout_phase'),
            'charge_evidence' => $row->nullableString('charge_evidence'),
            'sent_at' => $row->nullableString('sent_at'),
            'response_at' => $row->nullableString('response_at'),
        ], $rows);
    }

    /** @return list<WorkChainRow> */
    private function loadWorksForTraceId(string $normalizedTraceId, ?string $alwaysIncludeWorkId): array
    {
        $runRows = LedgerRow::all(
            "SELECT id
             FROM prc_process_runs
             WHERE configuration_snapshot->>'trace_id' = ?
                OR replace(id::text, '-', '') = ?",
            [$normalizedTraceId, $normalizedTraceId],
        );
        $runIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $runRows);

        $workRows = LedgerRow::all(
            "SELECT id
             FROM prc_process_work
             WHERE origin_run_id = ANY(?::uuid[])
                OR replace(id::text, '-', '') = ?",
            [self::pgUuidArray($runIds), $normalizedTraceId],
        );
        $workIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $workRows);

        if ($alwaysIncludeWorkId !== null && ! in_array($alwaysIncludeWorkId, $workIds, true)) {
            $workIds[] = $alwaysIncludeWorkId;
        }

        if ($workIds === []) {
            return [];
        }

        return $this->fetchWorksByIds($workIds);
    }

    /**
     * @param  list<string>  $workIds
     * @return list<WorkChainRow>
     */
    private function fetchWorksByIds(array $workIds): array
    {
        $validWorkIds = self::uniqueValidUuids($workIds);
        if ($validWorkIds === []) {
            return [];
        }

        $rows = LedgerRow::all(
            "SELECT w.id,
                    w.stage,
                    w.state,
                    w.reason_code,
                    w.last_error_code,
                    w.last_failure_attempt_id,
                    w.quarantine_tier,
                    w.origin_run_id,
                    w.procurement_id,
                    w.document_id,
                    w.document_version_id,
                    w.analysis_run_id,
                    w.analysis_window_id,
                    w.execution_attempts,
                    w.item_failures,
                    w.consecutive_deferrals,
                    w.created_at::text AS created_at,
                    w.updated_at::text AS updated_at,
                    r.configuration_snapshot->>'trace_id' AS run_trace_id,
                    r.configuration_snapshot->>'parent_work_id' AS parent_work_id,
                    r.configuration_snapshot->>'source_trace_id' AS source_trace_id,
                    ar.run_role AS analysis_run_role,
                    ar.publication_status AS analysis_publication_status,
                    aw.window_key AS window_key,
                    ar.id::text AS resolved_analysis_run_id,
                    dv.id AS resolved_document_version_id,
                    d.id AS resolved_document_id,
                    COALESCE(w.procurement_id, d.procurement_id) AS resolved_procurement_id
             FROM prc_process_work w
             LEFT JOIN prc_process_runs r ON r.id = w.origin_run_id
             LEFT JOIN prc_analysis_windows aw ON aw.id = w.analysis_window_id
             LEFT JOIN prc_analysis_runs ar ON ar.id = COALESCE(w.analysis_run_id, aw.run_id)
             LEFT JOIN prc_document_versions dv ON dv.id = COALESCE(w.document_version_id, ar.document_version_id)
             LEFT JOIN prc_documents d ON d.id = COALESCE(w.document_id, dv.document_id)
             WHERE w.id = ANY(?::uuid[])
             ORDER BY w.created_at ASC, w.id ASC",
            [self::pgUuidArray($validWorkIds)],
        );

        return array_map(static fn (LedgerRow $row): array => [
            'id' => $row->string('id'),
            'stage' => $row->string('stage'),
            'state' => $row->string('state'),
            'reason_code' => $row->nullableString('reason_code'),
            'last_error_code' => $row->nullableString('last_error_code'),
            'last_failure_attempt_id' => $row->nullableString('last_failure_attempt_id'),
            'quarantine_tier' => $row->nullableString('quarantine_tier'),
            'origin_run_id' => $row->nullableString('origin_run_id'),
            'procurement_id' => $row->nullableInt('procurement_id'),
            'document_id' => $row->nullableInt('document_id'),
            'document_version_id' => $row->nullableInt('document_version_id'),
            'analysis_run_id' => $row->nullableString('analysis_run_id'),
            'analysis_window_id' => $row->nullableString('analysis_window_id'),
            'execution_attempts' => $row->int('execution_attempts'),
            'item_failures' => $row->int('item_failures'),
            'consecutive_deferrals' => $row->int('consecutive_deferrals'),
            'created_at' => $row->string('created_at'),
            'updated_at' => $row->string('updated_at'),
            'run_trace_id' => $row->nullableString('run_trace_id'),
            'parent_work_id' => $row->nullableString('parent_work_id'),
            'source_trace_id' => $row->nullableString('source_trace_id'),
            'analysis_run_role' => $row->nullableString('analysis_run_role'),
            'analysis_publication_status' => $row->nullableString('analysis_publication_status'),
            'window_key' => $row->nullableString('window_key'),
            'resolved_analysis_run_id' => $row->nullableString('resolved_analysis_run_id'),
            'resolved_document_version_id' => $row->nullableInt('resolved_document_version_id'),
            'resolved_document_id' => $row->nullableInt('resolved_document_id'),
            'resolved_procurement_id' => $row->nullableInt('resolved_procurement_id'),
        ], $rows);
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function uniqueValidUuids(array $values): array
    {
        $valid = [];
        foreach ($values as $value) {
            if (self::isUuid($value)) {
                $valid[strtolower($value)] = true;
            }
        }

        return array_keys($valid);
    }

    /** @param list<string> $uuids */
    private static function pgUuidArray(array $uuids): string
    {
        return '{'.implode(',', self::uniqueValidUuids($uuids)).'}';
    }

    /** @param list<int> $ids */
    private static function pgBigintArray(array $ids): string
    {
        $clean = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        return '{'.implode(',', $clean).'}';
    }
}
