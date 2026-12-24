<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\HybridExcelExtractionOutcome;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ColumnMapperSemanticValidator;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Tracks\Hybrid\MapperPreview;
use App\Services\Procurement\Extraction\Tracks\Hybrid\MapperProgress;
use App\Services\Procurement\Extraction\Tracks\Hybrid\SheetAssessment;
use App\Services\Procurement\Extraction\Tracks\Hybrid\WorkbookEvaluator;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Трек 2а выполняет один вызов column_mapper и передаёт разбор книги в WorkbookEvaluator.
 * При эскалации сохраняет локальные строки только для манифеста exact.
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 * @phpstan-import-type AttachedResource from AttachedEstimateContract
 * @phpstan-import-type AttachedModifier from AttachedEstimateContract
 * @phpstan-import-type AttachedPassport from AttachedEstimateContract
 */
final readonly class HybridExcelTrack
{
    public const string ESCALATION_ERROR_THRESHOLD = SheetAssessment::ESCALATION_ERROR_THRESHOLD;

    public const string ESCALATION_REASON = 'hybrid_mapper_escalated';

    public const string PROVENANCE_KIND = 'hybrid_excel_mapper';

    public const int MAX_PREVIEW_CHARS = MapperPreview::MAX_PREVIEW_CHARS;

    public const int DEFAULT_HEAD_ROWS = 30;

    public const int DEFAULT_TAIL_ROWS = 25;

    public function __construct(
        private AnalysisRepresentation $representation,
        private ?DeterministicSpreadsheetEstimateParser $parser = null,
        private ?AttachedEstimateContract $contract = null,
        private ?SpreadsheetSheetFilter $sheetFilter = null,
        private ?EstimateParsingSettings $settings = null,
        private ?ComplexityGuard $complexityGuard = null,
        private ?AnalysisGeneration $generation = null,
        private ?StructuredCallExecutor $executor = null,
        private ?StructuredTaskValidator $validator = null,
        private ?AnalysisAssetRecovery $assetRecovery = null,
        private ?AnalysisSendPolicy $sendPolicy = null,
        private ?AnalysisRequestRepository $requests = null,
        private ?ParsingDictionaryRepository $dictionaries = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function supports(AnalysisRunSnapshot $run): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $row = $this->inputs->kind($run->representationId);

        return $row?->string('kind') === RepresentationKind::TextGrid->value;
    }

    /**
     * Checks whether a screened run is eligible to execute Track 2a Hybrid Excel Mapper
     * during the screening stage (requires text_grid representation, ComplexityGuard Track 2a,
     * and TaskPurpose::ColumnMapper pinned in the run's recipe).
     */
    public function isEligibleForRun(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
    ): bool {
        if ((! $screening instanceof ScreeningOutputV2 && ! $screening instanceof ScreeningResult) || ! $this->supports($run)) {
            return false;
        }

        try {
            $run->recipe->tasks->task(TaskPurpose::ColumnMapper);
        } catch (\InvalidArgumentException) {
            return false;
        }

        $metrics = $this->loadRoutingMetrics($run->representationId);
        $guard = ($this->complexityGuard ?? new ComplexityGuard($this->settings))->evaluate($screening, $metrics);

        return in_array($guard->analysisTrack, [
            ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
            ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED,
        ], true);
    }

    /**
     * Builds the bounded structural multi-sheet preview for the 1-call `column_mapper` LLM step.
     */
    public function buildMapperPreviewForRun(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): string
    {
        $row = $this->inputs->spreadsheetMetadata($run->representationId);

        $textGrid = $this->representation->text(run: $run, context: $context);
        $meta = TrackMetadata::decodeJsonObject($row?->nullableString('meta'));
        if ($row?->nullableString('filename') !== null) {
            $meta['filename'] = $row->nullableString('filename');
        }

        return $this->buildMapperPreview($textGrid, $meta);
    }

    /**
     * Builds a bounded sample of headers, complete positions, layout changes and totals
     * with 0-based row indices so `column_mapper` v2 can map every sheet in a single cheap call.
     *
     * @param  array<string, mixed>  $meta
     */
    public function buildMapperPreview(
        string $textGrid,
        array $meta = [],
        ?int $headRows = null,
        ?int $tailRows = null,
    ): string {
        [$defaultHead, $defaultTail] = $this->previewRowLimits();
        $head = max(5, $headRows ?? $defaultHead);
        $tail = max(5, $tailRows ?? $defaultTail);

        $filter = $this->sheetFilter ?? new SpreadsheetSheetFilter;
        $decodedSheets = DeterministicSpreadsheetEstimateParser::decodeTextGridSheets($textGrid);

        $filteredOut = [];
        $candidateSheets = [];

        foreach ($decodedSheets as $sheet) {
            if ($sheet['rows'] === []) {
                continue;
            }
            if ($filter->isServiceSheet($sheet['name']) && ! $filter->isSmetaRuStructured($sheet['name'])) {
                $filteredOut[] = $sheet['name'];

                continue;
            }
            $candidateSheets[] = $sheet;
        }

        return (new MapperPreview)->build($textGrid, $meta, $candidateSheets, $filteredOut, $head, $tail);
    }

    /**
     * Builds the strict `StructuredTask<ColumnMapperOutput>` for `TaskPurpose::ColumnMapper`.
     *
     * @return StructuredTask<ColumnMapperOutput>
     */
    public function buildMapperTask(
        ?TaskSnapshot $pinned = null,
        ?PromptComposer $prompts = null,
        ?PromptScopeRegistry $scopes = null,
    ): StructuredTask {
        $schema = new CanonicalSchema((new JsonSchemaGenerator)->generate(ColumnMapperOutput::class, canonical: true));
        if ($pinned !== null) {
            return new StructuredTask(
                responseType: ColumnMapperOutput::class,
                prompt: $pinned->prompt,
                purpose: TaskPurpose::ColumnMapper,
                validator: new ColumnMapperSemanticValidator,
                schema: $schema,
            );
        }

        $composer = $prompts ?? app(PromptComposer::class);
        $scopeRegistry = $scopes ?? app(PromptScopeRegistry::class);
        $step = $scopeRegistry->promptStepFor(AiDocumentType::Estimate, 'extraction:column_mapper');
        $composed = $composer->compose($step);
        if ($composed->systemPart === '') {
            throw new \LogicException('Missing canonical prompt for step extraction:column_mapper.');
        }
        $version = max(1, ...array_values($composed->promptVersionSet));

        return new StructuredTask(
            responseType: ColumnMapperOutput::class,
            prompt: new PromptSnapshot($composed->systemPart, $version),
            purpose: TaskPurpose::ColumnMapper,
            validator: new ColumnMapperSemanticValidator,
            schema: $schema,
        );
    }

    /**
     * Executes Track 2a's single `column_mapper` LLM step + deterministic PHP parsing +
     * `>5%` auto-escalation decision inside the Process Core Screening stage.
     */
    public function executeColumnMapperStep(
        AnalysisRunSnapshot $run,
        ScreeningProgress $progress,
        ExecutionContext $execution,
    ): StageOutcome {
        if ($this->generation === null || $this->executor === null || $this->validator === null
            || $this->assetRecovery === null || $this->sendPolicy === null) {
            throw new \LogicException('HybridExcelTrack runtime dependencies are required for Process Core execution.');
        }

        try {
            $snapshot = $run->recipe->tasks->task(TaskPurpose::ColumnMapper);
            $task = $this->buildMapperTask($snapshot);
            if ($task->schema->hash !== $snapshot->schema->hash) {
                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            if (($asset = $this->assetRecovery->inspect($run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['column_mapper']));
            }
            $receipt = $this->generation->columnMapperReceipt($run, $progress->columnMapperReaskOrdinal, $task, $execution);
        } catch (AgentHubPending|DirectBatchPending $pending) {
            return $pending->outcome;
        } catch (OutboundUnavailable $unavailable) {
            return $this->sendPolicy->networkOutcome($unavailable->outcome);
        } catch (AnalysisSendDenied $denied) {
            return $this->sendPolicy->outcome($denied, $progress);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === OperationDenialCode::ColumnMapperRouteMissing->value) {
                $telemetry = [
                    'analysis_run_id' => $run->id->value,
                    'document_version_id' => $run->documentVersionId,
                    'reason' => OperationDenialCode::ColumnMapperRouteMissing->value,
                    'triggers' => [OperationDenialCode::ColumnMapperRouteMissing->value],
                    'target_track' => ComplexityGuard::TRACK_2B_EXCEL_LLM,
                ];
                ProcessLog::deliveryWarning('column_mapper_route_missing', $telemetry);

                return MapperProgress::escalate($progress, OperationDenialCode::ColumnMapperRouteMissing->value, $telemetry);
            }

            return $this->sendPolicy->deniedOutcome($denied, $progress, 'column_mapper');
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $physicalCallId = new ProcessUuid($receipt->call->authorization->physicalCallId);
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException) {
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }

        if ($result->disposition !== StructuredDisposition::Accepted || ! $result->data instanceof ColumnMapperOutput) {
            // Strict 1-call mapper contract: on any schema/semantic rejection, consume the 1st receipt,
            // record rejection telemetry, and escalate DIRECTLY to TRACK_3_LLM (zero 2nd paid mapper call).
            $telemetry = [
                'analysis_run_id' => $run->id->value,
                'document_version_id' => $run->documentVersionId,
                'physical_call_id' => $physicalCallId->value,
                'reason' => self::ESCALATION_REASON,
                'triggers' => ['column_mapper_llm_rejected:'.$result->disposition->value],
                'errors' => $result->errors,
                'target_track' => ComplexityGuard::TRACK_3_LLM,
                'target_complexity_tier' => ComplexityTier::Medium->value,
            ];
            ProcessLog::deliveryWarning(self::ESCALATION_REASON, $telemetry);

            return MapperProgress::escalate($progress, self::ESCALATION_REASON, $telemetry, $physicalCallId, $receipt);
        }

        $rowMeta = $this->inputs->spreadsheetMetadata($run->representationId);
        $meta = TrackMetadata::decodeJsonObject($rowMeta?->nullableString('meta'));
        $textGrid = $this->representation->text(run: $run, context: $execution);
        $outcome = $this->extractFromTextGrid(
            textGrid: $textGrid,
            mapperOutput: $result->data,
            meta: $meta,
            filename: $rowMeta?->nullableString('filename'),
        );

        if ($outcome->escalated || $outcome->attachedResult === null) {
            $local = $run->source?->positions?->confidence === 'exact' && $outcome->localSheets !== []
                ? HybridPositionRows::index($outcome->localSheets, $textGrid) : [];
            $telemetry = [
                'analysis_run_id' => $run->id->value,
                'document_version_id' => $run->documentVersionId,
                'physical_call_id' => $physicalCallId->value,
                'reason' => $outcome->escalationReason ?? self::ESCALATION_REASON,
                'triggers' => $outcome->escalationTriggers,
                'target_track' => $outcome->targetTrack ?? ComplexityGuard::TRACK_3_LLM,
                'target_complexity_tier' => ($outcome->targetComplexityTier ?? ComplexityTier::Medium)->value,
                ...$outcome->telemetry,
                ...($local === [] ? [] : ['local_rows' => $local, 'target_track' => ComplexityGuard::TRACK_2B_EXCEL_LLM]),
            ];

            return MapperProgress::escalate(
                $progress, $outcome->escalationReason ?? self::ESCALATION_REASON, $telemetry, $physicalCallId, $receipt,
            );
        }

        return MapperProgress::complete($progress, $physicalCallId, $receipt, $outcome, CanonicalJson::encode($outcome->attachedResult));
    }

    /**
     * Deterministic full-sheet extraction from `text_grid` using validated `ColumnMapperOutput` v2,
     * followed by `Column10SwapInspector`, 425-FZ totals/tax verification, and `>5%` auto-escalation check.
     *
     * @param  array<string, mixed>  $meta
     */
    public function extractFromTextGrid(
        string $textGrid,
        ColumnMapperOutput $mapperOutput,
        array $meta = [],
        ?string $filename = null,
        ?float $deadlineAt = null,
    ): HybridExcelExtractionOutcome {
        $parser = $this->resolveParser();
        $parsed = $parser->parseTextGrid($textGrid, $mapperOutput, $deadlineAt,
            gridMerges: TrackMetadata::toStringMap($meta['workbook_manifest'] ?? null)['grid_merges'] ?? null);

        $outcome = (new WorkbookEvaluator($this->contract))->evaluate($parsed, $mapperOutput, $meta, $filename);
        if ($outcome->escalated) {
            $this->logEscalation($outcome->escalationTriggers, $outcome->telemetry);
        }

        return $outcome;
    }

    /**
     * Builds canonical documents for EstimatePublisher from a stored Track 2a run result.
     *
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function buildCanonicalDocumentsForRun(
        AnalysisRunSnapshot $run,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $requests = $this->requests ?? app(AnalysisRequestRepository::class);
        $stored = $requests->hybridExcelResult($run->id);
        if ($stored === null || ! is_string($stored['canonical_json'] ?? null)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        /** @var AttachedResult $attached */
        $attached = CanonicalJson::decodeAssocObject($stored['canonical_json']);
        $telemetry = is_array($stored['telemetry'] ?? null) ? TrackMetadata::toStringMap($stored['telemetry']) : [];
        $source = [
            'output_hash' => is_string($stored['output_hash'] ?? null) ? $stored['output_hash'] : hash('sha256', $stored['canonical_json']),
            'physical_call_id' => is_string($stored['physical_call_id'] ?? null) ? $stored['physical_call_id'] : null,
            'error_rate' => $telemetry['error_rate'] ?? '0.000000',
            'column10_swap_corrected_sheets' => $telemetry['column10_swap_corrected_sheets'] ?? [],
            'resource_source_locations' => is_array($stored['resource_source_locations'] ?? null) ? $stored['resource_source_locations'] : [],
            'row_diagnostics' => is_array($stored['row_diagnostics'] ?? null)
                ? $stored['row_diagnostics']
                : (is_array($telemetry['row_diagnostics'] ?? null) ? $telemetry['row_diagnostics'] : []),
        ];

        return $this->buildCanonicalDocuments($run, $attached, $source, $procurementId, $platformId);
    }

    /**
     * Converts a validated `AttachedResult` into `CanonicalEstimateDocument` instances
     * stamped with `hybrid_excel_mapper` provenance.
     *
     * @param  AttachedResult  $attachedResult
     * @param  array<string, mixed>  $source
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function buildCanonicalDocuments(
        AnalysisRunSnapshot $run,
        array $attachedResult,
        array $source,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $documents = [];
        foreach ($attachedResult['estimates'] as $estimate) {
            $documents[] = CanonicalEstimateDocument::fromHybridExcel(
                run: $run,
                estimate: $estimate,
                source: $source,
                procurement: $procurementId,
                platform: $platformId,
            );
        }

        return $documents;
    }

    private function resolveParser(): DeterministicSpreadsheetEstimateParser
    {
        return $this->parser ?? new DeterministicSpreadsheetEstimateParser(
            sheetFilter: $this->sheetFilter,
            dictionaries: $this->dictionaries,
        );
    }

    private function loadRoutingMetrics(int $representationId): PrepareRoutingMetrics
    {
        $row = $this->inputs->routingMetrics($representationId);

        return PrepareRoutingMetrics::fromRepresentationRow($row);
    }

    private function isEnabled(): bool
    {
        if ($this->settings !== null) {
            return $this->settings->hybrid_excel_mapper_enabled;
        }

        try {
            return app(EstimateParsingSettings::class)->hybrid_excel_mapper_enabled;
        } catch (MissingSettings|QueryException) {
            return true;
        }
    }

    /** @return array{0: int, 1: int} */
    private function previewRowLimits(): array
    {
        try {
            // Spatie загружает настройки при первом обращении к свойству.
            $settings = $this->settings ?? app(EstimateParsingSettings::class);

            return [
                max(5, $settings->screening_excel_preview_head_rows),
                max(5, $settings->screening_excel_preview_tail_rows),
            ];
        } catch (MissingSettings|QueryException) {
            return [self::DEFAULT_HEAD_ROWS, self::DEFAULT_TAIL_ROWS];
        }
    }

    /**
     * @param  list<string>  $triggers
     * @param  array<string, mixed>  $telemetry
     */
    private function logEscalation(array $triggers, array $telemetry): void
    {
        try {
            ProcessLog::deliveryWarning(self::ESCALATION_REASON, [
                'reason' => self::ESCALATION_REASON,
                'triggers' => $triggers,
                'target_track' => ComplexityGuard::TRACK_3_LLM,
                'target_complexity_tier' => ComplexityTier::Medium->value,
                ...$telemetry,
            ]);
        } catch (\Throwable) {
            // Pure unit test without Laravel logging container.
        }
    }
}
