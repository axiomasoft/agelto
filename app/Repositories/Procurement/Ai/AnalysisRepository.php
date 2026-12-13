<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Execution\ReanalysisSource;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\DocumentPriorityScorer;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\AnalysisRangeCodec;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;

/** Typed canonical rows, deliberately independent of the legacy AnalysisRun model binding. */
final class AnalysisRepository
{
    private const string WINDOW_SELECT = "SELECT id,run_id,window_key,encode(input_hash,'hex') AS input_hex,
        input_range,input_range_schema_version,expected_coverage,expected_coverage_schema_version FROM prc_analysis_windows";

    private const int WINDOW_BATCH_SIZE = 128;

    public function __construct(
        private readonly DocumentAnalysisRequestRepository $requests,
        private readonly ?DocumentPriorityScorer $priorityScorer = null,
    ) {}

    /**
     * @param  list<int>  $excludeVersionIds
     * @return list<PreparedAnalysisCandidate> Latest complete text for each unplanned current version.
     */
    public function preparedBacklog(array $excludeVersionIds = [], int $limit = 50): array
    {
        return $this->preparedCandidates(excludeVersionIds: $excludeVersionIds, limit: $limit);
    }

    public function preparedCandidate(int $versionId): ?PreparedAnalysisCandidate
    {
        return $this->preparedCandidates($versionId)[0] ?? null;
    }

    /** Same snapshot as preparedCandidate(), but also for a version that already has an analysis run. */
    public function rerunCandidate(int $versionId): ?PreparedAnalysisCandidate
    {
        return $this->preparedCandidates($versionId, includeAnalyzed: true)[0] ?? null;
    }

    /**
     * @param  list<int>  $excludeVersionIds
     * @return list<PreparedAnalysisCandidate>
     */
    private function preparedCandidates(?int $versionId = null, bool $includeAnalyzed = false, array $excludeVersionIds = [], int $limit = 50): array
    {
        $scorer = $this->priorityScorer ?? app(DocumentPriorityScorer::class);
        [$highTokens, $lowTokens] = $scorer->priorityTokens();
        $highTokensJson = json_encode($highTokens, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $lowTokensJson = json_encode($lowTokens, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $dedupFilter = $versionId === null
            ? "AND d.status <> 'deduplicated_sibling' AND d.deduplicated_by_document_id IS NULL"
            : '';
        $analyzedFilter = $includeAnalyzed ? '' : 'AND v.current_analysis_run_id IS NULL AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL';
        $versionFilter = $versionId === null
            ? "AND NOT EXISTS (SELECT 1 FROM prc_process_runs p WHERE p.discovery_outcome='collecting'
                AND p.cancel_requested_at IS NULL AND p.trigger_key LIKE (? || d.id::text || ':%'))"
            : 'AND v.id=?';
        $excludeFilter = '';
        $bindings = [$versionId ?? DocumentAnalysisRequestRepository::TRIGGER_PREFIX];
        if ($versionId === null && $excludeVersionIds !== []) {
            $excludeFilter = 'AND NOT (v.id = ANY(?::bigint[]))';
            $bindings[] = '{'.implode(',', array_map(static fn (int $id): string => (string) $id, array_values(array_unique($excludeVersionIds)))).'}';
        }
        $bindings[] = $highTokensJson;
        $bindings[] = $lowTokensJson;
        $bindings[] = max(1, min($limit, 50));
        $rows = LedgerRow::all(
            "WITH candidates AS (
                SELECT d.id AS document_id, d.head_generation, d.platform_id, d.procurement_id,
                    d.title AS document_title, d.extension AS document_extension,
                    v.id AS version_id, v.analysis_generation,
                    r.id AS representation_id, r.kind AS representation_kind,
                    encode(r.content_hash,'hex') AS hash,
                    encode(r.preparation_recipe_hash,'hex') AS preparation_hash,
                    b.disk AS file_disk, b.object_key AS file_key,
                    COALESCE(
                        NULLIF(LOWER(LTRIM(TRIM(COALESCE(d.extension, '')), '.')), ''),
                        CASE WHEN position('.' IN TRIM(d.title)) > 0
                             THEN LOWER(REGEXP_REPLACE(TRIM(d.title), '^.*\.', ''))
                             ELSE '' END
                    ) AS resolved_ext,
                    lower(trim(d.title)) AS normalized_title,
                    CASE WHEN (r.meta->>'ocr_page_ratio') ~ '^-?[0-9]+(\.[0-9]+)?$'
                         THEN (r.meta->>'ocr_page_ratio')::double precision > 0.5
                         ELSE false END AS is_scanned_pdf
                FROM prc_documents d
                JOIN prc_document_versions v ON v.id=d.current_version_id
                JOIN prc_document_blobs b ON b.id=v.blob_id
                JOIN prc_document_representations r ON r.document_version_id=v.id
                WHERE d.removed_at IS NULL {$analyzedFilter} AND r.range_key='complete' AND r.kind IN ('structured_xml','text_grid','text')
                  AND r.coverage_manifest_schema_version=1
                  AND CASE WHEN jsonb_typeof(r.coverage_manifest->'complete')='boolean' THEN (r.coverage_manifest->>'complete')::boolean ELSE false END
                  AND r.id=(SELECT s.id FROM prc_document_representations s WHERE s.document_version_id=v.id AND s.range_key='complete' AND s.kind IN ('structured_xml','text_grid','text') AND s.coverage_manifest_schema_version=1 AND CASE WHEN jsonb_typeof(s.coverage_manifest->'complete')='boolean' THEN (s.coverage_manifest->>'complete')::boolean ELSE false END ORDER BY CASE s.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, s.id DESC LIMIT 1)
                  {$dedupFilter}
                  {$versionFilter}
                  {$excludeFilter}
             )
             SELECT c.*,
                    CASE
                        WHEN c.representation_kind = 'structured_xml' OR c.resolved_ext IN ('gge','xml','gsfx','arps') THEN 10
                        WHEN c.resolved_ext IN ('docx','doc','rtf') THEN 80
                        WHEN EXISTS (SELECT 1 FROM jsonb_array_elements_text(?::jsonb) AS tok(val) WHERE tok.val <> '' AND strpos(c.normalized_title, tok.val) > 0) THEN
                            CASE
                                WHEN c.representation_kind = 'text_grid' OR c.resolved_ext IN ('xlsx','xls','ods') THEN 20
                                WHEN c.resolved_ext = 'pdf' AND c.is_scanned_pdf THEN 28
                                ELSE 24
                            END
                        WHEN EXISTS (SELECT 1 FROM jsonb_array_elements_text(?::jsonb) AS tok(val) WHERE tok.val <> '' AND strpos(c.normalized_title, tok.val) > 0) THEN 80
                        WHEN strpos(c.normalized_title, 'техническое задание') > 0
                          OR strpos(c.normalized_title, 'техзадание') > 0
                          OR strpos(c.normalized_title, 'тех. задание') > 0
                          OR strpos(c.normalized_title, 'тех задание') > 0
                          OR c.normalized_title ~ '(^|[[:space:]._\(\[-])(тз|tz)($|[[:space:]._\)\]-])' THEN
                            CASE
                                WHEN c.representation_kind = 'text_grid' OR c.resolved_ext IN ('xlsx','xls','ods') THEN 33
                                WHEN c.resolved_ext = 'pdf' AND c.is_scanned_pdf THEN 37
                                ELSE 35
                            END
                        WHEN c.representation_kind = 'text_grid' OR c.resolved_ext IN ('xlsx','xls','ods') THEN 50
                        WHEN c.resolved_ext = 'pdf' AND c.is_scanned_pdf THEN 58
                        ELSE 54
                    END AS priority_score
             FROM candidates c
             ORDER BY priority_score ASC, c.version_id ASC
             LIMIT ?",
            $bindings,
        );

        return array_map(static fn (LedgerRow $row): PreparedAnalysisCandidate => new PreparedAnalysisCandidate(
            documentId: $row->int('document_id'),
            documentVersionId: $row->int('version_id'),
            representationId: $row->int('representation_id'),
            representationHash: new ContentHash($row->string('hash')),
            preparationHash: new ContentHash($row->string('preparation_hash')),
            documentHeadGeneration: $row->int('head_generation'),
            analysisGeneration: $row->int('analysis_generation'),
            platformId: $row->nullableInt('platform_id'),
            procurementId: $row->nullableInt('procurement_id'),
            fileDisk: $row->string('file_disk'),
            fileKey: $row->string('file_key'),
            representationKind: $row->string('representation_kind'),
            documentTitle: $row->string('document_title'),
            documentExtension: $row->nullableString('document_extension'),
        ), $rows);
    }

    /** Serialize competing backlog producers in Document → Version order before creating the run. */
    public function startPreparedRunLocked(int $documentId, AnalysisRunSnapshot $run, bool $manual = false): bool
    {
        CallerTransaction::require('Prepared analysis planning');
        $document = LedgerRow::one(
            'SELECT current_version_id,head_generation,status,deduplicated_by_document_id FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE',
            [$documentId],
        );
        $version = LedgerRow::one(
            'SELECT v.document_id,v.analysis_generation,v.current_analysis_run_id FROM prc_document_versions v
                JOIN prc_document_blobs b ON b.id=v.blob_id
                WHERE v.id=? AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL FOR UPDATE OF v,b',
            [$run->documentVersionId],
        );
        if ($version === null || $document === null
            || (! $manual && ($this->requests->hasPending($documentId)
                || $document->string('status') === DocumentStatus::DeduplicatedSibling->value
                || $document->nullableInt('deduplicated_by_document_id') !== null))
            || $version->int('document_id') !== $documentId
            || $version->nullableString('current_analysis_run_id') !== null
            || $version->int('analysis_generation') + 1 !== $run->expectedAnalysisGeneration
            || $document->nullableInt('current_version_id') !== $run->documentVersionId
            || $document->int('head_generation') !== $run->expectedDocumentHeadGeneration) {
            return false;
        }
        $this->storeRunLocked($run);

        return true;
    }

    /**
     * Atomically creates a reused `prc_analysis_runs` row referencing `$reusedFromRunId` under Document -> Version locks.
     */
    public function startReusedRunLocked(
        int $documentId,
        AnalysisRunSnapshot $run,
        ProcessUuid $reusedFromRunId,
        ?string $complexityTier,
        ?string $analysisTrack,
        string $screeningResultJson,
        int $screeningResultSchemaVersion,
        string $screeningDisposition,
        bool $manual = false,
    ): bool {
        CallerTransaction::require('Reused analysis planning');
        $document = LedgerRow::one(
            'SELECT current_version_id,head_generation,status,deduplicated_by_document_id FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE',
            [$documentId],
        );
        $version = LedgerRow::one(
            'SELECT v.document_id,v.analysis_generation,v.current_analysis_run_id FROM prc_document_versions v
                JOIN prc_document_blobs b ON b.id=v.blob_id
                WHERE v.id=? AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL FOR UPDATE OF v,b',
            [$run->documentVersionId],
        );
        if ($version === null || $document === null
            || (! $manual && ($this->requests->hasPending($documentId)
                || $document->string('status') === DocumentStatus::DeduplicatedSibling->value
                || $document->nullableInt('deduplicated_by_document_id') !== null))
            || $version->int('document_id') !== $documentId
            || $version->nullableString('current_analysis_run_id') !== null
            || $version->int('analysis_generation') + 1 !== $run->expectedAnalysisGeneration
            || $document->nullableInt('current_version_id') !== $run->documentVersionId
            || $document->int('head_generation') !== $run->expectedDocumentHeadGeneration) {
            return false;
        }
        if ($run->runRole !== AnalysisRunRole::Default) {
            throw new \InvalidArgumentException('Default analysis run required.');
        }

        $inserted = DB::affectingStatement(
            "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,recipe_hash,
                generation,expected_document_head_generation,expected_analysis_generation,requested_reason,supersedes_run_id,publication_status,
                declared_coverage,declared_coverage_schema_version,run_role,input_mode,basis_run_id,
                reused_from_run_id,complexity_tier,analysis_track,screening_result,screening_result_schema_version,screening_disposition)
             SELECT ?,v.id,r.id,decode(?,'hex'),?::jsonb,?::smallint,decode(?,'hex'),?,?,?,?,?,'unpublished',
                    ?::jsonb,?::smallint,?,?,?,?,?,?,?::jsonb,?::smallint,?
             FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
             JOIN prc_document_representations r ON r.document_version_id=v.id
             WHERE v.id=? AND r.id=? AND r.content_hash=decode(?,'hex') AND r.preparation_recipe_hash=decode(?,'hex')
               AND d.current_version_id=v.id AND d.head_generation=? AND v.analysis_generation=?",
            [
                $run->id->value,
                $run->representationHash->hex,
                $run->recipe->json,
                AnalysisRecipe::CODEC_VERSION,
                $run->recipe->hash->hex,
                $run->generation,
                $run->expectedDocumentHeadGeneration,
                $run->expectedAnalysisGeneration,
                $run->requestedReason,
                $run->supersedesRunId?->value,
                $run->source === null ? null : CanonicalJson::encode(['source' => $run->source->fields(), 'estimates' => null]),
                $run->source === null ? null : 2,
                $run->runRole->value,
                $run->inputMode->value,
                $run->basisRunId?->value,
                $reusedFromRunId->value,
                $complexityTier,
                $analysisTrack,
                $screeningResultJson,
                $screeningResultSchemaVersion,
                $screeningDisposition,
                $run->documentVersionId,
                $run->representationId,
                $run->representationHash->hex,
                $run->recipe->preparationHash->hex,
                $run->expectedDocumentHeadGeneration,
                $run->expectedAnalysisGeneration - 1,
            ],
        );
        if ($inserted !== 1) {
            throw new \InvalidArgumentException('Reused analysis representation/input/head drift.');
        }

        DB::update('UPDATE prc_document_versions SET analysis_generation=?,current_analysis_run_id=? WHERE id=?', [
            $run->expectedAnalysisGeneration, $run->id->value, $run->documentVersionId,
        ]);

        return true;
    }

    /** Null means the exact command already created its replacement; guards apply to new commands. */
    public function rerunSourceLocked(AnalysisRunSnapshot $previousRun, ProcessUuid $commandRunId): ?ReanalysisSource
    {
        CallerTransaction::require('Manual reanalysis source eligibility');
        $ancestry = LedgerRow::one(
            'SELECT document_id FROM prc_document_versions WHERE id=?',
            [$previousRun->documentVersionId],
        ) ?? throw new \InvalidArgumentException('Missing source version.');
        $documentId = $ancestry->int('document_id');
        // Resolve ancestry without locks, then acquire the same Document → Version → Analysis prefix as finalization.
        $document = LedgerRow::one(
            'SELECT current_version_id,head_generation,platform_id,procurement_id FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE',
            [$documentId],
        ) ?? throw new \InvalidArgumentException('Missing source document.');
        $version = LedgerRow::one(
            'SELECT document_id,analysis_generation,current_analysis_run_id FROM prc_document_versions WHERE id=? FOR UPDATE',
            [$previousRun->documentVersionId],
        ) ?? throw new \InvalidArgumentException('Missing source version.');
        $previousRunRow = LedgerRow::one('SELECT id, reused_from_run_id, input_mode FROM prc_analysis_runs WHERE id=? FOR UPDATE', [$previousRun->id->value]);
        if ($version->int('document_id') !== $documentId) {
            throw new \InvalidArgumentException('Reanalysis source ancestry changed.');
        }
        $replacement = LedgerRow::one(
            'SELECT document_version_id,supersedes_run_id FROM prc_analysis_runs WHERE id=?',
            [$commandRunId->value],
        );
        if ($replacement !== null) {
            if ($replacement->int('document_version_id') !== $previousRun->documentVersionId
                || $replacement->nullableString('supersedes_run_id') !== $previousRun->id->value) {
                throw new \InvalidArgumentException('Reanalysis command identity conflict.');
            }

            return null;
        }
        if ($previousRunRow === null
            || $version->nullableString('current_analysis_run_id') !== $previousRun->id->value
            || $version->int('analysis_generation') !== $previousRun->expectedAnalysisGeneration
            || $document->nullableInt('current_version_id') !== $previousRun->documentVersionId
            || $document->int('head_generation') !== $previousRun->expectedDocumentHeadGeneration
            || $this->hasUnresolvedProviderHistory($previousRun->id)) {
            throw new \InvalidArgumentException('Reanalysis requires the current source and resolved provider history.');
        }
        $screening = LedgerRow::one(
            "SELECT w.id FROM prc_process_work w WHERE w.stage='screening' AND w.document_version_id=?
                AND w.input_revision=?",
            [$previousRun->documentVersionId, $previousRun->expectedAnalysisGeneration],
        );
        $screeningWorkId = $screening !== null ? new WorkId(new ProcessUuid($screening->string('id'))) : null;
        if ($screeningWorkId === null) {
            $isReuseOrAttached = $previousRunRow->nullableString('reused_from_run_id') !== null
                || $previousRunRow->nullableString('input_mode') === AnalysisInputMode::AttachedDocumentDialogue->value;
            if (! $isReuseOrAttached) {
                throw new \InvalidArgumentException('Missing original screening work.');
            }
            $priorScreening = LedgerRow::one(
                "SELECT w.id FROM prc_process_work w WHERE w.stage='screening' AND w.document_version_id=?
                 ORDER BY w.created_at DESC, w.id DESC LIMIT 1",
                [$previousRun->documentVersionId],
            );
            if ($priorScreening !== null) {
                $screeningWorkId = new WorkId(new ProcessUuid($priorScreening->string('id')));
            }
        }
        if ($this->hasUnfinishedAnalysisWork(runId: $previousRun->id, screeningWorkId: $screeningWorkId)) {
            throw new \InvalidArgumentException('Finish or explicitly cancel the current analysis work first.');
        }
        $platformId = $document->nullableInt('platform_id');
        $platformCode = $platformId === null
            ? null
            : (LedgerRow::one('SELECT code FROM prc_platforms WHERE id=?', [$platformId])?->string('code') ?? (string) $platformId);

        return new ReanalysisSource(
            documentHeadGeneration: $document->int('head_generation'),
            nextAnalysisGeneration: $version->int('analysis_generation') + 1,
            previousScreeningWorkId: $screeningWorkId,
            platformId: $platformId,
            cohortKey: $document->nullableInt('procurement_id') === null || $platformCode === null ? 'manual' : 'platform:'.$platformCode,
        );
    }

    private function hasUnresolvedProviderHistory(ProcessUuid $runId): bool
    {
        return LedgerRow::one(
            "SELECT m.id FROM prc_analysis_llm_requests m JOIN llm_provider_calls c ON c.physical_call_id=m.physical_call_id
             JOIN llm_provider_requests q ON q.logical_request_id=c.logical_request_id
             WHERE m.analysis_run_id=? AND (q.state IN ('sending','unknown') OR c.outcome='unknown') LIMIT 1",
            [$runId->value],
        ) !== null;
    }

    private function hasUnfinishedAnalysisWork(ProcessUuid $runId, ?WorkId $screeningWorkId): bool
    {
        if ($screeningWorkId === null) {
            return LedgerRow::one(
                "SELECT w.id FROM prc_process_work w WHERE w.state NOT IN ('succeeded','failed_item','cancelled','superseded')
                 AND (w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?)) LIMIT 1",
                [$runId->value, $runId->value],
            ) !== null;
        }

        return LedgerRow::one(
            "SELECT w.id FROM prc_process_work w WHERE w.state NOT IN ('succeeded','failed_item','cancelled','superseded')
             AND (w.id=? OR w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?)) LIMIT 1",
            [$screeningWorkId->value->value, $runId->value, $runId->value],
        ) !== null;
    }

    /** @return array{representation_id: int, representation_hash: ContentHash, preparation_hash: ContentHash}|null */
    public function currentPreparedRepresentation(int $versionId): ?array
    {
        $row = LedgerRow::one(
            "SELECT r.id AS representation_id, encode(r.content_hash, 'hex') AS hash, encode(r.preparation_recipe_hash, 'hex') AS preparation_hash
             FROM prc_document_representations r
             WHERE r.document_version_id = ?
               AND r.range_key = 'complete'
               AND r.kind IN ('structured_xml', 'text_grid', 'text')
               AND r.coverage_manifest_schema_version = 1
               AND CASE WHEN jsonb_typeof(r.coverage_manifest->'complete') = 'boolean'
                        THEN (r.coverage_manifest->>'complete')::boolean ELSE false END
             ORDER BY CASE r.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, r.id DESC
             LIMIT 1",
            [$versionId],
        );

        return $row === null ? null : [
            'representation_id' => $row->int('representation_id'),
            'representation_hash' => new ContentHash($row->string('hash')),
            'preparation_hash' => new ContentHash($row->string('preparation_hash')),
        ];
    }

    public function sealSourceLocked(AnalysisRunSnapshot $run, PageSourceManifest $source): void
    {
        CallerTransaction::require('Independent original-page source');
        if ($run->source !== null || $source->representationHash != $run->representationHash
            || LedgerRow::one('SELECT id FROM prc_analysis_llm_requests WHERE analysis_run_id=? LIMIT 1', [$run->id->value]) !== null) {
            throw new \LogicException('Source manifest must precede provider authorization.');
        }
        if (DB::update('UPDATE prc_analysis_runs SET declared_coverage=?::jsonb,declared_coverage_schema_version=2 WHERE id=? AND declared_coverage IS NULL',
            [CanonicalJson::encode(['source' => $source->fields(), 'estimates' => null]), $run->id->value]) !== 1) {
            throw new \LogicException('Source manifest sealing CAS failed.');
        }
    }

    public function forScreening(ScreeningInput $input): AnalysisRunSnapshot
    {
        $row = LedgerRow::one("SELECT r.id FROM prc_document_versions v JOIN prc_analysis_runs r ON r.id=v.current_analysis_run_id
            WHERE v.id=? AND r.document_version_id=v.id AND r.representation_hash=decode(?,'hex') AND r.recipe_hash=decode(?,'hex')
              AND r.expected_analysis_generation=v.analysis_generation", [$input->documentVersionId, $input->representationHash->hex, $input->screeningRecipeHash->hex])
            ?? throw new \InvalidArgumentException('Screening run/input/recipe drift.');

        return $this->getRun(new ProcessUuid($row->string('id')));
    }

    /** Caller holds document + version subject locks, after the full applicable early prefix. */
    public function storeRunLocked(AnalysisRunSnapshot $run): void
    {
        CallerTransaction::require('Analysis run creation');
        if ($run->runRole !== AnalysisRunRole::Default) {
            throw new \InvalidArgumentException('Default analysis run required.');
        }
        $this->insertRunLocked($run, $run->expectedAnalysisGeneration - 1);
        DB::update('UPDATE prc_document_versions SET analysis_generation=?,current_analysis_run_id=? WHERE id=?', [
            $run->expectedAnalysisGeneration, $run->id->value, $run->documentVersionId,
        ]);
    }

    public function startCandidateLocked(int $documentId, AnalysisRunSnapshot $run): void
    {
        CallerTransaction::require('Candidate analysis planning');
        $document = LedgerRow::one('SELECT current_version_id FROM prc_documents WHERE id=? FOR UPDATE', [$documentId]);
        $version = LedgerRow::one('SELECT document_id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
        if ($document?->nullableInt('current_version_id') !== $run->documentVersionId || $version?->int('document_id') !== $documentId
            || $run->runRole !== AnalysisRunRole::Candidate || $run->generation !== 1 || ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $run->recipe->llm->provider !== 'agenthub')) {
            throw new \InvalidArgumentException('Invalid candidate source or mode.');
        }
        $this->insertRunLocked($run, $run->expectedAnalysisGeneration);
    }

    private function insertRunLocked(AnalysisRunSnapshot $run, int $currentGeneration): void
    {
        $inserted = DB::affectingStatement("INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,recipe_hash,
            generation,expected_document_head_generation,expected_analysis_generation,requested_reason,supersedes_run_id,publication_status,declared_coverage,declared_coverage_schema_version,run_role,input_mode,basis_run_id)
            SELECT ?,v.id,r.id,decode(?,'hex'),?::jsonb,?::smallint,decode(?,'hex'),?,?,?,?,?,'unpublished',?::jsonb,?::smallint,?,?,?
            FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
            JOIN prc_document_blobs b ON b.id=v.blob_id AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL
            JOIN prc_document_representations r ON r.document_version_id=v.id
            WHERE v.id=? AND r.id=? AND r.content_hash=decode(?,'hex') AND r.preparation_recipe_hash=decode(?,'hex')
              AND d.current_version_id=v.id AND d.head_generation=? AND v.analysis_generation=?", [
            $run->id->value, $run->representationHash->hex, $run->recipe->json, AnalysisRecipe::CODEC_VERSION, $run->recipe->hash->hex,
            $run->generation, $run->expectedDocumentHeadGeneration, $run->expectedAnalysisGeneration, $run->requestedReason, $run->supersedesRunId?->value,
            $run->source === null ? null : CanonicalJson::encode(['source' => $run->source->fields(), 'estimates' => null]), $run->source === null ? null : 2,
            $run->runRole->value, $run->inputMode->value, $run->basisRunId?->value,
            $run->documentVersionId, $run->representationId, $run->representationHash->hex, $run->recipe->preparationHash->hex,
            $run->expectedDocumentHeadGeneration, $currentGeneration,
        ]);
        if ($inserted !== 1) {
            throw new \InvalidArgumentException('Analysis representation/input/head drift.');
        }
    }

    public function reusedFromRunId(ProcessUuid $id): ?ProcessUuid
    {
        $raw = LedgerRow::one('SELECT reused_from_run_id FROM prc_analysis_runs WHERE id=?', [$id->value])?->nullableString('reused_from_run_id');

        return $raw === null ? null : new ProcessUuid($raw);
    }

    public function screenedType(ProcessUuid $run, ContentHash $recipe, ?int $generation = null): AiDocumentType
    {
        // Прямой разбор вложения и копия оконного плана запускаются без скрининга.
        // Если скрининг сохранён, его решение всегда имеет приоритет.
        $row = LedgerRow::one("SELECT generation, CASE
            WHEN screening_disposition='extract' THEN screening_result->>'document_type'
            WHEN screening_result IS NULL AND (recipe_json->>'analyzer_version' LIKE 'estimate-%'
                OR (input_mode=? AND recipe_json->>'analyzer_version'=?)) THEN 'estimate'
            END AS document_type FROM prc_analysis_runs WHERE id=? AND recipe_hash=decode(?, 'hex')", [
            AnalysisInputMode::AttachedDocumentDialogue->value, AttachedEstimateContract::ANALYZER_VERSION, $run->value, $recipe->hex,
        ]);
        if ($row === null || ($generation !== null && $row->int('generation') !== $generation)) {
            return AiDocumentType::Unknown;
        }

        return AiDocumentType::tryFrom($row->nullableString('document_type') ?? '') ?? AiDocumentType::Unknown;
    }

    public function getRun(ProcessUuid $id): AnalysisRunSnapshot
    {
        $row = LedgerRow::one("SELECT *,encode(representation_hash,'hex') AS representation_hex,encode(recipe_hash,'hex') AS recipe_hex FROM prc_analysis_runs WHERE id=?", [$id->value])
            ?? throw new \InvalidArgumentException('Unknown canonical analysis run.');
        $recipe = AnalysisRecipe::restore($row->string('recipe_json'), $row->int('recipe_schema_version'));
        if ($recipe->hash->hex !== $row->string('recipe_hex')) {
            throw new \InvalidArgumentException('Stored analysis recipe hash mismatch.');
        }
        $supersedes = $row->nullableString('supersedes_run_id');

        return new AnalysisRunSnapshot($id, $row->int('document_version_id'), $row->int('representation_id'), new ContentHash($row->string('representation_hex')),
            $recipe, $row->int('generation'), $row->int('expected_document_head_generation'), $row->int('expected_analysis_generation'),
            $row->string('requested_reason'), $supersedes === null ? null : new ProcessUuid($supersedes),
            $row->nullableInt('declared_coverage_schema_version') !== 2 ? null : PageSourceManifest::restore(
                CanonicalJson::encode(PayloadReader::json($row->string('declared_coverage'))->object('source')->object)),
            AnalysisRunRole::from($row->string('run_role')), AnalysisInputMode::from($row->string('input_mode')),
            ($basis = $row->nullableString('basis_run_id')) === null ? null : new ProcessUuid($basis));
    }

    public function storeWindowLocked(AnalysisWindowSnapshot $window): void
    {
        $this->storeWindowsLocked($window->run, [$window]);
    }

    /** @param list<AnalysisWindowSnapshot> $windows */
    public function storeWindowsLocked(AnalysisRunSnapshot $run, array $windows): void
    {
        CallerTransaction::require('Analysis window creation');
        if ($windows === [] || count($windows) > 4096 || $this->getRun($run->id) != $run) {
            throw new \InvalidArgumentException('Analysis run/representation drift.');
        }
        foreach ($windows as $window) {
            if ($window->run != $run) {
                throw new \InvalidArgumentException('Window belongs to a different analysis run.');
            }
        }
        foreach (array_chunk($windows, self::WINDOW_BATCH_SIZE) as $batch) {
            $values = implode(',', array_fill(0, count($batch), "(?,?,?,decode(?,'hex'),?::jsonb,1,?::jsonb,1,'pending',0)"));
            $bindings = [];
            foreach ($batch as $window) {
                array_push($bindings, $window->id->value, $run->id->value, $window->windowKey, $window->inputHash->hex,
                    CanonicalJson::encode($window->range->fields()),
                    CanonicalJson::encode(['estimate_ordinal' => $window->estimateOrdinal, 'anchors' => $window->sourceAnchors]));
            }
            DB::insert("INSERT INTO prc_analysis_windows(id,run_id,window_key,input_hash,input_range,input_range_schema_version,
                expected_coverage,expected_coverage_schema_version,state,checkpoint_version) VALUES {$values}", $bindings);
        }
    }

    public function storeWindowProgressLocked(AnalysisWindowSnapshot $window, ExtractionCheckpoint $checkpoint): void
    {
        CallerTransaction::require('Analysis window progress');
        DB::update(
            // Accepting the last chunk still leaves a live extraction lease.
            "UPDATE prc_analysis_windows SET state='partial',checkpoint_version=checkpoint_version+1 WHERE id=?",
            [$window->id->value],
        );
    }

    /** True means every window is complete and the caller may publish the successor in this transaction. */
    public function completeWindowLocked(AnalysisWindowSnapshot $window): bool
    {
        CallerTransaction::require('Analysis window completion');
        LedgerRow::one('SELECT id FROM prc_analysis_runs WHERE id=? FOR UPDATE', [$window->run->id->value]);
        DB::update("UPDATE prc_analysis_windows SET state='complete' WHERE id=?", [$window->id->value]);
        // Older checkpoints already marked a window complete before its work succeeded.
        $missing = LedgerRow::one(
            "SELECT count(*) AS count FROM prc_analysis_windows aw
             WHERE aw.run_id=? AND (aw.state<>'complete' OR (aw.id<>? AND EXISTS (
                 SELECT 1 FROM prc_process_work w
                 WHERE w.analysis_window_id=aw.id AND w.stage='extraction' AND w.state<>'succeeded'
             )))",
            [$window->run->id->value, $window->id->value],
        );

        return $missing?->int('count') === 0;
    }

    public function getWindow(ProcessUuid $id): AnalysisWindowSnapshot
    {
        $row = LedgerRow::one(self::WINDOW_SELECT.' WHERE id=?', [$id->value])
            ?? throw new \InvalidArgumentException('Unknown analysis window.');

        return $this->restoreWindow($row, $this->getRun(new ProcessUuid($row->string('run_id'))));
    }

    public function windowFor(ExtractionWindowInput $input): AnalysisWindowSnapshot
    {
        $row = LedgerRow::one(self::WINDOW_SELECT.' WHERE run_id=? AND window_key=?', [$input->analysisRunId->value, $input->windowKey])
            ?? throw new \InvalidArgumentException('Missing analysis window.');
        $run = $this->getRun($input->analysisRunId);
        if ($run->recipe->hash != $input->recipeHash) {
            throw new \InvalidArgumentException('Analysis recipe drift.');
        }

        return $this->restoreWindow($row, $run);
    }

    /**
     * Все окна используют один проверенный снимок рецепта и источника в пределах чтения.
     *
     * @return array<string, AnalysisWindowSnapshot>
     */
    public function windowsForRun(AnalysisRunSnapshot $run): array
    {
        if ($this->getRun($run->id) != $run) {
            throw new \InvalidArgumentException('Analysis run/representation drift.');
        }
        $windows = [];
        foreach (LedgerRow::cursor(self::WINDOW_SELECT.' WHERE run_id=? LIMIT 4097', [$run->id->value]) as $row) {
            if (count($windows) >= 4096) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            $windows[$row->string('id')] = $this->restoreWindow($row, $run);
        }

        return $windows;
    }

    private function restoreWindow(LedgerRow $row, AnalysisRunSnapshot $run): AnalysisWindowSnapshot
    {
        if ($row->int('input_range_schema_version') !== 1 || $row->int('expected_coverage_schema_version') !== 1) {
            throw new \InvalidArgumentException('Unknown window codec; create a new analysis.');
        }
        $range = PayloadReader::json($row->string('input_range'));

        $coverage = PayloadReader::json($row->string('expected_coverage'));
        $coverage->keys(['estimate_ordinal', 'anchors']);
        $anchors = [];
        foreach (get_object_vars($coverage->object('anchors')->object) as $anchor => $page) {
            if (! is_string($anchor) || ! is_int($page)) {
                throw new \InvalidArgumentException('Invalid stored anchor.');
            }
            $anchors[$anchor] = $page;
        }
        $window = new AnalysisWindowSnapshot(new ProcessUuid($row->string('id')), $run, $row->string('window_key'),
            AnalysisRangeCodec::restore($range), $coverage->integer('estimate_ordinal'), $anchors);
        if ($window->inputHash->hex !== $row->string('input_hex')) {
            throw new \InvalidArgumentException('Stored window input hash drift.');
        }

        return $window;
    }
}
