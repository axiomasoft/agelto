<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Admission;

use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\BlockDisposition;
use App\Enums\Procurement\Document\DocumentHoldClass;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Document\Storage\RetentionStorageSnapshot;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Document\Admission\BlockRegistry;

/** Rebuildable from current heads. A work item may have only a window FK. */
final class DocumentHolds
{
    /** Logical bytes per current source, independently of analysis disposition and deduplication.
     * Do not fetch intel or S3 from the admission transaction. GC always rechecks the payload.
     */
    public static function quarantineBytes(): string
    {
        $unprocessable = DocumentStatus::Unprocessable->value;
        $expanded = DocumentStatus::Expanded->value;
        $prepared = DocumentStatus::Prepared->value;
        $inventory = ArchiveInventory::RELEASABLE;
        $proof = RetentionStorageSnapshot::proof();

        return <<<SQL
            SELECT coalesce(sum(v.size_bytes),0)::bigint
            FROM prc_documents d
            JOIN prc_document_versions v ON v.id=d.current_version_id
            JOIN prc_document_blobs b ON b.id=v.blob_id AND b.evicted_at IS NULL
            WHERE d.status='{$unprocessable}' OR d.failed_permanently OR d.deduplication_reason='archive_companion'
              OR (d.status='{$expanded}' AND NOT EXISTS (
                  SELECT FROM prc_document_version_runtime_states i
                  WHERE i.document_version_id=v.id AND i.namespace='archive_inventory' AND ({$inventory})))
              OR (
                d.status='{$prepared}' AND NOT EXISTS (
                    SELECT FROM prc_document_version_runtime_states proof
                    WHERE proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
                      AND {$proof}
                      AND proof.payload->>'prepared'=encode(v.content_hash,'hex')
                      AND proof.payload->>'prepared'=(
                          SELECT encode(r.content_hash,'hex') FROM prc_document_representations r
                          WHERE r.document_version_id=v.id AND r.range_key='complete'
                            AND (v.current_analysis_run_id IS NULL OR r.id=(
                                SELECT a.representation_id FROM prc_analysis_runs a
                                WHERE a.id=v.current_analysis_run_id AND a.document_version_id=v.id))
                          ORDER BY r.id DESC LIMIT 1)))
            SQL;
    }

    public const string PREPARED = "FROM prc_documents d
        JOIN prc_document_versions v ON v.id=d.current_version_id
        LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id
        WHERE d.status='".DocumentStatus::Prepared->value."' AND d.removed_at IS NULL AND NOT d.failed_permanently
          AND d.deduplicated_by_document_id IS NULL
          AND (a.screening_disposition IS NULL
               OR (a.screening_disposition='".ScreeningDisposition::Extract->value."' AND a.publication_status<>'".PublicationStatus::Published->value."'))";

    public static function query(): string
    {
        $manual = DocumentWorkRepository::MANUAL_REQUESTS_SQL;
        $prepared = self::PREPARED;

        $holdOperator = DocumentHoldClass::Operator->value;
        $holdAwaitingResume = DocumentHoldClass::AwaitingResume->value;
        $dispositionGate = BlockDisposition::Gate->value;
        $holdActive = DocumentHoldClass::Active->value;
        $dispositionActive = BlockDisposition::Active->value;
        $blockedInvalidRecipeConfiguration = BlockedReason::InvalidRecipeConfiguration->value;
        $stageScreening = StageCode::Screening->value;
        $workBlocked = WorkState::Blocked->value;
        $stagePublication = StageCode::Publication->value;
        $stageExtraction = StageCode::Extraction->value;
        $workStateTerminal = WorkStateSql::TERMINAL;

        return <<<SQL
            WITH heads AS (
                SELECT v.id, v.size_bytes, a.id AS run_id, encode(a.recipe_hash,'hex') AS recipe,
                    encode(a.representation_hash,'hex') AS representation,
                    (a.expected_analysis_generation=v.analysis_generation
                     AND a.expected_document_head_generation=d.head_generation) AS current_run,
                    d.id::text IN (SELECT split_part(r.trigger_key, ':', 2)
                        FROM prc_process_runs r WHERE $manual AND r.trigger_key LIKE 'document-analysis:%:%') AS manual
                $prepared
            ), items AS (
                SELECT w.id,w.stage,w.state,w.reason_code,w.due_at,w.transition_seq,w.document_version_id,
                    w.analysis_run_id,w.analysis_window_id,win.run_id AS window_run,
                    w.input_payload->>'screening_recipe_hash' AS screening_recipe,
                    w.input_payload->>'representation_hash' AS representation,
                    w.input_payload->>'recipe_hash' AS recipe
                FROM prc_process_work w LEFT JOIN prc_analysis_windows win ON win.id=w.analysis_window_id
                WHERE w.stage IN ('{$stageScreening}','{$stageExtraction}','{$stagePublication}')
                  AND w.state NOT IN ({$workStateTerminal})
            ), links AS (
                SELECT h.id AS version_id,w.id AS work_id FROM heads h JOIN items w ON w.document_version_id=h.id
                UNION
                SELECT h.id,w.id FROM heads h JOIN items w ON w.analysis_run_id=h.run_id
                UNION
                SELECT h.id,w.id FROM heads h JOIN items w ON w.window_run=h.run_id
            ), evidence AS (
                SELECT h.id,h.size_bytes,h.manual,w.id AS work_id,w.state,w.reason_code,w.due_at,
                    w.transition_seq,ar.attempt_id,ar.physical_call_id,
                    CASE WHEN w.id IS NULL OR w.state<>'{$workBlocked}' OR ar.work_id IS NOT NULL
                          OR (w.document_version_id IS NOT NULL AND w.document_version_id<>h.id)
                          OR (w.analysis_run_id IS NOT NULL AND w.analysis_run_id IS DISTINCT FROM h.run_id)
                          OR (w.analysis_window_id IS NOT NULL AND w.window_run IS DISTINCT FROM h.run_id)
                          OR (w.stage<>'{$stageScreening}' AND w.analysis_run_id IS NULL AND w.window_run IS NULL)
                          OR h.current_run IS NOT TRUE
                          OR (w.stage='{$stageScreening}' AND (w.screening_recipe IS DISTINCT FROM h.recipe
                              OR w.representation IS DISTINCT FROM h.representation))
                          OR (w.stage<>'{$stageScreening}' AND w.recipe IS DISTINCT FROM h.recipe)
                         THEN '{$dispositionActive}'
                         ELSE coalesce((?::jsonb)->>w.reason_code,'{$dispositionActive}') END AS kind,
                    CASE WHEN w.reason_code='{$blockedInvalidRecipeConfiguration}' THEN 'recipe:' || h.recipe
                         ELSE w.stage || ':' || w.reason_code END AS gate_key
                FROM heads h LEFT JOIN links l ON l.version_id=h.id LEFT JOIN items w ON w.id=l.work_id
                LEFT JOIN prc_analysis_llm_requests ar ON ar.work_id=w.id AND ar.recovery_active
            ), holds AS (
                SELECT id, size_bytes, CASE
                    WHEN bool_or(manual OR kind='{$dispositionActive}') THEN '{$holdActive}'
                    WHEN bool_or(kind='{$dispositionGate}') THEN '{$holdAwaitingResume}'
                    ELSE '{$holdOperator}' END AS class
                FROM evidence GROUP BY id,size_bytes
            )
            SQL;
    }

    public static function registry(): string
    {
        return json_encode(BlockRegistry::all(), JSON_THROW_ON_ERROR);
    }

    /** @return list<LedgerRow> */
    public static function evidence(int $versionId): array
    {
        return LedgerRow::all(self::query().' SELECT e.*,h.class FROM evidence e JOIN holds h USING(id) WHERE e.id=? ORDER BY work_id',
            [self::registry(), $versionId]);
    }
}
