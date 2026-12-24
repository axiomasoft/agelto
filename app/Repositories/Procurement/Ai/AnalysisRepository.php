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
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Authority\CohortKey;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\Execution\PreparedAnalysisQuery;
use App\Repositories\Procurement\Ai\Execution\PreparedIrInput;
use App\Repositories\Procurement\Ai\Recipes\AnalysisRecipeRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Document\DocumentPriorityScorer;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\AnalysisRangeCodec;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Support\Facades\DB;

/** Typed canonical rows, deliberately independent of the legacy AnalysisRun model binding. */
final class AnalysisRepository
{
    private const string WINDOW_SELECT = "SELECT id,run_id,window_key,encode(input_hash,'hex') AS input_hex,
        input_range,input_range_schema_version,expected_coverage,expected_coverage_schema_version FROM prc_analysis_windows";

    private const int WINDOW_BATCH_SIZE = 128;

    /** @var list<string> */
    private const array NON_RERUNNABLE_BLOCKED_REASONS = [
        BlockedReason::Paused->value,
        BlockedReason::HandlerHold->value,
        BlockedReason::HandlerNotActivated->value,
        BlockedReason::HandlerFaultLimit->value,
    ];

    public function __construct(
        private readonly DocumentAnalysisRequestRepository $requests,
        private readonly ?DocumentPriorityScorer $priorityScorer = null,
        private readonly ?AnalysisRecipeRepository $recipes = null,
    ) {}

    /** @return \Generator<int,non-empty-list<PreparedAnalysisCandidate>> */
    public function preparedPages(int $maxPages): \Generator
    {
        yield from $this->preparedQuery()->pages($maxPages);
    }

    public function preparedCandidate(int $versionId): ?PreparedAnalysisCandidate
    {
        return $this->preparedQuery()->fetch(versionId: $versionId);
    }

    /** Same snapshot as preparedCandidate(), but also for a version that already has an analysis run. */
    public function rerunCandidate(int $versionId): ?PreparedAnalysisCandidate
    {
        return $this->preparedQuery()->fetch(versionId: $versionId, includeAnalyzed: true);
    }

    private function preparedQuery(): PreparedAnalysisQuery
    {
        $scorer = $this->priorityScorer ?? app(DocumentPriorityScorer::class);

        return new PreparedAnalysisQuery(...$scorer->priorityRules());
    }

    private function recipes(): AnalysisRecipeRepository
    {
        return $this->recipes ?? app(AnalysisRecipeRepository::class);
    }

    /** Оба пути берут блокировки в порядке документ → версия и оригинал. */
    private function lockPreparedSource(int $documentId, AnalysisRunSnapshot $run, bool $manual): bool
    {
        $document = LedgerRow::one(
            'SELECT current_version_id,head_generation,status,deduplicated_by_document_id FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE',
            [$documentId],
        );
        if ($document === null
            || $document->nullableInt('current_version_id') !== $run->documentVersionId
            || $document->int('head_generation') !== $run->expectedDocumentHeadGeneration
            || (! $manual && ($document->string('status') === DocumentStatus::DeduplicatedSibling->value
                || $document->nullableInt('deduplicated_by_document_id') !== null
                || $this->requests->hasPending($documentId)))) {
            return false;
        }

        return LedgerRow::one(
            'SELECT v.id FROM prc_document_versions v
                JOIN prc_document_blobs b ON b.id=v.blob_id
                WHERE v.id=? AND v.document_id=? AND v.current_analysis_run_id IS NULL AND v.analysis_generation=?
                  AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL FOR UPDATE OF v,b',
            [$run->documentVersionId, $documentId, $run->expectedAnalysisGeneration - 1],
        ) !== null;
    }

    /** Serialize competing backlog producers in Document → Version order before creating the run. */
    public function startPreparedRunLocked(int $documentId, AnalysisRunSnapshot $run, bool $manual = false): bool
    {
        CallerTransaction::require('Prepared analysis planning');
        if (! $this->lockPreparedSource($documentId, $run, $manual)) {
            return false;
        }
        if (str_starts_with($run->requestedReason, PreparedIrInput::PREFIX) && ! PreparedIrInput::matchesLocked($run)) {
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
        if (! $this->lockPreparedSource($documentId, $run, $manual)) {
            return false;
        }
        // План мог появиться после чтения источника копирования.
        if (str_starts_with($run->requestedReason, PreparedIrInput::PREFIX)
            || (config()->boolean('intel.ir.enabled') && config()->boolean('intel.ir.region_dispatch')
                && DB::table('prc_analysis_regions')->where('document_version_id', $run->documentVersionId)
                    ->where('prepared_hash', $run->representationHash->hex)->exists())) {
            return false;
        }
        if ($run->runRole !== AnalysisRunRole::Default) {
            throw new \InvalidArgumentException('Default analysis run required.');
        }

        $this->recipes()->ensureLocked($run->recipe->hash, $run->recipe->json);

        $inserted = DB::affectingStatement(
            "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_schema_version,recipe_hash,
                generation,expected_document_head_generation,expected_analysis_generation,requested_reason,supersedes_run_id,publication_status,
                declared_coverage,declared_coverage_schema_version,run_role,input_mode,basis_run_id,
                reused_from_run_id,complexity_tier,analysis_track,screening_result,screening_result_schema_version,screening_disposition)
             SELECT ?,v.id,r.id,decode(?,'hex'),?::smallint,decode(?,'hex'),?,?,?,?,?,'unpublished',
                    ?::jsonb,?::smallint,?,?,?,?,?,?,?::jsonb,?::smallint,?
             FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
             JOIN prc_document_representations r ON r.document_version_id=v.id
             WHERE v.id=? AND r.id=? AND r.content_hash=decode(?,'hex') AND r.preparation_recipe_hash=decode(?,'hex')
               AND d.current_version_id=v.id AND d.head_generation=? AND v.analysis_generation=?",
            [
                $run->id->value,
                $run->representationHash->hex,
                AnalysisRecipe::CODEC_VERSION,
                $run->recipe->hash->hex,
                $run->generation,
                $run->expectedDocumentHeadGeneration,
                $run->expectedAnalysisGeneration,
                $run->requestedReason,
                $run->supersedesRunId?->value,
                $run->source === null ? null : CanonicalJson::encode(['source' => $run->source->fields(), 'estimates' => null]),
                $run->source === null ? null : ($run->source->positions === null ? 2 : 3),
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
            "SELECT w.id FROM prc_process_work w WHERE w.stage='".StageCode::Screening->value."' AND w.document_version_id=?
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
                "SELECT w.id FROM prc_process_work w WHERE w.stage='".StageCode::Screening->value."' AND w.document_version_id=?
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
            cohortKey: $document->nullableInt('procurement_id') === null || $platformCode === null ? CohortKey::MANUAL : CohortKey::platform($platformCode),
        );
    }

    public function effectiveRunIdForVersion(int $documentVersionId, ?string $fallbackRunId, bool $isActiveProjection = true): ProcessUuid
    {
        if ($isActiveProjection) {
            $currentRun = LedgerRow::one(
                'SELECT current_analysis_run_id FROM prc_document_versions WHERE id=?',
                [$documentVersionId],
            )?->nullableString('current_analysis_run_id');
            if ($currentRun !== null) {
                return new ProcessUuid($currentRun);
            }
        }

        return new ProcessUuid($fallbackRunId
            ?? throw new \InvalidArgumentException('Для повторного анализа нужен текущий результат.'));
    }

    /**
     * Inspects unfinished work and provider state preventing manual reanalysis of `$runId`,
     * distinguishing safely cancelable `blocked` work from active in-flight work or unsettled
     * provider calls (`unknown` / `sending`).
     *
     * @return array{
     *     has_unresolved_provider: bool,
     *     has_in_flight: bool,
     *     cancelable_blocked_works: list<array{id: string, transition_seq: int}>,
     *     uncancelable_blocked_reasons: list<string>,
     * }
     */
    public function analyzeRerunBlockers(ProcessUuid $runId): array
    {
        $run = $this->getRun($runId);
        $hasUnresolvedProvider = $this->hasUnresolvedProviderHistory($runId);

        $screening = LedgerRow::one(
            "SELECT w.id FROM prc_process_work w WHERE w.stage='".StageCode::Screening->value."' AND w.document_version_id=?
                AND w.input_revision=?",
            [$run->documentVersionId, $run->expectedAnalysisGeneration],
        );
        $screeningWorkId = $screening !== null ? $screening->string('id') : null;
        if ($screeningWorkId === null) {
            $runRow = LedgerRow::one('SELECT reused_from_run_id, input_mode FROM prc_analysis_runs WHERE id=?', [$runId->value]);
            $isReuseOrAttached = $runRow !== null && (
                $runRow->nullableString('reused_from_run_id') !== null
                || $runRow->nullableString('input_mode') === AnalysisInputMode::AttachedDocumentDialogue->value
            );
            if ($isReuseOrAttached) {
                $screeningWorkId = LedgerRow::one(
                    "SELECT w.id FROM prc_process_work w WHERE w.stage='".StageCode::Screening->value."' AND w.document_version_id=?
                     ORDER BY w.created_at DESC, w.id DESC LIMIT 1",
                    [$run->documentVersionId],
                )?->string('id');
            }
        }

        $workStateTerminal = WorkStateSql::TERMINAL;
        $unfinished = $screeningWorkId === null
            ? LedgerRow::all(
                "SELECT w.id, w.state, w.reason_code, w.transition_seq FROM prc_process_work w
                 WHERE w.state NOT IN ({$workStateTerminal})
                   AND (w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?))",
                [$runId->value, $runId->value],
            )
            : LedgerRow::all(
                "SELECT w.id, w.state, w.reason_code, w.transition_seq FROM prc_process_work w
                 WHERE w.state NOT IN ({$workStateTerminal})
                   AND (w.id=? OR w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?))",
                [$screeningWorkId, $runId->value, $runId->value],
            );

        $hasInFlight = false;
        $cancelableBlockedWorks = [];
        $uncancelableBlockedReasons = [];
        foreach ($unfinished as $work) {
            if ($work->string('state') !== WorkState::Blocked->value) {
                $hasInFlight = true;

                continue;
            }

            $reason = $work->nullableString('reason_code');
            if ($reason !== null && in_array($reason, self::NON_RERUNNABLE_BLOCKED_REASONS, true)) {
                $uncancelableBlockedReasons[] = $reason;

                continue;
            }

            $cancelableBlockedWorks[] = [
                'id' => $work->string('id'),
                'transition_seq' => $work->int('transition_seq'),
            ];
        }

        return [
            'has_unresolved_provider' => $hasUnresolvedProvider,
            'has_in_flight' => $hasInFlight,
            'cancelable_blocked_works' => $cancelableBlockedWorks,
            'uncancelable_blocked_reasons' => array_values(array_unique($uncancelableBlockedReasons)),
        ];
    }

    private function hasUnresolvedProviderHistory(ProcessUuid $runId): bool
    {
        $receiptOutcomeUnknown = ReceiptOutcome::Unknown->value;
        $requestUnknown = ProviderRequestState::Unknown->value;
        $requestSending = ProviderRequestState::Sending->value;

        return LedgerRow::one(
            "SELECT m.id FROM prc_analysis_llm_requests m JOIN llm_provider_calls c ON c.physical_call_id=m.physical_call_id
             JOIN llm_provider_requests q ON q.logical_request_id=c.logical_request_id
             WHERE m.analysis_run_id=? AND (q.state IN ('{$requestSending}','{$requestUnknown}') OR c.outcome='{$receiptOutcomeUnknown}') LIMIT 1",
            [$runId->value],
        ) !== null;
    }

    private function hasUnfinishedAnalysisWork(ProcessUuid $runId, ?WorkId $screeningWorkId): bool
    {
        if ($screeningWorkId === null) {
            $workStateTerminal = WorkStateSql::TERMINAL;

            return LedgerRow::one(
                "SELECT w.id FROM prc_process_work w WHERE w.state NOT IN ({$workStateTerminal})
                 AND (w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?)) LIMIT 1",
                [$runId->value, $runId->value],
            ) !== null;
        }

        $workStateTerminal = WorkStateSql::TERMINAL;

        return LedgerRow::one(
            "SELECT w.id FROM prc_process_work w WHERE w.state NOT IN ({$workStateTerminal})
             AND (w.id=? OR w.analysis_run_id=? OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=?)) LIMIT 1",
            [$screeningWorkId->value->value, $runId->value, $runId->value],
        ) !== null;
    }

    /** @return array{representation_id: int, representation_hash: ContentHash, preparation_hash: ContentHash}|null */
    public function currentPreparedRepresentation(int $versionId): ?array
    {
        return PreparedAnalysisQuery::currentRepresentation($versionId);
    }

    public function sealSourceLocked(AnalysisRunSnapshot $run, PageSourceManifest $source): void
    {
        CallerTransaction::require('Independent original-page source');
        if ($run->source !== null || $source->representationHash != $run->representationHash
            || LedgerRow::one('SELECT id FROM prc_analysis_llm_requests WHERE analysis_run_id=? LIMIT 1', [$run->id->value]) !== null) {
            throw new \LogicException('Source manifest must precede provider authorization.');
        }
        if (DB::update('UPDATE prc_analysis_runs SET declared_coverage=?::jsonb,declared_coverage_schema_version=? WHERE id=? AND declared_coverage IS NULL',
            [CanonicalJson::encode(['source' => $source->fields(), 'estimates' => null]), $source->positions === null ? 2 : 3, $run->id->value]) !== 1) {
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
            || $run->runRole !== AnalysisRunRole::Candidate || $run->generation !== 1 || ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $run->recipe->llm->provider !== BuiltinProvider::AgentHub->value)) {
            throw new \InvalidArgumentException('Invalid candidate source or mode.');
        }
        $this->insertRunLocked($run, $run->expectedAnalysisGeneration);
    }

    private function insertRunLocked(AnalysisRunSnapshot $run, int $currentGeneration): void
    {
        $this->recipes()->ensureLocked($run->recipe->hash, $run->recipe->json);

        $inserted = DB::affectingStatement("INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_schema_version,recipe_hash,
            generation,expected_document_head_generation,expected_analysis_generation,requested_reason,supersedes_run_id,publication_status,declared_coverage,declared_coverage_schema_version,run_role,input_mode,basis_run_id)
            SELECT ?,v.id,r.id,decode(?,'hex'),?::smallint,decode(?,'hex'),?,?,?,?,?,'unpublished',?::jsonb,?::smallint,?,?,?
            FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
            JOIN prc_document_blobs b ON b.id=v.blob_id AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL
            JOIN prc_document_representations r ON r.document_version_id=v.id
            WHERE v.id=? AND r.id=? AND r.content_hash=decode(?,'hex') AND r.preparation_recipe_hash=decode(?,'hex')
              AND d.current_version_id=v.id AND d.head_generation=? AND v.analysis_generation=?", [
            $run->id->value, $run->representationHash->hex, AnalysisRecipe::CODEC_VERSION, $run->recipe->hash->hex,
            $run->generation, $run->expectedDocumentHeadGeneration, $run->expectedAnalysisGeneration, $run->requestedReason, $run->supersedesRunId?->value,
            $run->source === null ? null : CanonicalJson::encode(['source' => $run->source->fields(), 'estimates' => null]), $run->source === null ? null : ($run->source->positions === null ? 2 : 3),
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
        $row = LedgerRow::one("SELECT r.generation, CASE
            WHEN r.screening_disposition='extract' THEN r.screening_result->>'document_type'
            WHEN r.screening_result IS NULL AND (d.recipe_json->>'analyzer_version' <> ? OR r.run_role='candidate')
                AND (d.recipe_json->>'analyzer_version' LIKE 'estimate-%'
                OR (r.input_mode=? AND d.recipe_json->>'analyzer_version'=?)) THEN 'estimate'
            END AS document_type
            FROM prc_analysis_runs r
            JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
            WHERE r.id=? AND r.recipe_hash=decode(?, 'hex')", [
            AnalysisRecipe::POSITION_ANALYZER, AnalysisInputMode::AttachedDocumentDialogue->value, AttachedEstimateContract::ANALYZER_VERSION, $run->value, $recipe->hex,
        ]);
        if ($row === null || ($generation !== null && $row->int('generation') !== $generation)) {
            return AiDocumentType::Unknown;
        }

        return AiDocumentType::tryFrom($row->nullableString('document_type') ?? '') ?? AiDocumentType::Unknown;
    }

    public function getRun(ProcessUuid $id): AnalysisRunSnapshot
    {
        $row = LedgerRow::one(
            "SELECT r.*, d.recipe_json::text AS resolved_recipe_json,
                    encode(r.representation_hash,'hex') AS representation_hex,
                    encode(r.recipe_hash,'hex') AS recipe_hex
             FROM prc_analysis_runs r
             JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
             WHERE r.id=?",
            [$id->value],
        ) ?? throw new \InvalidArgumentException('Unknown canonical analysis run.');
        $recipe = AnalysisRecipe::restore($row->string('resolved_recipe_json'), $row->int('recipe_schema_version'));
        if ($recipe->hash->hex !== $row->string('recipe_hex')) {
            throw new \InvalidArgumentException('Stored analysis recipe hash mismatch.');
        }
        $supersedes = $row->nullableString('supersedes_run_id');

        return new AnalysisRunSnapshot($id, $row->int('document_version_id'), $row->int('representation_id'), new ContentHash($row->string('representation_hex')),
            $recipe, $row->int('generation'), $row->int('expected_document_head_generation'), $row->int('expected_analysis_generation'),
            $row->string('requested_reason'), $supersedes === null ? null : new ProcessUuid($supersedes),
            ! in_array($row->nullableInt('declared_coverage_schema_version'), [2, 3], true) ? null : PageSourceManifest::restore(
                CanonicalJson::encode(PayloadReader::json($row->string('declared_coverage'))->object('source')->object)),
            AnalysisRunRole::from($row->string('run_role')), AnalysisInputMode::from($row->string('input_mode')),
            ($basis = $row->nullableString('basis_run_id')) === null ? null : new ProcessUuid($basis));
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
            $values = implode(',', array_fill(0, count($batch), "(?,?,?,decode(?,'hex'),?::jsonb,?,?::jsonb,1,'pending',0)"));
            $bindings = [];
            foreach ($batch as $window) {
                array_push($bindings, $window->id->value, $run->id->value, $window->windowKey, $window->inputHash->hex,
                    CanonicalJson::encode($window->range->fields()), $window->range instanceof PositionRange ? 2 : 1,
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
                 WHERE w.analysis_window_id=aw.id AND w.stage='".StageCode::Extraction->value."' AND w.state<>'".WorkState::Succeeded->value."'
             )))",
            [$window->run->id->value, $window->id->value],
        );

        return $missing?->int('count') === 0;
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
        if (! in_array($row->int('input_range_schema_version'), [1, 2], true) || $row->int('expected_coverage_schema_version') !== 1) {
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
        if (($window->range instanceof PositionRange) !== ($row->int('input_range_schema_version') === 2) || $window->inputHash->hex !== $row->string('input_hex')) {
            throw new \InvalidArgumentException('Stored window input hash drift.');
        }

        return $window;
    }
}
