<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Projection\RunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\Admission\AdmissionSnapshot;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Telemetry\TraceId;
use Illuminate\Support\Facades\DB;

/** Independent document producers. They create ready work, never admission or queue messages. */
final readonly class DocumentWorkRepository
{
    // The literal prefix and document key match prc_retention_manual_idx. A dynamic LIKE
    // alone causes a full scan of run history per pending document, even with no requests.
    public const string MANUAL_REQUESTS_SQL = <<<'SQL'
        r.kind='manual' AND r.requested_by IS NOT NULL
        AND r.discovery_outcome='collecting' AND r.cancel_requested_at IS NULL
        AND r.trigger_key LIKE 'document-analysis:%'
        SQL;

    public const string OPEN_MANUAL_REQUEST_SQL = self::MANUAL_REQUESTS_SQL."\n".<<<'SQL'
        AND split_part(r.trigger_key, ':', 2)=d.id::text
        AND r.trigger_key LIKE ('document-analysis:' || d.id::text || ':%')
        SQL;

    public function __construct(
        private WorkStoreRepository $works,
        private RunStoreRepository $runs,
        private TransitionRepository $transitions,
        private ProcessTransaction $transactions,
        private PreparePolicy $prepare,
        private ?RunReadRepository $runReads = null,
        private DocumentBackpressure $pressure = new DocumentBackpressure,
    ) {}

    /** @return list<int> */
    public function dueRevalidationDocumentIds(): array
    {
        return array_map(static fn (LedgerRow $row): int => $row->int('id'), LedgerRow::all(
            "SELECT id FROM prc_documents WHERE source_document_key IS NOT NULL AND removed_at IS NULL
            AND current_version_id IS NOT NULL AND next_revalidation_due_at<=clock_timestamp()
            AND NOT EXISTS (SELECT 1 FROM prc_document_versions v JOIN prc_document_blobs b ON b.id=v.blob_id
                WHERE v.id=prc_documents.current_version_id AND b.deletion_marked_at IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM prc_document_versions child JOIN prc_document_blobs cb ON cb.id=child.blob_id
                WHERE child.parent_version_id=prc_documents.current_version_id AND cb.deletion_marked_at IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                AND i.subject_id=prc_documents.id::text AND i.stage='download' AND i.state IN ('active','pending'))
            ORDER BY next_revalidation_due_at,id LIMIT 50",
        ));
    }

    /** New references have no bytes yet. An operator request always takes the manual path. */
    public function hasInitialDemandCapacity(int $limit): bool
    {
        return $limit > 0 && $this->initialSources(1) !== []
            && $this->pressure->current($limit)->initialLimit($limit, true) > 0;
    }

    /** Serialize the count and grant across producers. Never resolve a route inside this transaction. */
    public function grantInitialDownloads(int $limit): int
    {
        if ($limit < 1 || ! $this->pressure->consumersReady()) {
            return 0;
        }

        return $this->transactions->run(function () use ($limit): int {
            $snapshot = $this->lockDemand($limit);
            if ($snapshot === null) {
                return 0;
            }
            $available = $snapshot->initialLimit($limit, true);
            if ($available <= 0) {
                return 0;
            }

            $created = 0;
            foreach ($this->initialSources($available, lock: true) as $documentId) {
                $created += $this->activateSourceLocked($documentId, manualOnly: false, analysisDemand: true);
            }

            return $created;
        });
    }

    private function lockDemand(int $limit): ?AdmissionSnapshot
    {
        if (LedgerRow::one("SELECT 1 WHERE pg_try_advisory_xact_lock(hashtextextended('agelto.analysis_source_demand',0))") === null) {
            return null;
        }

        $snapshot = $this->pressure->snapshot($limit);
        $now = LedgerRow::one('SELECT floor(extract(epoch FROM clock_timestamp())*1000)::bigint AS db_ms');

        return $now === null || $snapshot->expired($now->int('db_ms')) ? null : $snapshot;
    }

    /** The manual producer runs first. Reserve a place for a runnable automatic source. */
    public function grantManualDownloads(int $limit): int
    {
        if ($limit < 1 || ! $this->pressure->consumersReady()) {
            return 0;
        }

        return $this->transactions->run(function () use ($limit): int {
            $snapshot = $this->lockDemand($limit);
            if ($snapshot === null) {
                return 0;
            }
            $competing = $snapshot->automaticStop === null && $this->initialSources(1) !== [];
            $available = $snapshot->initialLimit($limit, false, $competing, $snapshot->manualTurn);
            $created = 0;
            foreach ($this->pendingManualDownloadDocumentIds() as $id) {
                if ($created >= $available) {
                    break;
                }
                $created += $this->activateSourceLocked($id, manualOnly: true, analysisDemand: false);
            }

            return $created;
        });
    }

    /** @return list<int> */
    private function initialSources(int $limit, bool $lock = false): array
    {
        // Correlated probes stop at one match. A semi-join on a new, unanalysed
        // catalogue can scan the whole list for each pending intent before LIMIT.
        return array_map(static fn (LedgerRow $row): int => $row->int('id'), LedgerRow::all(
            "SELECT d.id FROM prc_documents d
             WHERE d.current_version_id IS NULL AND d.removed_at IS NULL AND d.failed_permanently=false
               AND d.source_document_key IS NOT NULL AND d.access_descriptor IS NOT NULL
               AND (SELECT true FROM prc_procurement_documents pd
                    JOIN prc_procurements p ON p.id=pd.procurement_id AND p.platform_id=d.platform_id
                    WHERE pd.document_id=d.id AND pd.removed_at IS NULL LIMIT 1)
               AND (SELECT true FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                   AND i.subject_id=d.id::text AND i.stage='download' AND i.state='pending' LIMIT 1)
               AND NOT EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                   AND i.subject_id=d.id::text AND i.stage='download' AND i.state='active')
               AND NOT EXISTS (SELECT 1 FROM prc_process_runs r WHERE ".self::OPEN_MANUAL_REQUEST_SQL.')
             ORDER BY d.id LIMIT ?'.($lock ? ' FOR UPDATE OF d SKIP LOCKED' : ''),
            [$limit],
        ));
    }

    /**
     * A grant holds a slot only while the download or its current version has active work.
     *
     * @return list<string> One stage per occupied initial demand slot.
     */
    public static function initialSourceStages(int $limit): array
    {
        if (config()->boolean('documents.backpressure.classified')) {
            return (new DocumentBackpressure)->current()->stages($limit);
        }

        return array_map(static fn (LedgerRow $row): string => $row->string('slot_stage'), LedgerRow::all(
            self::initialSourceStagesSql(), [$limit],
        ));
    }

    public static function initialSourceStagesSql(): string
    {
        // "screening" is the shared analysis slot, through the last publication window.
        // Include the interval between a head change and creation of its next work.
        // A terminal fault releases this slot but remains subject to global depth limits.
        // Start from indexed live jobs, not every historical run. Multiple windows
        // count once per version. Include archive children and revalidation jobs.
        return <<<'SQL'
            WITH jobs AS MATERIALIZED (
                SELECT stage,document_id,origin_run_id,document_version_id,analysis_window_id,analysis_run_id
                FROM prc_process_work WHERE (state IN ('ready','deferred') OR state='admitted' OR state='running')
                    AND stage IN ('download','prepare','screening','extraction','publication')
            ), current_heads AS (
                SELECT DISTINCT v.id AS version_id, d.id AS document_id, d.status
                FROM jobs j
                LEFT JOIN prc_analysis_windows win ON win.id=j.analysis_window_id
                LEFT JOIN prc_analysis_runs a ON a.id=coalesce(win.run_id,j.analysis_run_id)
                JOIN prc_document_versions v ON v.id=coalesce(a.document_version_id,j.document_version_id)
                JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
                WHERE j.stage<>'download' AND d.removed_at IS NULL AND NOT d.failed_permanently
                    AND d.deduplicated_by_document_id IS NULL
                    AND (a.id IS NULL OR a.id=v.current_analysis_run_id)
                    AND (d.source_document_key IS NOT NULL OR d.parent_document_id IS NOT NULL)
            )
            SELECT 'download' AS slot_stage, coalesce(r.configuration_snapshot->>'initial_manual'='true',false) AS manual
            FROM jobs j
            JOIN prc_documents d ON d.id=j.document_id
            LEFT JOIN prc_process_runs r ON r.id=j.origin_run_id
            WHERE j.stage='download' AND d.removed_at IS NULL AND NOT d.failed_permanently
            UNION ALL
            SELECT CASE WHEN h.status='downloaded' THEN 'prepare' ELSE 'screening' END, false
            FROM current_heads h
            UNION ALL
            SELECT CASE WHEN d.status='downloaded' THEN 'prepare' ELSE 'screening' END, false
            FROM prc_documents d
            JOIN prc_document_versions v ON v.id=d.current_version_id
            WHERE d.status IN ('downloaded','prepared') AND d.removed_at IS NULL AND NOT d.failed_permanently
                AND d.deduplicated_by_document_id IS NULL
                AND (d.source_document_key IS NOT NULL OR d.parent_document_id IS NOT NULL)
                AND (d.status='downloaded' OR v.current_analysis_run_id IS NULL)
                AND NOT EXISTS (SELECT 1 FROM prc_process_work item WHERE item.document_version_id=v.id
                    AND item.stage=CASE WHEN d.status='downloaded' THEN 'prepare' ELSE 'screening' END)
                AND NOT EXISTS (SELECT 1 FROM current_heads h WHERE h.version_id=v.id)
            LIMIT ?
            SQL;
    }

    /** @return list<LedgerRow> */
    public function orphanedInitialDownloads(): array
    {
        // Never retire a running transfer or a valid grant paused only by the global switches.
        return LedgerRow::all("SELECT w.id,w.document_id,w.transition_seq,d.head_generation
            FROM prc_process_work w JOIN prc_documents d ON d.id=w.document_id
            JOIN prc_operation_intents i ON i.id=w.intent_id AND i.state='active'
            WHERE w.stage='download' AND w.state IN ('ready','deferred')
              AND d.current_version_id IS NULL AND d.removed_at IS NULL AND d.source_document_key IS NOT NULL
              AND d.head_generation=w.input_revision
              AND NOT (".DocumentAccessReadRepository::LIVE_REFERENCE_SQL.'
                  AND ('.DocumentAccessReadRepository::INITIAL_GRANT_SQL.' OR '.DocumentAccessReadRepository::MANUAL_DOWNLOAD_SQL.'))
            ORDER BY w.updated_at,w.id LIMIT 10');
    }

    public function stillOrphaned(WorkId $workId, int $sequence): bool
    {
        CallerTransaction::require('Revalidate orphaned download');

        return LedgerRow::one("SELECT w.id FROM prc_process_work w JOIN prc_documents d ON d.id=w.document_id
            WHERE w.id=? AND w.transition_seq=? AND w.stage='download' AND w.state IN ('ready','deferred')
              AND d.current_version_id IS NULL AND d.head_generation=w.input_revision
              AND NOT EXISTS (SELECT FROM prc_analysis_llm_requests ar WHERE ar.work_id=w.id)
              AND NOT (".DocumentAccessReadRepository::LIVE_REFERENCE_SQL.'
                  AND ('.DocumentAccessReadRepository::INITIAL_GRANT_SQL.' OR '.DocumentAccessReadRepository::MANUAL_DOWNLOAD_SQL.'))',
            [$workId->value->value, $sequence]) !== null;
    }

    /** @return list<int> */
    public function pendingDownloadDocumentIds(): array
    {
        return $this->pendingDownloads(false);
    }

    /** @return list<int> */
    public function pendingManualDownloadDocumentIds(): array
    {
        return $this->pendingDownloads(true);
    }

    /** @return list<int> */
    private function pendingDownloads(bool $manualOnly): array
    {
        // An uncorrelated existence check can rule out the entire manual poll
        // using a partial run index before scanning any documents.
        $scope = $manualOnly
            ? 'EXISTS (SELECT 1 FROM prc_process_runs r WHERE '.self::MANUAL_REQUESTS_SQL.')'
            : 'd.current_version_id IS NOT NULL';

        return array_map(static fn (LedgerRow $row): int => $row->int('id'), LedgerRow::all(
            'SELECT d.id FROM prc_documents d
             LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
             LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
             WHERE d.removed_at IS NULL AND '.$scope.'
               AND '.DocumentAccessReadRepository::LIVE_REFERENCE_SQL."
               AND EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                   AND i.subject_id=d.id::text AND i.stage='download' AND i.state='pending')
               AND NOT EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                   AND i.subject_id=d.id::text AND i.stage='download' AND i.state='active')
               AND ((?::boolean = false AND b.deletion_marked_at IS NULL) OR EXISTS (
                   SELECT 1 FROM prc_process_runs r WHERE ".self::OPEN_MANUAL_REQUEST_SQL."
                     AND r.configuration_snapshot->>'document_id'=d.id::text
                     AND (b.deletion_marked_at IS NULL OR (b.evicted_at IS NOT NULL
                         AND r.configuration_snapshot->>'restore_version_id'=v.id::text))
               ))
             ORDER BY d.id LIMIT 50",
            [$manualOnly],
        ));
    }

    /**
     * Existing blocked/failed prepare work is not recreated by polling.
     * Excludes expanded, unprocessable, prepared, ignored, failed, and deduplicated siblings.
     *
     * @return list<int>
     */
    public function missingPreparationDocumentIds(): array
    {
        if ($this->prepare->settingsUnavailable) {
            return [];
        }

        return array_map(static fn (LedgerRow $row): int => $row->int('id'), LedgerRow::all(
            "SELECT d.id
            FROM prc_documents d
            JOIN prc_document_versions v ON v.id = d.current_version_id
            WHERE d.removed_at IS NULL
              AND d.current_version_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM prc_document_blobs b WHERE b.id=v.blob_id AND b.deletion_marked_at IS NOT NULL)
              AND d.status = 'downloaded'
              AND d.failed_permanently = false
              AND d.deduplicated_by_document_id IS NULL
              AND (
                  d.parent_document_id IS NULL
                  OR EXISTS (
                      SELECT 1
                      FROM prc_documents p
                      WHERE p.id = d.parent_document_id
                        AND p.removed_at IS NULL
                        AND p.status IN ('expanded', 'prepared')
                        AND p.current_version_id = v.parent_version_id
                  )
              )
              AND NOT EXISTS (
                  SELECT 1 FROM prc_process_work w
                  WHERE w.stage = 'prepare'
                    AND w.document_version_id = d.current_version_id
                    AND w.input_payload->>'preparation_recipe_hash' = ?
              )
            ORDER BY d.id
            LIMIT 50",
            [$this->prepare->hash->hex],
        ));
    }

    /** @return list<LedgerRow> */
    public function preparationStorageWaits(?ProcessUuid $afterId = null, int $limit = 50): array
    {
        if ($this->prepare->settingsUnavailable) {
            return [];
        }

        return LedgerRow::all("SELECT w.id, d.id AS document_id, d.head_generation, b.disk, b.object_key
            FROM prc_process_work w
            JOIN prc_document_versions v ON v.id=w.document_version_id
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
            JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE w.stage='prepare' AND w.state='deferred' AND w.reason_code='storage_unavailable'
              AND d.removed_at IS NULL AND d.source_document_key IS NOT NULL AND b.deletion_marked_at IS NULL
              AND w.input_payload->>'preparation_recipe_hash'=?
              AND (?::uuid IS NULL OR w.id > ?::uuid)
              AND NOT EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.stage='download'
                  AND i.subject_kind='prc_documents' AND i.subject_id=d.id::text
                  AND i.state IN ('active', 'pending'))
            ORDER BY w.id LIMIT ?", [$this->prepare->hash->hex, $afterId?->value, $afterId?->value, max(1, min(100, $limit))]);
    }

    /** Revalidate due/head/policy under the document lock in the caller's transaction. */
    public function allocateRevalidationLocked(int $documentId, ProcessUuid $intentId): ?ProcessUuid
    {
        CallerTransaction::require('Document revalidation allocation');
        $head = LedgerRow::one('SELECT current_version_id,head_generation,acquisition_cycle_seq FROM prc_documents WHERE id=?
                AND source_document_key IS NOT NULL AND removed_at IS NULL AND current_version_id IS NOT NULL
                AND next_revalidation_due_at<=clock_timestamp() FOR UPDATE', [$documentId]);
        if ($head === null || $this->markedSourceLocked($head->int('current_version_id')) !== null
            || LedgerRow::one('SELECT child.id FROM prc_document_versions child
                JOIN prc_document_blobs cb ON cb.id=child.blob_id
                WHERE child.parent_version_id=? AND cb.deletion_marked_at IS NOT NULL LIMIT 1', [$head->int('current_version_id')]) !== null
            || LedgerRow::one("SELECT id FROM prc_operation_intents WHERE stage='download'
                AND subject_kind='prc_documents' AND subject_id=? AND state IN ('active','pending')", [(string) $documentId]) !== null) {
            return null;
        }

        return $this->scheduleDownloadLocked($head, $documentId, $intentId)
            ?? throw new \LogicException('Missing initial acquisition policy.');
    }

    /** Read after locking the document. Marking also requires that lock. */
    public function markedSourceLocked(?int $versionId): ?LedgerRow
    {
        CallerTransaction::require('Document source retention check');

        return $versionId === null ? null : LedgerRow::one('SELECT b.evicted_at IS NOT NULL AS evicted, b.deletion_generation
            FROM prc_document_versions v JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE v.id=? AND b.deletion_marked_at IS NOT NULL', [$versionId]);
    }

    /** Only the open operator request bound to this exact version may restore an evicted source. */
    private function downloadAllowedLocked(LedgerRow $head, int $documentId, ?ProcessUuid $requestId = null): bool
    {
        $version = $head->nullableInt('current_version_id');
        $marked = $this->markedSourceLocked($version);
        if ($marked === null) {
            return true;
        }
        if (! $marked->bool('evicted')) {
            return false;
        }
        $manual = $this->restoreRequestLocked($documentId, $head->int('current_version_id'));

        return $manual !== null && ($requestId === null || $manual->string('id') === $requestId->value);
    }

    private function restoreRequestLocked(int $documentId, int $version): ?LedgerRow
    {
        return LedgerRow::one("SELECT id FROM prc_process_runs
            WHERE kind='manual' AND trigger_key LIKE ? AND requested_by IS NOT NULL
              AND discovery_outcome='collecting' AND cancel_requested_at IS NULL
              AND configuration_snapshot->>'restore_version_id'=? FOR UPDATE",
            ['document-analysis:'.$documentId.':%', (string) $version]);
    }

    /** Join an existing download or schedule one recovery cycle per request. */
    public function ensureAnalysisDownloadLocked(int $documentId, ProcessUuid $requestId, int $headGeneration): bool
    {
        CallerTransaction::require('Analysis source recovery');
        $head = LedgerRow::one('SELECT d.current_version_id, d.head_generation, d.acquisition_cycle_seq, v.current_analysis_run_id
            FROM prc_documents d LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
            WHERE d.id=? AND d.source_document_key IS NOT NULL AND d.removed_at IS NULL FOR UPDATE OF d', [$documentId]);
        if ($head === null || $head->int('head_generation') !== $headGeneration
            || ! $this->downloadAllowedLocked($head, $documentId, $requestId)) {
            return false;
        }
        // An automatic candidate may have completed analysis before we acquired the head lock.
        if ($head->nullableString('current_analysis_run_id') !== null
            && $this->restoreRequestLocked($documentId, $head->int('current_version_id'))?->string('id') !== $requestId->value) {
            return false;
        }
        if (LedgerRow::one("SELECT id FROM prc_operation_intents WHERE stage='download'
            AND subject_kind='prc_documents' AND subject_id=? AND state IN ('active','pending')", [(string) $documentId]) !== null) {
            return true;
        }

        $intentId = ProcessUuid::derived('analysis-download:'.$requestId->value);

        // A terminal cycle must not be replayed automatically for the same request.
        return LedgerRow::one('SELECT id FROM prc_operation_intents WHERE id=?', [$intentId->value]) === null
            && $this->scheduleDownloadLocked($head, $documentId, $intentId) !== null;
    }

    /** Восстановление исходника не возвращает автоматически байты прежнего представления. */
    public function needsRepresentationRestore(int $versionId): bool
    {
        return LedgerRow::one('SELECT 1 FROM prc_document_versions v
            JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id
            JOIN prc_document_representations r ON r.id=a.representation_id
            JOIN prc_document_blobs b ON b.id=r.blob_id
            WHERE v.id=? AND b.deletion_marked_at IS NOT NULL', [$versionId]) !== null;
    }

    public function preparationEnded(int $versionId): bool
    {
        if ($this->prepare->settingsUnavailable) {
            return false;
        }

        $latest = LedgerRow::one("SELECT state FROM prc_process_work WHERE stage='prepare' AND document_version_id=?
            AND input_payload->>'preparation_recipe_hash'=? ORDER BY created_at DESC,id DESC LIMIT 1", [$versionId, $this->prepare->hash->hex]);

        return in_array($latest?->string('state'), ['succeeded', 'failed_item', 'cancelled', 'superseded'], true);
    }

    private function scheduleDownloadLocked(LedgerRow $head, int $documentId, ProcessUuid $intentId): ?ProcessUuid
    {
        $prior = LedgerRow::one("SELECT encode(semantic_policy_hash,'hex') AS semantic,encode(access_policy_hash,'hex') AS access
                FROM prc_operation_intents WHERE stage='download' AND subject_kind='prc_documents' AND subject_id=?
                ORDER BY cycle_seq DESC LIMIT 1", [(string) $documentId]);
        if ($prior === null) {
            return null;
        }
        $cycle = $head->int('acquisition_cycle_seq') + 1;
        $this->works->storeIntent(
            id: $intentId,
            intentKey: ContentHash::of('document-acquisition:'.$documentId.':'.$cycle),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $documentId),
            semanticPolicyHash: new ContentHash($prior->string('semantic')),
            accessPolicyHash: new ContentHash($prior->string('access')),
            cycleSeq: $cycle,
            expectedHeadGeneration: $head->int('head_generation'),
            state: IntentState::Pending,
        );
        DB::update("UPDATE prc_operation_intents SET pending_reason='handler_not_activated' WHERE id=?", [$intentId->value]);
        DB::update('UPDATE prc_documents SET acquisition_cycle_seq=?,next_revalidation_due_at=NULL WHERE id=?', [$cycle, $documentId]);

        return $intentId;
    }

    public function activate(int $documentId, bool $manualOnly = false): int
    {
        return $this->transactions->run(fn (): int => $this->activateLocked($documentId, $manualOnly));
    }

    public function activateLocked(int $documentId, bool $manualOnly = false): int
    {
        return $this->activateSourceLocked($documentId, $manualOnly, analysisDemand: false);
    }

    private function activateSourceLocked(int $documentId, bool $manualOnly, bool $analysisDemand): int
    {
        CallerTransaction::require('Download activation');
        $document = LedgerRow::one('SELECT d.id,d.current_version_id,d.head_generation,d.platform_id FROM prc_documents d
            WHERE d.id=? AND d.removed_at IS NULL AND '.DocumentAccessReadRepository::LIVE_REFERENCE_SQL.' FOR UPDATE OF d', [$documentId]);
        if ($document === null
            || ($analysisDemand && $document->nullableInt('current_version_id') !== null)
            || (! $analysisDemand && ! $manualOnly && $document->nullableInt('current_version_id') === null)
            || ! $this->downloadAllowedLocked($document, $documentId)
            || ($manualOnly && LedgerRow::one("SELECT id FROM prc_process_runs
                WHERE kind='manual' AND requested_by IS NOT NULL AND trigger_key LIKE ?
                  AND configuration_snapshot->>'document_id'=? AND discovery_outcome='collecting'
                  AND cancel_requested_at IS NULL FOR UPDATE", ['document-analysis:'.$documentId.':%', (string) $documentId]) === null)
            || LedgerRow::one("SELECT id FROM prc_operation_intents WHERE subject_kind='prc_documents'
            AND subject_id=? AND stage='download' AND state='active'", [(string) $documentId]) !== null) {
            return 0;
        }
        $intent = LedgerRow::one("SELECT id,encode(access_policy_hash,'hex') AS access FROM prc_operation_intents
            WHERE subject_kind='prc_documents' AND subject_id=? AND stage='download' AND state='pending'
            ORDER BY cycle_seq,id LIMIT 1 FOR UPDATE", [(string) $documentId]);
        if ($intent === null) {
            return 0;
        }
        $id = new ProcessUuid($intent->string('id'));
        DB::update("UPDATE prc_operation_intents SET state='active',pending_reason=NULL,expected_head_generation=? WHERE id=?",
            [$document->int('head_generation'), $id->value]);
        $this->createLocked(new DownloadInput($documentId, $id, $document->int('head_generation'), new ContentHash($intent->string('access'))),
            $document->int('head_generation'), $document->int('platform_id'), $id, analysisDemand: $analysisDemand);

        return 1;
    }

    public function prepare(int $documentId, ?int $requestedBy = null, bool $manual = false): int
    {
        if (! $this->resolvePreparationRecipe()) {
            return 0;
        }

        return $this->transactions->run(function () use ($documentId, $requestedBy, $manual): int {
            $head = LedgerRow::one('SELECT current_version_id,head_generation,platform_id FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE', [$documentId]);
            if ($head === null || $head->nullableInt('current_version_id') === null
                || $this->markedSourceLocked($head->int('current_version_id')) !== null) {
                return 0;
            }

            return $this->createLocked(new PrepareInput($head->int('current_version_id'), $this->prepare->hash), $head->int('head_generation'), $head->int('platform_id'), null, $requestedBy, $manual) ? 1 : 0;
        });
    }

    /**
     * Enqueues a manual preparation (or re-preparation) for the document's current version,
     * Ordinary commands return false on replay or conflict. For a member restore,
     * true means keep the request pending while another parent worker finishes.
     */
    public function reprepare(int $documentId, ProcessUuid $commandId, int $actorId, ?int $archiveVersionId = null): bool
    {
        if (! $this->resolvePreparationRecipe()) {
            return false;
        }

        return $this->transactions->run(function () use ($documentId, $commandId, $actorId, $archiveVersionId): bool {
            $head = LedgerRow::one('SELECT current_version_id,head_generation,platform_id,status FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE', [$documentId]);
            if ($head === null || $head->nullableInt('current_version_id') === null
                || $this->markedSourceLocked($head->int('current_version_id')) !== null) {
                return false;
            }

            $versionId = $head->int('current_version_id');
            if ($archiveVersionId !== null && ($versionId !== $archiveVersionId || $head->string('status') !== 'expanded')) {
                return false;
            }
            $commandTriggerKey = ($archiveVersionId === null ? 'document-reprepare:' : 'archive-member-restore:').$commandId->value;
            $intentId = ProcessUuid::derived('reprepare-intent:'.$commandId->value);
            $manualRetryKey = ContentHash::of('manual-retry:v1:'.$commandId->value)->hex;
            if (LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key = ?', [$commandTriggerKey]) !== null) {
                // A concurrent reconcile scheduled the repair after our file snapshot.
                return $archiveVersionId !== null;
            }
            if (LedgerRow::one("SELECT id FROM prc_operation_intents WHERE id = ? OR intent_key = decode(?, 'hex')", [$intentId->value, $manualRetryKey]) !== null) {
                return false;
            }

            $input = new PrepareInput($versionId, $this->prepare->hash);
            // Active, blocked, or unresolved failed_item work must never be bypassed by reprepare().
            $blocking = LedgerRow::one(
                "SELECT w.id,w.state
                 FROM prc_process_work w
                 WHERE w.stage = 'prepare'
                   AND w.document_version_id = ?
                   AND (
                       w.state IN ('ready', 'admitted', 'running', 'deferred', 'blocked')
                       OR (
                           w.state = 'failed_item'
                           AND NOT EXISTS (
                               SELECT 1 FROM prc_process_work s
                               WHERE s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text
                           )
                       )
                   )
                 LIMIT 1",
                [$versionId],
            );
            if ($blocking !== null) {
                // Serialize concurrent member restores for one archive. Unresolved faults need an operator.
                return $archiveVersionId !== null && $blocking->string('state') !== 'failed_item';
            }

            $previous = LedgerRow::one(
                "SELECT id FROM prc_process_work
                 WHERE stage = 'prepare' AND document_version_id = ?
                 ORDER BY created_at DESC, id DESC LIMIT 1",
                [$versionId],
            );

            if ($previous === null) {
                return $this->createLocked($input, $head->int('head_generation'), $head->int('platform_id'), null, $actorId, true, null, $commandTriggerKey);
            }

            $identity = new WorkIdentity($input, $intentId, new WorkId(new ProcessUuid($previous->string('id'))));
            $key = $identity->key()->hex;
            if (LedgerRow::one("SELECT id FROM prc_process_work WHERE work_key=decode(?,'hex')", [$key]) !== null) {
                return false;
            }

            $activeIntent = LedgerRow::one(
                "SELECT id FROM prc_operation_intents WHERE stage='prepare' AND subject_kind='prc_document_versions' AND subject_id=? AND state='active'",
                [(string) $versionId],
            );
            if ($activeIntent !== null) {
                return false;
            }

            $this->works->storeIntent(
                id: $intentId,
                intentKey: $identity->key(),
                stage: StageCode::Prepare,
                subject: new SubjectKey(SubjectKind::DocumentVersion, $versionId),
                semanticPolicyHash: $this->prepare->hash,
                accessPolicyHash: $this->prepare->hash,
                cycleSeq: 1,
                expectedHeadGeneration: $head->int('head_generation'),
                state: IntentState::Active,
            );

            return $this->createLocked($input, $head->int('head_generation'), $head->int('platform_id'), $intentId, $actorId, true, $identity, $commandTriggerKey);
        });
    }

    /** Called by the fenced download finalizer, atomically with immutable revision publication. */
    /** @phpstan-impure Resolves settings outside publication and memoizes a successful read. */
    public function resolvePreparationRecipe(): bool
    {
        return ! $this->prepare->settingsUnavailable;
    }

    public function prepareLocked(int $versionId, int $generation, int $platformId, ?ContentHash $recipe = null): bool
    {
        CallerTransaction::require('Prepare production');

        // Download succeeds independently. DocumentFeeder will schedule missing work
        // after the settings backend recovers. Archive children inherit the sealed recipe.
        $recipe ??= $this->prepare->resolvedHash();

        return $recipe !== null && $this->createLocked(new PrepareInput($versionId, $recipe), $generation, $platformId, null);
    }

    private function createLocked(WorkInput $input, int $generation, int $platformId, ?ProcessUuid $intent, ?int $requestedBy = null, bool $manual = false, ?WorkIdentity $identity = null, ?string $runTriggerKey = null, bool $analysisDemand = false): bool
    {
        $document = $input instanceof DownloadInput
            ? LedgerRow::one('SELECT id, procurement_id, parent_document_id, current_version_id FROM prc_documents WHERE id=?', [$input->documentId])
            : LedgerRow::one('SELECT d.id, d.procurement_id, d.parent_document_id, v.parent_version_id FROM prc_documents d JOIN prc_document_versions v ON v.document_id=d.id WHERE v.id=?',
                [$input instanceof PrepareInput ? $input->documentVersionId : throw new \LogicException('Unsupported producer input.')]);
        $platformCode = LedgerRow::one('SELECT code FROM prc_platforms WHERE id=?', [$platformId])?->string('code') ?? (string) $platformId;
        $cohort = $document?->nullableInt('procurement_id') === null ? 'manual' : 'platform:'.$platformCode;
        $identity ??= new WorkIdentity($input);
        $key = $identity->key()->hex;
        if (LedgerRow::one("SELECT id FROM prc_process_work WHERE work_key=decode(?,'hex')", [$key]) !== null) {
            return false;
        }
        $id = new WorkId(ProcessUuid::derived('document-work:'.$key));
        $run = $runTriggerKey !== null ? ProcessUuid::derived($runTriggerKey) : ProcessUuid::derived('document-run:'.$key);
        $configuration = ['pipeline' => 'documents', 'version' => 1];
        $runReads = $this->runReads ?? new RunReadRepository;
        if ($manual) {
            $configuration['trace_id'] = TraceId::fromUuid($run);
            if ($identity->retryOfWorkId !== null) {
                $configuration['parent_work_id'] = $identity->retryOfWorkId->value->value;
            }
        } elseif ($input instanceof DownloadInput) {
            $procurementId = $document?->nullableInt('procurement_id');
            $parent = $procurementId !== null ? $runReads->latestDetailTraceForProcurement($procurementId) : null;
            if ($parent !== null) {
                $configuration['trace_id'] = $parent['trace_id'];
                $configuration['parent_work_id'] = $parent['work_id'];
            } else {
                $configuration['trace_id'] = TraceId::fromUuid($run);
            }
        } else {
            $documentId = $document?->nullableInt('id');
            $parent = $documentId !== null ? $runReads->latestDocumentTraceForDocument($documentId) : null;
            if ($parent === null && $document !== null) {
                $parentVersionId = $document->nullableInt('parent_version_id');
                if ($parentVersionId !== null) {
                    $parent = $runReads->latestPrepareTraceForDocumentVersion($parentVersionId);
                }
                if ($parent === null && ($parentDocumentId = $document->nullableInt('parent_document_id')) !== null) {
                    $parent = $runReads->latestDocumentTraceForDocument($parentDocumentId);
                }
            }
            if ($parent !== null) {
                $configuration['trace_id'] = $parent['trace_id'];
                $configuration['parent_work_id'] = $parent['work_id'];
            } else {
                $configuration['trace_id'] = TraceId::fromUuid($run);
            }
        }
        if ($analysisDemand) {
            $configuration['analysis_demand'] = true;
        } elseif ($input instanceof DownloadInput && $document?->nullableInt('current_version_id') === null) {
            $configuration['initial_manual'] = true;
        }
        if ($input instanceof DownloadInput) {
            $source = LedgerRow::one('SELECT v.id,b.deletion_generation,b.deletion_marked_at
                FROM prc_documents d JOIN prc_document_versions v ON v.id=d.current_version_id
                JOIN prc_document_blobs b ON b.id=v.blob_id WHERE d.id=?', [$input->documentId]);
            if ($source !== null) {
                $request = $this->restoreRequestLocked($input->documentId, $source->int('id'));
                if ($request !== null) {
                    $configuration['restore_request_id'] = $request->string('id');
                    $configuration['restore_deletion_generation'] = $source->int('deletion_generation');
                } elseif ($source->nullableString('deletion_marked_at') !== null) {
                    throw new \LogicException('Missing locked restore owner.');
                }
            }
        }
        $this->runs->storeRun($run, $manual ? RunKind::Manual : RunKind::Profile, $runTriggerKey ?? ('document:'.$key), null,
            new VersionedPayload(json_encode($configuration, JSON_THROW_ON_ERROR), 1), $requestedBy,
            ProcessUuid::derived('document-run-event:'.$run->value), ProcessUuid::derived('document-run-project:'.$run->value));
        $this->works->storeWork(new StoreWorkData(
            id: $id,
            input: $input,
            inputRevision: $generation,
            intentId: $intent,
            cohortKey: $cohort,
            platformId: $platformId,
            originRunId: $run,
            priority: 100,
            eventId: ProcessUuid::derived('document-event:'.$key),
            projectionMessageId: ProcessUuid::derived('document-project:'.$key),
            identity: $identity,
        ));
        $this->works->linkRun($run, $id, RunWorkRelation::Created, AccountingRole::Required);
        DB::update("UPDATE prc_process_runs SET discovery_outcome='complete',discovery_closed_at=clock_timestamp(),transition_seq=2 WHERE id=?", [$run->value]);
        $this->transitions->recordRun(new TransitionData(
            eventId: ProcessUuid::derived('document-close:'.$run->value),
            projectionMessageId: ProcessUuid::derived('document-close-project:'.$run->value),
            entityId: $run,
            entitySeq: 2,
            previousState: 'collecting',
            newState: 'complete',
            reasonCode: null,
            actor: ActorKind::System,
        ));

        return true;
    }
}
