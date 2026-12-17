<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Extraction\HybridExcelExtractionOutcome;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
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
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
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
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\DecimalNormalizer;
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
use RoundingMode;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Track 2a — Hybrid Excel Mapper (04 §3.2).
 *
 * Runs ONE cheap `column_mapper` v2 LLM call (`gpt-6-luna`, `effort: none`, `temperature: 0`,
 * `prompt_cache_options: {"mode": "explicit"}`) on bounded `head 30 + tail 25` samples of
 * visible/Smeta.ru sheets, then parses EVERY SINGLE ROW deterministically in PHP 8.6 BCMath
 * via `Column10SwapInspector` + `DeterministicSpreadsheetEstimateParser` v2.
 *
 * If unparsed/ambiguous/arithmetic error rate exceeds `5%` (`> 0.050000`), `rows_extracted === 0`,
 * `Column10SwapInspector` cannot disambiguate BIM vs RIM, critical columns are missing, or
 * totals/425-FZ tax verification fails — automatically escalates to Track 2b/3 full LLM
 * extraction (`complexity_tier = 'medium'`, reason `hybrid_mapper_escalated`) with telemetry.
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
    public const string ESCALATION_ERROR_THRESHOLD = '0.050000';

    public const string ESCALATION_REASON = 'hybrid_mapper_escalated';

    public const string PROVENANCE_KIND = 'hybrid_excel_mapper';

    public const int MAX_PREVIEW_CHARS = 32_768;

    public const int DEFAULT_HEAD_ROWS = 30;

    public const int DEFAULT_TAIL_ROWS = 25;

    private const int MONEY_SCALE = 2;

    private const int UNIT_PRICE_SCALE = 6;

    private const int QUANTITY_SCALE = 6;

    /** @var numeric-string */
    private const string TAX_TOLERANCE_MIN_RUB = '1.00';

    /** @var numeric-string */
    private const string TAX_TOLERANCE_RATIO = '0.01';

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
        $meta = $this->decodeJsonObject($row?->nullableString('meta'));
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

        $manifestMeta = $this->toStringMap($meta['workbook_manifest'] ?? null);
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

        $headerMeta = [
            'filename' => is_string($meta['filename'] ?? null) ? $meta['filename'] : 'workbook.xlsx',
            'sheets_total' => count($candidateSheets),
            'filtered_service_sheets' => array_values(array_unique([
                ...$this->stringList($manifestMeta['filtered_service_sheets'] ?? []),
                ...$filteredOut,
            ])),
            'hidden_structured_sheets' => $this->stringList($manifestMeta['hidden_structured_sheets'] ?? $meta['hidden_structured_sheets'] ?? []),
            'preserved_smeta_ru_fallback' => ($manifestMeta['preserved_smeta_ru_fallback'] ?? false) === true,
            'row_index_base' => 0,
            'sheets' => array_map(static fn (array $s): array => [
                'sheet_name' => $s['name'],
                'non_empty_rows' => count($s['rows']),
                'max_cols' => max(array_map(static fn (array $r): int => count($r['cells']), $s['rows'])),
            ], $candidateSheets),
        ];

        $metaJson = json_encode($headerMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (! is_string($metaJson)) {
            $metaJson = '{}';
        }

        $manifest = PositionManifest::fromMeta($meta, hash('sha256', $textGrid)) ?? PositionManifestBuilder::grid($textGrid);
        $samples = [];
        foreach ($manifest->entries as $entry) {
            if (count($samples[$entry->containerKey] ?? []) < 3) {
                $samples[$entry->containerKey][] = $entry;
            }
        }

        $sections = [];
        foreach ($candidateSheets as $sheet) {
            $rows = $sheet['rows'];
            $count = count($rows);
            $lines = ['## SHEET: '.$sheet['name']." (non_empty_rows={$count})"];

            // Нумерация граф и целые позиции показывают мапперу разницу между
            // ценой расценки и суммой на последней строке многострочного блока.
            $ranges = $samples['sheet:'.$sheet['name']] ?? [];
            $include = [];
            foreach ($rows as $i => $row) {
                if ($i < $head || $i >= $count - $tail) {
                    $include[$i] = true;
                }
                foreach ($ranges as $entry) {
                    if ($row['excel_row'] >= $entry->start - 1 && $row['excel_row'] <= $entry->end) {
                        $include[$i] = true;
                    }
                }
                if (preg_match('/^\s*1\s+2\s+3\s+4\b/u', implode(' ', $row['cells']))
                    || preg_match('/наименование.*(?:кол-во|количество|ед\.\s*изм)/iu', implode(' ', $row['cells']))) {
                    // Повторная шапка в середине листа может менять смещение граф.
                    for ($h = max(0, $i - 3); $h <= min($count - 1, $i + 2); $h++) {
                        $include[$h] = true;
                    }
                }
            }
            $prev = -1;
            foreach ($rows as $i => $row) {
                if (! isset($include[$i])) {
                    continue;
                }
                $skipped = $i - $prev - 1;
                if ($skipped > 0) {
                    $lines[] = "... [{$skipped} middle rows omitted for deterministic PHP parser] ...";
                }
                $prev = $i;
                $zeroRow = $row['excel_row'] - 1;
                $escapedCells = array_map(DeterministicSpreadsheetEstimateParser::escapeTextGridCell(...), $row['cells']);
                $lines[] = "row={$zeroRow}\t".implode("\t", $escapedCells);
            }

            $sections[] = $lines;
        }

        $prefix = "### COLUMN_MAPPER_METADATA\n".$metaJson."\n\n### SHEETS_SAMPLE\n";

        return $this->assemblePerSheetBoundedPreview($prefix, $sections, self::MAX_PREVIEW_CHARS);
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
            if ($denied->getMessage() === 'column_mapper_route_missing') {
                $telemetry = [
                    'analysis_run_id' => $run->id->value,
                    'document_version_id' => $run->documentVersionId,
                    'reason' => 'column_mapper_route_missing',
                    'triggers' => ['column_mapper_route_missing'],
                    'target_track' => ComplexityGuard::TRACK_2B_EXCEL_LLM,
                ];
                ProcessLog::deliveryWarning('column_mapper_route_missing', $telemetry);

                return new StagePartial(
                    new ScreeningProgress(
                        reaskOrdinal: $progress->reaskOrdinal,
                        result: $progress->result,
                        discovery: $progress->discovery,
                        columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                        hybridExcelEscalated: true,
                        hybridEscalationReason: 'column_mapper_route_missing',
                        consumedPurpose: TaskPurpose::ColumnMapper,
                        hybridEscalationPayload: $telemetry,
                    ),
                    new MissingParts(['hybrid_escalated_to_llm']),
                );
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

            return new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: $progress->reaskOrdinal,
                    result: $progress->result,
                    physicalCallId: $physicalCallId,
                    receipt: $receipt,
                    discovery: $progress->discovery,
                    columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                    hybridExcelEscalated: true,
                    hybridEscalationReason: self::ESCALATION_REASON,
                    consumedPurpose: TaskPurpose::ColumnMapper,
                    hybridEscalationPayload: $telemetry,
                ),
                new MissingParts(['hybrid_escalated_to_llm']),
            );
        }

        $rowMeta = $this->inputs->spreadsheetMetadata($run->representationId);
        $meta = $this->decodeJsonObject($rowMeta?->nullableString('meta'));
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

            return new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: $progress->reaskOrdinal,
                    result: $progress->result,
                    physicalCallId: $physicalCallId,
                    receipt: $receipt,
                    discovery: $progress->discovery,
                    columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                    hybridExcelEscalated: true,
                    hybridEscalationReason: $outcome->escalationReason ?? self::ESCALATION_REASON,
                    consumedPurpose: TaskPurpose::ColumnMapper,
                    hybridEscalationPayload: $telemetry,
                ),
                new MissingParts(['hybrid_escalated_to_llm']),
            );
        }

        $canonicalJson = CanonicalJson::encode($outcome->attachedResult);
        $outputHash = hash('sha256', $canonicalJson);
        $resultPayload = [
            'canonical_json' => $canonicalJson,
            'output_hash' => $outputHash,
            'physical_call_id' => $physicalCallId->value,
            'telemetry' => $outcome->telemetry,
            'column10_inspections' => $outcome->column10Inspections,
            'resource_source_locations' => $outcome->resourceSourceLocations,
            'row_diagnostics' => is_array($outcome->telemetry['row_diagnostics'] ?? null) ? $outcome->telemetry['row_diagnostics'] : [],
        ];

        return new StagePartial(
            new ScreeningProgress(
                reaskOrdinal: $progress->reaskOrdinal,
                result: $progress->result,
                physicalCallId: $physicalCallId,
                receipt: $receipt,
                discovery: $progress->discovery,
                columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                hybridExcelCompleted: true,
                consumedPurpose: TaskPurpose::ColumnMapper,
                hybridOutputHash: $outputHash,
                hybridResultPayload: $resultPayload,
            ),
            new MissingParts(['hybrid_excel_publication']),
        );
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
        $parsed = $parser->parseTextGrid($textGrid, $mapperOutput, $deadlineAt);

        return $this->evaluateAndBuildCanonical($parsed, $mapperOutput, $meta, $filename);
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
        $telemetry = is_array($stored['telemetry'] ?? null) ? $this->toStringMap($stored['telemetry']) : [];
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

    /**
     * Core deterministic verifier + canonical mapper + `>5%` auto-escalation gate.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $meta
     */
    private function evaluateAndBuildCanonical(
        array $parsed,
        ColumnMapperOutput $mapperOutput,
        array $meta,
        ?string $filename,
    ): HybridExcelExtractionOutcome {
        $triggers = [];
        $column10Inspections = [];
        $swapCorrectedSheets = [];
        $sheetTelemetry = [];

        /** @var array<string, array<string, mixed>> $parsedBySheet */
        $parsedBySheet = [];
        $rawSheets = is_array($parsed['sheets'] ?? null) ? $parsed['sheets'] : [];
        foreach ($rawSheets as $sheetData) {
            if (! is_array($sheetData)) {
                continue;
            }
            $sMap = $this->toStringMap($sheetData);
            $sName = is_string($sMap['sheet_name'] ?? null) ? $sMap['sheet_name'] : '';
            if ($sName !== '') {
                $parsedBySheet[mb_strtolower(trim($sName), 'UTF-8')] = $sMap;
            }
            if (is_array($sMap['column10_inspection'] ?? null)) {
                $column10Inspections[$sName] = $this->toStringMap($sMap['column10_inspection']);
            }
            if (($sMap['column10_swap_corrected'] ?? false) === true) {
                $swapCorrectedSheets[] = $sName;
            }
        }

        if (($parsed['row_limit_exceeded'] ?? false) === true) {
            $triggers[] = 'row_limit_exceeded';
        }

        $declaredEstimateSheets = $mapperOutput->estimateSheets();
        if ($declaredEstimateSheets === []) {
            $triggers[] = 'no_estimate_sheets_mapped';
        }

        // Reconcile mapper dispositions against EVERY non-empty, non-service sheet in the workbook.
        $omittedEstimateSheets = [];
        $candidateSheets = is_array($parsed['candidate_sheets'] ?? null) ? $parsed['candidate_sheets'] : [];
        foreach ($candidateSheets as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            $candidateName = is_string($candidate['sheet_name'] ?? null) ? $candidate['sheet_name'] : '';
            if ($candidateName === '') {
                continue;
            }
            $mappedCandidate = $mapperOutput->sheetByName($candidateName);
            $isEstimateLike = ($candidate['is_estimate_like'] ?? false) === true;
            if ($mappedCandidate === null || ($isEstimateLike && ! $mappedCandidate->is_estimate_sheet)) {
                $omittedEstimateSheets[] = $candidateName;
            }
        }
        if ($omittedEstimateSheets !== []) {
            $triggers[] = 'omitted_estimate_sheet';
        }

        $totalEvaluatedRows = 0;
        $totalUnparsedRows = 0;
        $totalArithmeticAnomalies = 0;
        $totalItemsExtracted = 0;

        /** @var list<AttachedEstimate> $estimates */
        $estimates = [];
        /** @var array<string, string> $resourceSourceLocations */
        $resourceSourceLocations = [];
        /** @var list<array<string, mixed>> $allRowDiagnostics */
        $allRowDiagnostics = [];
        /** @var list<string> $anomalousRowLocations */
        $anomalousRowLocations = [];
        $ordinal = 0;
        $localSheets = [];

        foreach ($declaredEstimateSheets as $mappedSheet) {
            $key = mb_strtolower(trim($mappedSheet->sheet_name), 'UTF-8');
            $sheetData = $parsedBySheet[$key] ?? null;

            $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;
            $isKs3 = $estimateType === EstimateType::SummaryCertificate
                || $mappedSheet->form_variant === EstimateFormVariant::Ks3Okud0322001;

            // Critical columns check per form variant (costed estimates require quantity & line total)
            $missingCritical = ! $this->hasRequiredColumnsForSheet($mappedSheet, $estimateType, $isKs3);

            if ($missingCritical) {
                $triggers[] = 'missing_critical_columns';
            }

            if ($sheetData === null) {
                $triggers[] = 'zero_rows_extracted';
                $sheetTelemetry[$mappedSheet->sheet_name] = [
                    'rows_extracted' => 0,
                    'unparsed_rows' => 0,
                    'arithmetic_anomalies' => 0,
                    'error_rate' => '1.000000',
                ];

                continue;
            }

            if (($sheetData['column10_ambiguous'] ?? false) === true) {
                $triggers[] = 'column10_unresolved_conflict';
            }

            if (($sheetData['row_limit_exceeded'] ?? false) === true) {
                $triggers[] = 'row_limit_exceeded';
            }

            // Validate usable item names BEFORE counting rows or summing item money so an
            // unnamed row can never contribute money and then get dropped during canonical build.
            $rawItems = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
            $partitioned = $this->partitionEmittableItems($rawItems);
            $items = $partitioned['emittable'];
            $droppedUnnamedWithValues = $partitioned['dropped_with_values'];
            $sheetData['items'] = $items;

            $itemCount = count($items);
            $unparsedCount = (is_int($sheetData['unparsed_rows'] ?? null) ? $sheetData['unparsed_rows'] : 0) + $droppedUnnamedWithValues;
            $anomalousRanges = is_array($sheetData['anomalous_ranges'] ?? null) ? $sheetData['anomalous_ranges'] : [];
            $anomalyCount = count($anomalousRanges);
            $sheetDiagnostics = is_array($sheetData['row_diagnostics'] ?? null) ? $sheetData['row_diagnostics'] : [];

            $evaluated = $itemCount + $unparsedCount;
            $problems = $unparsedCount + $anomalyCount;

            $totalEvaluatedRows += $evaluated;
            $totalUnparsedRows += $unparsedCount;
            $totalArithmeticAnomalies += $anomalyCount;
            $totalItemsExtracted += $itemCount;

            $sheetErrorRate = $evaluated > 0
                ? bcdiv((string) $problems, (string) $evaluated, 6)
                : '1.000000';
            $unparsedRate = $evaluated > 0
                ? bcdiv((string) $unparsedCount, (string) $evaluated, 6)
                : '0.000000';

            $layoutShiftDetected = ($sheetData['layout_shift_detected'] ?? false) === true;
            $layoutShiftRows = [];
            if (is_array($sheetData['layout_shift_rows'] ?? null)) {
                foreach ($sheetData['layout_shift_rows'] as $shiftRow) {
                    if (is_int($shiftRow)) {
                        $layoutShiftRows[] = $shiftRow;
                    }
                }
            }

            $sheetTelemetry[$mappedSheet->sheet_name] = [
                'rows_extracted' => $itemCount,
                'unparsed_rows' => $unparsedCount,
                'unnamed_items_dropped' => $droppedUnnamedWithValues,
                'arithmetic_anomalies' => $anomalyCount,
                'total_evaluated_rows' => $evaluated,
                'error_rate' => $sheetErrorRate,
                'column10_swap_corrected' => ($sheetData['column10_swap_corrected'] ?? false) === true,
                'column10_ambiguous' => ($sheetData['column10_ambiguous'] ?? false) === true,
                'layout_shift_detected' => $layoutShiftDetected,
                'layout_shift_rows' => $layoutShiftRows,
                'row_diagnostics' => $sheetDiagnostics,
            ];

            foreach ($sheetDiagnostics as $diag) {
                if (is_array($diag)) {
                    $allRowDiagnostics[] = $diag;
                    if (is_string($diag['source_location'] ?? null) && $diag['source_location'] !== '') {
                        $anomalousRowLocations[] = $diag['source_location'];
                    }
                }
            }

            if ($layoutShiftDetected) {
                $triggers[] = 'mid_sheet_layout_shift';
            }

            if ($itemCount === 0) {
                $triggers[] = 'zero_rows_extracted';
            }

            // Strictly > 5% error rate triggers escalation (5.00% passes, 5.01% escalates)
            if ($evaluated > 0 && bccomp($sheetErrorRate, self::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
                if (bccomp($unparsedRate, self::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
                    $triggers[] = 'unparsed_row_ratio_exceeded';
                }
                if ($anomalyCount > 0) {
                    $triggers[] = 'arithmetic_error_ratio_exceeded';
                }
                if ($unparsedCount === 0 && $anomalyCount === 0) {
                    $triggers[] = 'error_ratio_exceeded';
                }
            }

            // Totals & 425-FZ 5-regime tax verification
            $totalsCheck = $this->verifySheetTotalsAndTax($sheetData, $mappedSheet);
            if (! $totalsCheck['ok']) {
                $triggers[] = 'totals_verification_failed';
                $sheetTelemetry[$mappedSheet->sheet_name]['totals_error'] = $totalsCheck['reason'];
                if ($totalsCheck['error_location'] !== null) {
                    $sheetTelemetry[$mappedSheet->sheet_name]['totals_error_location'] = $totalsCheck['error_location'];
                }
            }

            // Ошибка другого листа не отменяет этот разбор. После смены
            // нумерации граф прежний маппинг доказан только до новой шапки.
            $cut = $layoutShiftRows === [] ? null : min($layoutShiftRows);
            $clean = ! $missingCritical && ! $isKs3 && $itemCount > 0
                && ! ($sheetData['column10_ambiguous'] ?? false) && ! ($sheetData['row_limit_exceeded'] ?? false);
            $canReuse = $clean && ($totalsCheck['ok'] || $cut !== null);
            if ($triggers !== [] && ! $canReuse) {
                continue;
            }
            $estimate = $this->buildAttachedEstimate(
                ordinal: ++$ordinal,
                mappedSheet: $mappedSheet,
                sheetData: $sheetData,
                taxCheck: $totalsCheck,
                meta: $meta,
                filename: $filename,
                resourceSourceLocations: $resourceSourceLocations,
            );
            if ($triggers === []) {
                $estimates[] = $estimate;
            }
            if ($canReuse) {
                // У нераспознанной позиции нет строки в items. Её отсутствие
                // в локальном индексе оставляет соответствующий ID в pending.
                $bad = array_fill_keys(array_filter($anomalousRanges, 'is_int'), true);
                foreach ($sheetDiagnostics as $diag) {
                    if (is_array($diag) && is_int($diag['row'] ?? null)) {
                        $bad[$diag['row']] = true;
                    }
                }
                $estimate['rows'] = array_values(array_filter($estimate['rows'], static function (array $row) use ($cut, $bad): bool {
                    if (! preg_match('/row:(\d+)$/D', $row['source_location'], $match)) {
                        return false;
                    }
                    $index = (int) $match[1];

                    return ($cut === null || $index < $cut) && ! isset($bad[$index]);
                }));
                if ($cut !== null) {
                    $estimate['totals'] = [];
                }
                $localSheets[] = $estimate;
            }
        }

        $aggregateProblems = $totalUnparsedRows + $totalArithmeticAnomalies;
        $aggregateErrorRate = $totalEvaluatedRows > 0
            ? bcdiv((string) $aggregateProblems, (string) $totalEvaluatedRows, 6)
            : '1.000000';

        if ($totalEvaluatedRows > 0 && bccomp($aggregateErrorRate, self::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
            $triggers[] = 'aggregate_error_ratio_exceeded';
        }

        if ($estimates === [] && $triggers === []) {
            $triggers[] = 'no_estimates_extracted';
        }

        $telemetry = [
            'track' => ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
            'sheets_declared' => count($declaredEstimateSheets),
            'sheets_extracted' => count($estimates),
            'omitted_estimate_sheets' => $omittedEstimateSheets,
            'rows_extracted' => $totalItemsExtracted,
            'unparsed_rows' => $totalUnparsedRows,
            'arithmetic_anomalies' => $totalArithmeticAnomalies,
            'total_evaluated_rows' => $totalEvaluatedRows,
            'error_rate' => $aggregateErrorRate,
            'threshold' => self::ESCALATION_ERROR_THRESHOLD,
            'column10_swap_corrected_sheets' => $swapCorrectedSheets,
            'filtered_service_sheets' => is_array($parsed['filtered_service_sheets'] ?? null) ? $parsed['filtered_service_sheets'] : [],
            'hidden_structured_sheets' => is_array($parsed['hidden_structured_sheets'] ?? null) ? $parsed['hidden_structured_sheets'] : [],
            'row_diagnostics' => $allRowDiagnostics,
            'sheets' => $sheetTelemetry,
        ];

        if ($triggers !== []) {
            $uniqueTriggers = array_values(array_unique($triggers));
            $this->logEscalation($uniqueTriggers, $telemetry);

            return HybridExcelExtractionOutcome::escalated(
                triggers: $uniqueTriggers,
                localSheets: $localSheets,
                telemetry: $telemetry,
                column10Inspections: $column10Inspections,
            );
        }

        /** @var non-empty-list<AttachedEstimate> $estimates */
        $payload = ['estimates' => $estimates];

        try {
            $contract = $this->contract ?? new AttachedEstimateContract;
            $validated = $contract->validateLocalPayload(
                payload: AttachedEstimateContract::withSourceRowCounts($payload, $meta),
                schema: AttachedEstimateContract::schema(),
                arithmetic: new ExtractionArithmeticPolicy(roundingTolerance: '0.05', coefficientTolerance: '0.05'),
                anomalousRowLocations: array_values(array_unique($anomalousRowLocations)),
            );
        } catch (\Throwable $failure) {
            $telemetry['contract_error'] = $failure->getMessage();
            $this->logEscalation(['canonical_contract_failed'], $telemetry);

            return HybridExcelExtractionOutcome::escalated(
                triggers: ['canonical_contract_failed'],
                localSheets: $localSheets,
                telemetry: $telemetry,
                column10Inspections: $column10Inspections,
            );
        }

        return HybridExcelExtractionOutcome::succeeded(
            attachedResult: $validated,
            telemetry: $telemetry,
            column10Inspections: $column10Inspections,
            resourceSourceLocations: $resourceSourceLocations,
        );
    }

    /**
     * Verifies sheet totals and infers/validates 425-FZ (2026) 5 tax regimes strictly in BCMath.
     * Returnables (`returnable_informational`) are NEVER subtracted from subtotal, VAT base, or grand total.
     *
     * @param  array<string, mixed>  $sheetData
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     error_location: ?string,
     *     tax_regime: ?TaxRegime,
     *     vat_rate: ?string,
     *     compensation_amount: ?string,
     *     total_amount: ?string
     * }
     */
    private function verifySheetTotalsAndTax(array $sheetData, ColumnMapperSheet $mappedSheet): array
    {
        $totals = is_array($sheetData['totals'] ?? null) ? $sheetData['totals'] : [];
        $passport = $mappedSheet->passportMap();
        $unitScaleRub = $mappedSheet->unit_scale_rub;
        $sheetNumber = is_int($sheetData['sheet_number'] ?? null) ? $sheetData['sheet_number'] : 1;

        $subtotalNoVat = null;
        $inputVatComp = null;
        $subtotalWithComp = null;
        $vatAmount = null;
        $vatRate = null;
        $grandTotal = null;
        /** @var list<numeric-string> $grandTotals */
        $grandTotals = [];
        $additiveBeforeVat = '0.00';
        $hasUsnSignal = false;
        $hasVatExemptSignal = false;

        foreach ($totals as $idx => $total) {
            if (! is_array($total)) {
                continue;
            }
            $tKind = is_string($total['total_kind'] ?? null) ? $total['total_kind'] : 'other';
            $isSectionSubtotal = ($total['is_section_subtotal'] ?? false) === true;
            $rawAmount = is_string($total['amount'] ?? null) ? $total['amount'] : null;
            $formulaError = is_string($total['formula_error'] ?? null) ? $total['formula_error'] : null;
            $totalLocation = is_string($total['source_location'] ?? null)
                ? $total['source_location']
                : "sheet:{$sheetNumber}:row:".(is_int($total['row'] ?? null) ? $total['row'] : ($idx + 1));
            $amount = $rawAmount !== null ? $this->scaleMoney($rawAmount, $unitScaleRub, self::MONEY_SCALE) : null;
            $labelLower = mb_strtolower(is_string($total['name'] ?? null) ? $total['name'] : '', 'UTF-8');

            if (str_contains($labelLower, 'усн') || str_contains($labelLower, 'упрощен')) {
                $hasUsnSignal = true;
            }
            if (str_contains($labelLower, 'без ндс') || str_contains($labelLower, 'ндс не облагается')) {
                $hasVatExemptSignal = true;
            }

            if ($tKind === TotalKind::ReturnableInformational->value) {
                // Informational only: never part of tax base or grand total verification
                continue;
            }

            if ($isSectionSubtotal) {
                continue;
            }

            // Missing numeric amount or formula error on critical summary total line indicates broken column mapping/formula
            if ($amount === null && ($formulaError !== null || in_array($tKind, [
                TotalKind::GrandTotal->value,
                TotalKind::SubtotalNoVat->value,
                TotalKind::Vat->value,
                TotalKind::InputVatCompensation->value,
                TotalKind::SubtotalWithCompensation->value,
            ], true))) {
                $reason = $formulaError !== null
                    ? "formula_error_in_total:{$tKind}:{$formulaError}:{$totalLocation}"
                    : "unparseable_total_amount:{$tKind}:{$totalLocation}";

                return [
                    'ok' => false,
                    'reason' => $reason,
                    'error_location' => $totalLocation,
                    'tax_regime' => null,
                    'vat_rate' => null,
                    'compensation_amount' => null,
                    'total_amount' => null,
                ];
            }

            if ($tKind === TotalKind::SubtotalNoVat->value) {
                $subtotalNoVat = $amount;
            } elseif ($tKind === TotalKind::InputVatCompensation->value) {
                $inputVatComp = $amount;
                $hasUsnSignal = true;
            } elseif ($tKind === TotalKind::SubtotalWithCompensation->value) {
                $subtotalWithComp = $amount;
                $hasUsnSignal = true;
            } elseif ($tKind === TotalKind::Vat->value) {
                $vatAmount = $amount;
                if (is_string($total['rate'] ?? null) && $total['rate'] !== '') {
                    $vatRate = $this->roundScale($total['rate'], self::MONEY_SCALE);
                }
            } elseif ($tKind === TotalKind::GrandTotal->value) {
                $grandTotal = $amount;
                if ($amount !== null) {
                    $grandTotals[] = $amount;
                }
            } elseif ($amount !== null && in_array($tKind, [
                TotalKind::Limited->value,
                TotalKind::ContingencyReserve->value,
                TotalKind::Additional->value,
            ], true)) {
                $additiveBeforeVat = bcadd($additiveBeforeVat, $amount, self::MONEY_SCALE);
            }
        }

        // Check passport tax_regime hint if totals lacked explicit rate
        $passportTax = mb_strtolower($passport['tax_regime'] ?? '', 'UTF-8');
        if ($passportTax !== '') {
            if (str_contains($passportTax, 'усн') || str_contains($passportTax, 'упрощен')) {
                $hasUsnSignal = true;
            }
            // Паспорт может нести не только ставку НДС («УСН 6%», «УСН 15%»): такие
            // проценты не являются НДС и ломали бы проверку суммы налога и режим.
            if ($vatRate === null && preg_match_all('/(\d+(?:[.,]\d+)?)\s*%/u', $passportTax, $matches) > 0) {
                foreach ($matches[1] as $candidate) {
                    $rate = $this->roundScale($candidate, self::MONEY_SCALE);
                    if ($rate !== null && in_array($rate, ['0.00', '5.00', '7.00', '10.00', '20.00', '22.00'], true)) {
                        $vatRate = $rate;

                        break;
                    }
                }
            }
            if (str_contains($passportTax, 'не облагается') || str_contains($passportTax, 'без ндс')) {
                $hasVatExemptSignal = true;
            }
        }

        // Verify USN compensation cascade: subtotal_no_vat + input_vat_compensation ≈ subtotal_with_compensation
        if ($subtotalNoVat !== null && $inputVatComp !== null && $subtotalWithComp !== null) {
            $expectedCompSub = bcadd($subtotalNoVat, $inputVatComp, self::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedCompSub, $subtotalWithComp)) {
                return [
                    'ok' => false,
                    'reason' => 'usn_compensation_subtotal_mismatch',
                    'error_location' => null,
                    'tax_regime' => null,
                    'vat_rate' => $vatRate,
                    'compensation_amount' => $inputVatComp,
                    'total_amount' => $grandTotal ?? $subtotalWithComp,
                ];
            }
        }

        // Determine VAT base (for USN 5%/7% cascade: subtotal_with_compensation or subtotal_no_vat + comp; else subtotal_no_vat)
        $vatBase = $subtotalWithComp;
        if ($vatBase === null && $subtotalNoVat !== null) {
            $vatBase = $inputVatComp !== null
                ? bcadd($subtotalNoVat, $inputVatComp, self::MONEY_SCALE)
                : $subtotalNoVat;
        }

        // Verify base + VAT ≈ grand_total
        if ($vatBase !== null && $vatAmount !== null && $grandTotal !== null) {
            $expectedGrand = bcadd($vatBase, $vatAmount, self::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedGrand, $grandTotal)) {
                return [
                    'ok' => false,
                    'reason' => 'grand_total_vat_sum_mismatch',
                    'error_location' => null,
                    'tax_regime' => null,
                    'vat_rate' => $vatRate,
                    'compensation_amount' => $inputVatComp,
                    'total_amount' => $grandTotal,
                ];
            }
        }

        // Verify VAT rate arithmetic when base, rate, and VAT amount are all known
        if ($vatBase !== null && $vatRate !== null && $vatAmount !== null && bccomp($vatRate, '0', 2) > 0) {
            $expectedVat = bcround(bcdiv(bcmul($vatBase, $vatRate, 6), '100', 6), self::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedVat, $vatAmount)) {
                return [
                    'ok' => false,
                    'reason' => 'vat_rate_amount_mismatch',
                    'error_location' => null,
                    'tax_regime' => null,
                    'vat_rate' => $vatRate,
                    'compensation_amount' => $inputVatComp,
                    'total_amount' => $grandTotal ?? $vatBase,
                ];
            }
        }

        // Verify USN without output VAT: subtotal_no_vat + input_vat_compensation ≈ grand_total
        if ($vatAmount === null && $subtotalNoVat !== null && $inputVatComp !== null && $grandTotal !== null) {
            $expectedGrand = bcadd($subtotalNoVat, $inputVatComp, self::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedGrand, $grandTotal)) {
                return [
                    'ok' => false,
                    'reason' => 'usn_grand_total_mismatch',
                    'error_location' => null,
                    'tax_regime' => null,
                    'vat_rate' => null,
                    'compensation_amount' => $inputVatComp,
                    'total_amount' => $grandTotal,
                ];
            }
        }

        $taxRegime = $this->inferTaxRegime($vatRate, $hasUsnSignal, $hasVatExemptSignal || ($vatAmount === null && $grandTotal !== null && $subtotalNoVat !== null && bccomp($grandTotal, $subtotalNoVat, 2) === 0));
        $effectiveTotal = $grandTotal ?? $subtotalWithComp ?? $subtotalNoVat;

        // Always compute sum of item totals (scaled by unit_scale_rub BEFORE rounding) and reconcile
        // explicit subtotals/grand totals against item sums + identified adjustments/taxes.
        $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;
        if ($estimateType->hasCostTotals()) {
            $itemsCurrSum = '0.00';
            $hasAnyCurr = false;
            $itemsBaseSum = '0.00';
            $hasAnyBase = false;
            $items = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (is_string($item['total_price_curr'] ?? null)
                    && ($scaledCurr = $this->scaleMoney($item['total_price_curr'], $unitScaleRub, self::MONEY_SCALE)) !== null) {
                    $itemsCurrSum = bcadd($itemsCurrSum, $scaledCurr, self::MONEY_SCALE);
                    $hasAnyCurr = true;
                }
                if (is_string($item['total_price_base'] ?? null)
                    && ($scaledBase = $this->scaleMoney($item['total_price_base'], $unitScaleRub, self::MONEY_SCALE)) !== null) {
                    $itemsBaseSum = bcadd($itemsBaseSum, $scaledBase, self::MONEY_SCALE);
                    $hasAnyBase = true;
                }
            }

            $itemsSum = $hasAnyCurr ? $itemsCurrSum : ($hasAnyBase ? $itemsBaseSum : null);

            if ($itemsSum !== null) {
                $itemsWithAdjustments = bcadd($itemsSum, $additiveBeforeVat, self::MONEY_SCALE);

                if ($subtotalNoVat !== null) {
                    $matchesSubtotal = $this->withinTaxTolerance($itemsSum, $subtotalNoVat)
                        || (bccomp($additiveBeforeVat, '0.00', 2) !== 0 && $this->withinTaxTolerance($itemsWithAdjustments, $subtotalNoVat));
                    if (! $matchesSubtotal) {
                        return [
                            'ok' => false,
                            'reason' => 'items_sum_subtotal_mismatch',
                            'error_location' => null,
                            'tax_regime' => null,
                            'vat_rate' => $vatRate,
                            'compensation_amount' => $inputVatComp,
                            'total_amount' => $effectiveTotal,
                        ];
                    }
                }

                if ($subtotalWithComp !== null) {
                    $expectedWithComp = bcadd($itemsWithAdjustments, $inputVatComp ?? '0.00', self::MONEY_SCALE);
                    $matchesSubComp = $this->withinTaxTolerance($expectedWithComp, $subtotalWithComp)
                        || ($subtotalNoVat !== null
                            && $this->withinTaxTolerance(bcadd($subtotalNoVat, $inputVatComp ?? '0.00', self::MONEY_SCALE), $subtotalWithComp)
                            && ($this->withinTaxTolerance($itemsSum, $subtotalNoVat) || $this->withinTaxTolerance($itemsWithAdjustments, $subtotalNoVat)));
                    if (! $matchesSubComp) {
                        return [
                            'ok' => false,
                            'reason' => 'items_sum_subtotal_with_compensation_mismatch',
                            'error_location' => null,
                            'tax_regime' => null,
                            'vat_rate' => $vatRate,
                            'compensation_amount' => $inputVatComp,
                            'total_amount' => $grandTotal ?? $subtotalWithComp,
                        ];
                    }
                }

                // Reconcile EVERY explicit grand total against items + applicable adjustments/taxes
                // INDEPENDENTLY of subtotal validation (subtotal=100 + item=100 + grand=9999 MUST fail!).
                if ($grandTotals !== []) {
                    $expectedFromItems = $itemsWithAdjustments;
                    if ($inputVatComp !== null) {
                        $expectedFromItems = bcadd($expectedFromItems, $inputVatComp, self::MONEY_SCALE);
                    }
                    if ($vatAmount !== null) {
                        $expectedFromItems = bcadd($expectedFromItems, $vatAmount, self::MONEY_SCALE);
                    }
                    foreach ($grandTotals as $declaredGrandTotal) {
                        if (! $this->withinTaxTolerance($expectedFromItems, $declaredGrandTotal)) {
                            return [
                                'ok' => false,
                                'reason' => 'items_sum_grand_total_mismatch',
                                'error_location' => null,
                                'tax_regime' => null,
                                'vat_rate' => $vatRate,
                                'compensation_amount' => $inputVatComp,
                                'total_amount' => $declaredGrandTotal,
                            ];
                        }
                    }
                } elseif ($subtotalNoVat === null && $subtotalWithComp === null) {
                    $effectiveTotal = $itemsSum;
                }
            }
        }

        return [
            'ok' => true,
            'reason' => null,
            'error_location' => null,
            'tax_regime' => $taxRegime,
            'vat_rate' => $vatRate ?? $taxRegime?->vatRate(),
            'compensation_amount' => $inputVatComp,
            'total_amount' => $effectiveTotal,
        ];
    }

    /**
     * Builds a canonical `AttachedEstimate` v2 array for a single verified spreadsheet sheet.
     *
     * @param  array<string, mixed>  $sheetData
     * @param  array{
     *     ok: bool,
     *     reason: ?string,
     *     error_location: ?string,
     *     tax_regime: ?TaxRegime,
     *     vat_rate: ?string,
     *     compensation_amount: ?string,
     *     total_amount: ?string
     * }  $taxCheck
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $resourceSourceLocations
     * @return AttachedEstimate
     */
    private function buildAttachedEstimate(
        int $ordinal,
        ColumnMapperSheet $mappedSheet,
        array $sheetData,
        array $taxCheck,
        array $meta,
        ?string $filename,
        array &$resourceSourceLocations = [],
    ): array {
        $passportMap = $mappedSheet->passportMap();
        $sheetNumber = is_int($sheetData['sheet_number'] ?? null) ? $sheetData['sheet_number'] : $ordinal;
        $unitScaleRub = $mappedSheet->unit_scale_rub;

        // Interleave sections, subsections, and items in strict Excel row order
        /** @var list<array{sort_row: int, sort_tie: int, row: AttachedRow, res_locations: list<string>}> $timeline */
        $timeline = [];
        $tie = 0;

        $sections = is_array($sheetData['sections'] ?? null) ? $sheetData['sections'] : [];
        foreach ($sections as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $r = is_int($sec['row'] ?? null) ? $sec['row'] : 1;
            $title = trim(is_string($sec['name'] ?? null) ? $sec['name'] : '');
            if ($title === '') {
                continue;
            }
            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $this->makeHeaderAttachedRow(
                    rowIndex: $r,
                    rowType: RowType::SectionHeader->value,
                    name: $title,
                    sourceLocation: is_string($sec['source_location'] ?? null) ? $sec['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                ),
                'res_locations' => [],
            ];
        }

        $subsections = is_array($sheetData['subsections'] ?? null) ? $sheetData['subsections'] : [];
        foreach ($subsections as $sub) {
            if (! is_array($sub)) {
                continue;
            }
            $r = is_int($sub['row'] ?? null) ? $sub['row'] : 1;
            $title = trim(is_string($sub['name'] ?? null) ? $sub['name'] : '');
            if ($title === '') {
                continue;
            }
            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $this->makeHeaderAttachedRow(
                    rowIndex: $r,
                    rowType: RowType::SubsectionHeader->value,
                    name: $title,
                    sourceLocation: is_string($sub['source_location'] ?? null) ? $sub['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                ),
                'res_locations' => [],
            ];
        }

        $items = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
        $itemCount = 0;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $r = is_int($item['row'] ?? null) ? $item['row'] : 1;
            $name = trim(is_string($item['name'] ?? null) ? $item['name'] : '');
            if ($name === '') {
                continue;
            }
            $itemCount++;
            $rowType = is_string($item['row_type'] ?? null) && in_array($item['row_type'], ['item', 'summary_row'], true)
                ? $item['row_type']
                : RowType::Item->value;

            /** @var list<AttachedResource> $mappedResources */
            $mappedResources = [];
            /** @var list<string> $resLocations */
            $resLocations = [];
            if ($rowType === RowType::Item->value && is_array($item['resources'] ?? null)) {
                foreach ($item['resources'] as $res) {
                    if (! is_array($res)) {
                        continue;
                    }
                    $resName = trim(is_string($res['name'] ?? null) ? $res['name'] : '');
                    if ($resName === '') {
                        continue;
                    }
                    $resTypeRaw = is_string($res['resource_type'] ?? null) ? $res['resource_type'] : ResourceType::Other->value;
                    $resType = ResourceType::tryFrom($resTypeRaw) ?? ResourceType::Other;
                    $resRow = is_int($res['row'] ?? null) ? $res['row'] : $r;
                    $resLocations[] = is_string($res['source_location'] ?? null) && trim($res['source_location']) !== ''
                        ? $res['source_location']
                        : "sheet:{$sheetNumber}:row:{$resRow}";
                    $mappedResources[] = [
                        'resource_type' => $resType->value,
                        'name' => $resName,
                        'code' => $this->nullableString($res['code'] ?? null),
                        'unit' => $this->nullableString($res['unit'] ?? null),
                        'quantity' => $this->roundScale($this->nullableString($res['quantity'] ?? null), self::QUANTITY_SCALE),
                        'is_deductible' => ($res['is_deductible'] ?? false) === true,
                        'price_base' => $this->scaleUnitPrice($this->nullableString($res['price_base'] ?? null), $unitScaleRub),
                        'price_curr' => $this->scaleUnitPrice($this->nullableString($res['price_curr'] ?? null), $unitScaleRub),
                        'index_code' => $this->nullableString($res['index_code'] ?? null),
                        'index_value' => $this->roundScale($this->nullableString($res['index_value'] ?? null), self::QUANTITY_SCALE),
                        'transport_cost' => null,
                        'zsr_cost' => null,
                    ];
                }
            }

            /** @var list<AttachedModifier> $modifiers */
            $modifiers = [];
            $costCoeff = $this->roundScale($this->nullableString($item['cost_coefficients'] ?? null), self::QUANTITY_SCALE);
            if ($costCoeff !== null && bccomp($costCoeff, '1', 6) !== 0) {
                $modifiers[] = [
                    'code' => $this->nullableString($item['cost_coefficients_raw'] ?? null),
                    'value' => $costCoeff,
                    'kind' => ModifierKind::Other->value,
                ];
            }

            $ks3Amounts = null;
            if (is_array($item['ks3_amounts'] ?? null)) {
                $ks3Amounts = [
                    'since_start' => $this->scaleMoney($this->nullableString($item['ks3_amounts']['since_start'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                    'since_year_start' => $this->scaleMoney($this->nullableString($item['ks3_amounts']['since_year_start'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                    'reporting_period' => $this->scaleMoney($this->nullableString($item['ks3_amounts']['reporting_period'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                ];
            }

            $attachedRow = [
                'row_index' => $r,
                'row_type' => $rowType,
                'name' => $name,
                'source_location' => is_string($item['source_location'] ?? null) ? $item['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                'code' => $this->nullableString($item['code'] ?? null),
                'unit' => $this->nullableString($item['unit'] ?? null),
                'quantity' => $this->roundScale($this->nullableString($item['quantity'] ?? null), self::QUANTITY_SCALE),
                'is_deductible' => ($item['is_deductible'] ?? false) === true,
                'unit_price_base' => $this->scaleUnitPrice($this->nullableString($item['unit_price_base'] ?? null), $unitScaleRub),
                'unit_price_curr' => $this->scaleUnitPrice($this->nullableString($item['unit_price_curr'] ?? null), $unitScaleRub),
                'index_code' => $this->nullableString($item['index_code'] ?? null),
                'index_value' => $this->roundScale($this->nullableString($item['index_value'] ?? null), self::QUANTITY_SCALE),
                'total_price_base' => $this->scaleMoney($this->nullableString($item['total_price_base'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'total_price_curr' => $this->scaleMoney($this->nullableString($item['total_price_curr'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'fot_curr' => $this->scaleMoney($this->nullableString($item['fot_curr'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'nr_amount' => $this->scaleMoney($this->nullableString($item['nr_amount'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'sp_amount' => $this->scaleMoney($this->nullableString($item['sp_amount'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'nr_rate_base' => $this->roundScale($this->nullableString($item['nr_rate_base'] ?? null), 2),
                'nr_coeff' => $this->roundScale($this->nullableString($item['nr_coeff'] ?? null), 7),
                'nr_rate_applied' => $this->roundScale($this->nullableString($item['nr_rate_applied'] ?? null), 2),
                'sp_rate_base' => $this->roundScale($this->nullableString($item['sp_rate_base'] ?? null), 2),
                'sp_coeff' => $this->roundScale($this->nullableString($item['sp_coeff'] ?? null), 7),
                'sp_rate_applied' => $this->roundScale($this->nullableString($item['sp_rate_applied'] ?? null), 2),
                'source_position_number' => $this->nullableString($item['num'] ?? null),
                'work_type_name' => null,
                'vor_formula' => $this->nullableString($item['vor_formula'] ?? null),
                'vor_project_link' => $this->nullableString($item['vor_project_link'] ?? null),
                'equipment_costs' => null,
                'modifiers' => $modifiers,
                'ks3_amounts' => $ks3Amounts,
                'quality' => null,
                'resources' => $mappedResources,
            ];

            $timeline[] = [
                'sort_row' => $r,
                'sort_tie' => ++$tie,
                'row' => $attachedRow,
                'res_locations' => $resLocations,
            ];
        }

        usort($timeline, static fn (array $a, array $b): int => [$a['sort_row'], $a['sort_tie']] <=> [$b['sort_row'], $b['sort_tie']]);

        // Ensure strictly increasing unique row_index for AttachedEstimateContract
        /** @var list<AttachedRow> $rows */
        $rows = [];
        $lastRowIndex = 0;
        foreach ($timeline as $entry) {
            $row = $entry['row'];
            $idx = max($lastRowIndex + 1, (int) $row['row_index']);
            $row['row_index'] = $idx;
            $lastRowIndex = $idx;
            foreach ($entry['res_locations'] as $resIdx => $loc) {
                $resourceSourceLocations["{$ordinal}:{$idx}:{$resIdx}"] = $loc;
            }
            $rows[] = $row;
        }

        /** @var list<AttachedTotal> $totals */
        $totals = [];
        $rawTotals = is_array($sheetData['totals'] ?? null) ? $sheetData['totals'] : [];
        foreach ($rawTotals as $idx => $tot) {
            if (! is_array($tot)) {
                continue;
            }
            $label = trim(is_string($tot['name'] ?? null) ? $tot['name'] : '');
            if ($label === '') {
                continue;
            }
            $r = is_int($tot['row'] ?? null) ? $tot['row'] : ($idx + 1);
            $rawKind = is_string($tot['total_kind'] ?? null) ? $tot['total_kind'] : TotalKind::Other->value;
            $totalKind = TotalKind::tryFrom($rawKind) ?? TotalKind::Other;
            // Provider/attached v2 schema excludes legacy TotalKind::Total
            if ($totalKind === TotalKind::Total) {
                $totalKind = TotalKind::GrandTotal;
            }
            $chapterNumber = is_int($tot['chapter_number'] ?? null) && $tot['chapter_number'] >= 1
                ? $tot['chapter_number']
                : null;
            $totals[] = [
                'node_id' => "s{$sheetNumber}_t".($idx + 1),
                'parent_id' => null,
                'label' => $label,
                'value' => $this->scaleMoney($this->nullableString($tot['amount'] ?? null), $unitScaleRub, self::MONEY_SCALE),
                'source_location' => is_string($tot['source_location'] ?? null) ? $tot['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                'kind' => $totalKind->value,
                'rate' => $this->roundScale($this->nullableString($tot['rate'] ?? null), self::QUANTITY_SCALE),
                'chapter_number' => $chapterNumber,
            ];
        }

        $effectiveFormVariant = is_string($sheetData['form_variant'] ?? null)
            ? (EstimateFormVariant::tryFrom($sheetData['form_variant']) ?? $mappedSheet->form_variant)
            : $mappedSheet->form_variant;
        $effectiveCalcMethod = is_string($sheetData['calc_method'] ?? null)
            ? (CalcMethod::tryFrom($sheetData['calc_method']) ?? $mappedSheet->calc_method)
            : $mappedSheet->calc_method;
        $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;

        $passport = [
            'estimate_type' => $estimateType->value,
            'reference' => $this->nullableString($passportMap['reference'] ?? null),
            'target' => null,
            'form_variant' => $effectiveFormVariant?->value,
            'calc_method' => $effectiveCalcMethod?->value,
            'tax_regime' => $taxCheck['tax_regime']?->value,
            'vat_rate' => $taxCheck['vat_rate'],
            'input_vat_compensation_amount' => $taxCheck['compensation_amount'],
            'base_year' => $this->extractYear($passportMap['base_year'] ?? $passportMap['regulatory_base'] ?? null),
            'price_level' => $this->nullableString($passportMap['price_level'] ?? null),
            'regulatory_base' => $this->nullableString($passportMap['regulatory_base'] ?? null),
            'regulatory_amendments' => $this->nullableString($passportMap['regulatory_amendments'] ?? null),
            'frsn_date' => $this->extractIsoDate($passportMap['frsn_date'] ?? null),
            'index_letter' => $this->nullableString($passportMap['index_letter'] ?? null),
            'estimate_guid' => $this->nullableString($passportMap['estimate_guid'] ?? null),
            'object_name' => $this->nullableString($passportMap['object_name'] ?? null),
            'address' => $this->nullableString($passportMap['address'] ?? null),
            'software' => $this->nullableString($passportMap['software'] ?? ($meta['software'] ?? null)),
            'document_number' => $this->nullableString($passportMap['document_number'] ?? null),
            'document_date' => $this->extractIsoDate($passportMap['document_date'] ?? null),
            'period_start' => $this->extractIsoDate($passportMap['period_start'] ?? null),
            'period_end' => $this->extractIsoDate($passportMap['period_end'] ?? null),
            'contract_number' => $this->nullableString($passportMap['contract_number'] ?? null),
            'contract_date' => $this->extractIsoDate($passportMap['contract_date'] ?? null),
            'labor_hours_workers' => $this->roundScale($this->nullableString($passportMap['labor_hours_workers'] ?? null), self::QUANTITY_SCALE),
            'labor_hours_machinists' => $this->roundScale($this->nullableString($passportMap['labor_hours_machinists'] ?? null), self::QUANTITY_SCALE),
            'unit_scale_rub' => $mappedSheet->unit_scale_rub,
            'rows_expected' => $itemCount,
        ];

        $sourceRowStart = is_int($sheetData['source_row_start'] ?? null) && $sheetData['source_row_start'] >= 1
            ? $sheetData['source_row_start']
            : null;
        $sourceRowEnd = is_int($sheetData['source_row_end'] ?? null) && $sheetData['source_row_end'] >= 1
            ? $sheetData['source_row_end']
            : null;

        return [
            'ordinal' => $ordinal,
            'currency' => 'RUB',
            'estimate_number' => $this->nullableString($passportMap['estimate_number'] ?? $passportMap['document_number'] ?? $filename),
            'source_sheet_name' => $mappedSheet->sheet_name,
            'source_row_start' => $sourceRowStart,
            'source_row_end' => $sourceRowEnd !== null && $sourceRowStart !== null ? max($sourceRowStart, $sourceRowEnd) : $sourceRowEnd,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $taxCheck['total_amount'],
            'passport' => $passport,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @return AttachedRow
     */
    private function makeHeaderAttachedRow(int $rowIndex, string $rowType, string $name, string $sourceLocation): array
    {
        return [
            'row_index' => $rowIndex,
            'row_type' => $rowType,
            'source_position_number' => null,
            'code' => null,
            'name' => $name,
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => null,
            'total_price_curr' => null,
            'work_type_name' => null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => [],
        ];
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     */
    private function withinTaxTolerance(string $expected, string $actual): bool
    {
        $diff = bcsub($expected, $actual, self::MONEY_SCALE);
        if (bccomp($diff, '0', self::MONEY_SCALE) < 0) {
            $diff = bcsub('0', $diff, self::MONEY_SCALE);
        }

        $absActual = bccomp($actual, '0', self::MONEY_SCALE) < 0
            ? bcsub('0', $actual, self::MONEY_SCALE)
            : $actual;
        $relative = bcmul($absActual, self::TAX_TOLERANCE_RATIO, self::MONEY_SCALE);
        $tolerance = bccomp($relative, self::TAX_TOLERANCE_MIN_RUB, self::MONEY_SCALE) > 0
            ? $relative
            : self::TAX_TOLERANCE_MIN_RUB;

        return bccomp($diff, $tolerance, self::MONEY_SCALE) <= 0;
    }

    private function inferTaxRegime(?string $vatRate, bool $hasUsnSignal, bool $hasVatExemptSignal): ?TaxRegime
    {
        if ($vatRate !== null && ($norm = DecimalNormalizer::normalize($vatRate, allowLeadingDot: true)) !== null) {
            if (bccomp($norm, '22', 2) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if (bccomp($norm, '20', 2) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if (bccomp($norm, '10', 2) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if (bccomp($norm, '5', 2) === 0) {
                return TaxRegime::UsnVat5;
            }
            if (bccomp($norm, '7', 2) === 0) {
                return TaxRegime::UsnVat7;
            }
            if (bccomp($norm, '0', 2) === 0) {
                return $hasUsnSignal ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        if ($hasUsnSignal) {
            return TaxRegime::UsnNoVatCompensation;
        }

        if ($hasVatExemptSignal) {
            return TaxRegime::VatExemptNoCompensation;
        }

        return null;
    }

    /**
     * Filters parsed item rows to ONLY those with usable non-empty names BEFORE counting
     * rows or summing item money so an unnamed row can never contribute money and then get
     * dropped during canonical construction.
     *
     * @param  array<array-key, mixed>  $rawItems
     * @return array{emittable: list<array<string, mixed>>, dropped_with_values: int}
     */
    private function partitionEmittableItems(array $rawItems): array
    {
        $emittable = [];
        $droppedWithValues = 0;

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemMap = $this->toStringMap($item);
            $name = trim(is_string($itemMap['name'] ?? null) ? $itemMap['name'] : '');
            if ($name !== '') {
                $emittable[] = $itemMap;

                continue;
            }

            $hasSignificantValues = false;
            foreach (['total_price_curr', 'total_price_base', 'unit_price_curr', 'unit_price_base', 'quantity', 'amount', 'num'] as $field) {
                $val = $itemMap[$field] ?? null;
                if (is_string($val) && trim($val) !== '') {
                    $hasSignificantValues = true;
                    break;
                }
            }
            if ($hasSignificantValues) {
                $droppedWithValues++;
            }
        }

        return [
            'emittable' => $emittable,
            'dropped_with_values' => $droppedWithValues,
        ];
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

    private function hasRequiredColumnsForSheet(
        ColumnMapperSheet $mappedSheet,
        EstimateType $estimateType,
        bool $isKs3,
    ): bool {
        $cols = $mappedSheet->columns;
        if ($cols->name === null) {
            return false;
        }

        if ($isKs3) {
            return $cols->hasAnyKs3Column();
        }

        if (! $estimateType->hasCostTotals()) {
            return $cols->quantity !== null;
        }

        if (in_array($estimateType, [EstimateType::ObjectEstimate, EstimateType::SummaryEstimate], true)
            || in_array($mappedSheet->form_variant, [EstimateFormVariant::ObjectEstimate301, EstimateFormVariant::SummaryEstimate301], true)) {
            return $cols->total_price_curr !== null || $cols->total_price_base !== null;
        }

        if ($cols->quantity === null) {
            return false;
        }

        if (in_array($mappedSheet->form_variant, [
            EstimateFormVariant::Rim421_12Col,
            EstimateFormVariant::Resource421_10Col,
            EstimateFormVariant::Ks2Okud0322005,
        ], true)) {
            return $cols->total_price_curr !== null;
        }

        return $cols->total_price_curr !== null || $cols->total_price_base !== null;
    }

    /**
     * Reserves bounded preview budget per sheet so a giant Sheet A can never push Sheet B
     * out of the preview window.
     *
     * @param  list<list<string>>  $sectionsLines
     */
    private function assemblePerSheetBoundedPreview(string $prefix, array $sectionsLines, int $limit): string
    {
        if ($sectionsLines === []) {
            return $this->boundToCharLimit($prefix, '', $limit);
        }

        $sectionCount = count($sectionsLines);
        $joinedSections = array_map(static fn (array $lines): string => implode("\n", $lines), $sectionsLines);
        $fullBody = implode("\n\n", $joinedSections);
        if (mb_strlen($prefix.$fullBody, 'UTF-8') <= $limit) {
            return $prefix.$fullBody;
        }

        $prefixLen = mb_strlen($prefix, 'UTF-8');
        $separatorBudget = max(0, ($sectionCount - 1) * 2);
        $bodyBudget = max(128, $limit - $prefixLen - $separatorBudget);

        // Two-pass water-filling allocation: small sheets keep full text, remaining budget splits evenly across large sheets.
        $lengths = array_map(static fn (string $s): int => mb_strlen($s, 'UTF-8'), $joinedSections);
        $allocations = array_fill(0, $sectionCount, 0);
        $remainingBudget = $bodyBudget;
        $remainingIndices = array_keys($joinedSections);

        while ($remainingIndices !== []) {
            $share = max(64, intdiv($remainingBudget, count($remainingIndices)));
            $shrunk = false;
            $nextIndices = [];
            foreach ($remainingIndices as $idx) {
                $length = $lengths[$idx] ?? throw new \LogicException('Missing section length.');
                if ($length <= $share) {
                    $allocations[$idx] = $length;
                    $remainingBudget -= $length;
                    $shrunk = true;
                } else {
                    $nextIndices[] = $idx;
                }
            }
            if (! $shrunk) {
                $evenShare = max(64, intdiv(max(0, $remainingBudget), count($remainingIndices)));
                foreach ($remainingIndices as $idx) {
                    $allocations[$idx] = $evenShare;
                }
                break;
            }
            $remainingIndices = $nextIndices;
        }

        $boundedSections = [];
        foreach ($sectionsLines as $idx => $lines) {
            $budget = max(64, $allocations[$idx] ?? throw new \LogicException('Missing section allocation.'));
            $full = $joinedSections[$idx] ?? throw new \LogicException('Missing joined section.');
            if (mb_strlen($full, 'UTF-8') <= $budget) {
                $boundedSections[] = $full;

                continue;
            }

            $boundedSections[] = $this->boundSingleSheetLines($lines, $budget);
        }

        return $this->boundToCharLimit($prefix, implode("\n\n", $boundedSections), $limit);
    }

    /**
     * @param  list<string>  $lines
     */
    private function boundSingleSheetLines(array $lines, int $budget): string
    {
        if ($lines === []) {
            return '';
        }

        $header = $lines[0];
        $headerLen = mb_strlen($header, 'UTF-8');
        if ($headerLen >= $budget) {
            return mb_substr($header, 0, $budget, 'UTF-8');
        }

        $remainingLines = array_slice($lines, 1);
        if ($remainingLines === []) {
            return $header;
        }

        $marker = '... [sheet rows truncated to per-sheet budget] ...';
        $markerCost = mb_strlen($marker, 'UTF-8') + 2;
        $avail = $budget - $headerLen - 1;

        if ($avail <= $markerCost) {
            $body = implode("\n", $remainingLines);

            return $header."\n".mb_substr($body, 0, max(1, $avail), 'UTF-8');
        }

        // Take head rows and tail rows evenly inside the per-sheet budget
        $headLines = [];
        $tailLines = [];
        $headBudget = intdiv($avail - $markerCost, 2);
        $tailBudget = $avail - $markerCost - $headBudget;

        $usedHead = 0;
        $leftIdx = 0;
        $rightIdx = count($remainingLines) - 1;
        while ($leftIdx <= $rightIdx) {
            $line = $remainingLines[$leftIdx] ?? throw new \LogicException('Missing head line.');
            $cost = mb_strlen($line, 'UTF-8') + ($headLines === [] ? 0 : 1);
            if ($usedHead + $cost > $headBudget) {
                if ($headLines === [] && $headBudget > 16) {
                    $headLines[] = mb_substr($line, 0, $headBudget, 'UTF-8');
                    $leftIdx++;
                }
                break;
            }
            $headLines[] = $line;
            $usedHead += $cost;
            $leftIdx++;
        }

        $usedTail = 0;
        while ($rightIdx >= $leftIdx) {
            $line = $remainingLines[$rightIdx] ?? throw new \LogicException('Missing tail line.');
            $cost = mb_strlen($line, 'UTF-8') + ($tailLines === [] ? 0 : 1);
            if ($usedTail + $cost > $tailBudget) {
                break;
            }
            array_unshift($tailLines, $line);
            $usedTail += $cost;
            $rightIdx--;
        }

        $result = [$header, ...$headLines];
        if ($leftIdx <= $rightIdx) {
            $result[] = $marker;
        }
        foreach ($tailLines as $tl) {
            $result[] = $tl;
        }

        return implode("\n", $result);
    }

    private function boundToCharLimit(string $prefix, string $body, int $limit): string
    {
        $full = $prefix.$body;
        if (mb_strlen($full, 'UTF-8') <= $limit) {
            return $full;
        }

        $prefixLen = mb_strlen($prefix, 'UTF-8');
        if ($prefixLen >= $limit - 64) {
            return mb_substr($full, 0, $limit, 'UTF-8');
        }

        $budget = $limit - $prefixLen;
        $marker = "\n... [truncated] ...\n";
        $markerLen = mb_strlen($marker, 'UTF-8');
        $half = max(1, intdiv($budget - $markerLen, 2));

        return $prefix
            .mb_substr($body, 0, $half, 'UTF-8')
            .$marker
            .mb_substr($body, -$half, null, 'UTF-8');
    }

    /**
     * Scales monetary strings by unit_scale_rub (1 or 1000) via BCMath BEFORE rounding.
     *
     * @return numeric-string|null
     */
    private function scaleMoney(?string $raw, int $unitScaleRub, int $scale): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true);
        if ($normalized === null) {
            return null;
        }

        $scaled = $unitScaleRub > 1
            ? bcmul($normalized, (string) $unitScaleRub, max(6, $scale + 4))
            : $normalized;

        return bcround($scaled, $scale, RoundingMode::HalfAwayFromZero);
    }

    /**
     * Scales unit and resource prices by unit_scale_rub while preserving fractional precision up to UNIT_PRICE_SCALE (6),
     * trimming excess trailing zeros down to MONEY_SCALE (2) so exact kopeks keep `.00` and sub-kopek prices stay exact.
     *
     * @return numeric-string|null
     */
    private function scaleUnitPrice(?string $raw, int $unitScaleRub): ?string
    {
        $rounded = $this->scaleMoney($raw, $unitScaleRub, self::UNIT_PRICE_SCALE);
        if ($rounded === null) {
            return null;
        }

        $fraction = explode('.', $rounded, 2)[1] ?? '';
        $scale = max(self::MONEY_SCALE, strlen(rtrim($fraction, '0')));

        return bcround($rounded, $scale, RoundingMode::HalfAwayFromZero);
    }

    /** @return numeric-string|null */
    private function roundScale(?string $raw, int $scale): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true);
        if ($normalized === null) {
            return null;
        }

        return bcround($normalized, $scale);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function extractYear(?string $text): ?int
    {
        if ($text === null || $text === '') {
            return null;
        }

        return preg_match('/\b(19\d{2}|20\d{2})\b/', $text, $m) === 1 ? (int) $m[1] : null;
    }

    private function extractIsoDate(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $trimmed = trim($text);
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})$/', $trimmed, $m) === 1) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);

            return $dt !== false && $dt->format('Y-m-d') === $m[1] ? $m[1] : null;
        }

        if (preg_match('/^([0-9]{2})\.([0-9]{2})\.([0-9]{4})$/', $trimmed, $m) === 1) {
            $iso = "{$m[3]}-{$m[2]}-{$m[1]}";
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);

            return $dt !== false && $dt->format('Y-m-d') === $iso ? $iso : null;
        }

        return null;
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

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $this->toStringMap($decoded) : [];
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toStringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }
}
