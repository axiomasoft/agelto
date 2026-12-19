<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningPolicy;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Console\Command;

final readonly class LiveEstimateRun
{
    public function __construct(
        private AnalysisRecipeFactory $recipeFactory,
        private LiveEstimateReport $report,
        private LiveEstimateCall $calls,
        private CliAnalysisStorage $storage,
        private CliAnalysisWork $work,
        private EstimateParseProfile $profiles,
        private CliEstimateVerification $verification,
    ) {}

    public function runLive(
        Command $console,
        string $format,
        string $sourcePath,
        string $rawText,
        string $anchoredText,
        ContentHash $preparationHash,
        PageSourceManifest $manifest,
        RepresentationCoverage $coverageSpec,
        CoverageStrategy $coverage,
        string $stage,
        ?string $defaultGoldPath,
    ): int {
        $capRaw = $this->profiles->optionNullableString($console, 'cap');
        $capParsed = $capRaw !== null ? EstimateBcMath::parse($capRaw) : null;
        if ($capParsed === null || bccomp($capParsed, '0', 8) <= 0) {
            $console->error('Режим --live требует явного положительного --cap=<USD>.');

            return Command::FAILURE;
        }
        $capUsd = bcadd($capParsed, '0', 8);

        $profileOption = $this->profiles->optionNullableString($console, 'profile');

        try {
            $connection = $this->profiles->resolveActiveConnection($profileOption, $this->profiles->localAnalysisInput($manifest, $coverageSpec, $rawText));
        } catch (\Throwable $failure) {
            $console->error('Нет активного provisioned-подключения: '.$failure->getMessage());

            return Command::FAILURE;
        }

        $targetRow = app(SourceCatalogRepository::class)->targetForCall(
            platformId: null,
            providerKey: $connection->context->provider,
            capability: 'provider',
            origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
        );
        if ($targetRow === null) {
            $console->error('Не зарегистрирован target в prc_source_targets для выбранного провайдера/origin.');

            return Command::FAILURE;
        }

        $finance = app(FinancialReservationRepository::class);
        try {
            $periodId = $connection->periodId !== ''
                ? $connection->periodId
                : $finance->currentPeriod($connection->context->account, $connection->pricing->currency);
        } catch (OperationDenied $denied) {
            $console->error('Бюджетный период недоступен: '.$denied->getMessage());

            return Command::FAILURE;
        }

        if (bccomp($connection->pricing->upperBound, $capUsd, 8) > 0) {
            $console->error("Превышен --cap={$capUsd} USD до запуска ".TaskPurpose::Screening->value.'.');

            return Command::FAILURE;
        }

        $recipe = $this->recipeFactory->make($preparationHash, $connection->context, $coverage);
        $targetId = new ProcessUuid($targetRow->string('id'));
        $receipts = app(ReceiptStore::class);
        $requests = app(RequestRepository::class);
        $validator = app(StructuredTaskValidator::class);

        $this->storage->ensureCliProcessAuthority();
        $domains = $this->storage->ensureCliStorageDomains();
        $run = $this->storage->persistCliAnalysisRun(
            format: $format,
            sourcePath: $sourcePath,
            rawText: $rawText,
            manifest: $manifest,
            coverageSpec: $coverageSpec,
            recipe: $recipe,
            domains: $domains,
            authorizedStage: $stage,
            capUsd: $capUsd,
        );
        $coordinator = app(AnalysisCallCoordinator::class);
        $works = app(WorkStoreRepository::class);
        $finalizer = app(WorkFinalizer::class);
        $screeningWorkId = $this->work->storeScreening($works, $run);

        /** @var list<WorkId> $trackedWorkIds */
        $trackedWorkIds = [$screeningWorkId];
        $openLease = null;

        try {
            $session = new LiveEstimateSession(
                run: $run,
                connection: $connection,
                targetId: $targetId,
                periodId: $periodId,
                manifest: $manifest,
                validator: $validator,
                coordinator: $coordinator,
                requests: $requests,
                receipts: $receipts,
                capUsd: $capUsd,
            );
            $totalCost = '0.00000000';
            $primaryExtractCost = '0.00000000';
            $usageTotals = ['uncached_input' => 0, 'cached_input' => 0, 'output' => 0, 'thinking' => 0];
            $extractedEstimates = [];
            $extractedRanges = [];

            $wholeRange = new PageRange(0, $manifest->pageCount);
            $screeningLease = $this->work->admitAndClaimCliWork($console, $screeningWorkId, StageCode::Screening, $run, 'screening', $connection->pricing->upperBound);
            if ($screeningLease === null) {
                return Command::FAILURE;
            }
            $openLease = $screeningLease;
            $screeningContext = app(ExecutionContextFactory::class)->open($screeningLease);
            $screeningText = (new ScreeningPreviewBuilder(app(AnalysisRepresentation::class)))->buildForRun($run, $screeningContext);
            $screeningOutcome = $this->calls->executeLiveCall(
                $console,
                $session,
                lease: $screeningLease,
                purpose: TaskPurpose::Screening,
                range: $wholeRange,
                promptText: $screeningText,
                inputHash: $run->screeningInputHash(),
                totalCost: $totalCost,
                usageTotals: $usageTotals,
            );
            if ($screeningOutcome === null) {
                return Command::FAILURE;
            }
            $totalCost = bcadd($totalCost, $screeningOutcome['settled_cost'], 8);
            $screeningData = $screeningOutcome['validation']?->data;
            if (! $screeningData instanceof ScreeningOutputV2
                && ! $screeningData instanceof ScreeningResult
                && ! $screeningData instanceof LegacyScreeningResult
                && ! $screeningData instanceof LegacyOptionalFieldsScreeningResult) {
                $console->error('Ответ скрининга не содержит типизированного результата.');

                return Command::FAILURE;
            }
            $screeningFinish = $finalizer->finish($screeningLease, new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: 0,
                    result: $screeningData,
                    physicalCallId: new ProcessUuid($screeningOutcome['operation']->physicalCallId),
                    receipt: $screeningOutcome['receipt'],
                ),
                new MissingParts([$stage === 'screening' ? 'cli_screening_only' : 'discovery']),
            ));
            $openLease = null;
            if (! $this->work->assertFinalizerApplied($console, $screeningFinish, WorkState::Ready, 'screening')) {
                return Command::FAILURE;
            }

            if ($stage === 'screening') {
                return $this->report->emitLiveSuccess($console, $sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath);
            }

            if ((new ScreeningPolicy)->decide($screeningData, $run->recipe->screening)->disposition !== ScreeningDisposition::Extract) {
                $console->error('Скрининг отклонил документ для извлечения.');

                return Command::FAILURE;
            }

            $discoveryLease = $this->work->admitAndClaimCliWork($console, $screeningWorkId, StageCode::Screening, $run, 'discovery', $connection->pricing->upperBound);
            if ($discoveryLease === null) {
                return Command::FAILURE;
            }
            $openLease = $discoveryLease;
            $discoveryOutcome = $this->calls->executeLiveCall(
                $console,
                $session,
                lease: $discoveryLease,
                purpose: TaskPurpose::Discovery,
                range: $wholeRange,
                promptText: $anchoredText,
                inputHash: $run->discoveryInputHash($wholeRange),
                totalCost: $totalCost,
                usageTotals: $usageTotals,
            );
            if ($discoveryOutcome === null) {
                return Command::FAILURE;
            }
            $totalCost = bcadd($totalCost, $discoveryOutcome['settled_cost'], 8);
            $discoveryData = $discoveryOutcome['validation']?->data;
            if (! $discoveryData instanceof PageDiscoveryOutput) {
                $console->error('Ответ discovery не содержит карты страниц.');

                return Command::FAILURE;
            }
            $assignments = [];
            foreach ($discoveryData->pages as $page) {
                $assignments[$page->page_index] = $page->estimate_ordinal;
            }
            ksort($assignments, SORT_NUMERIC);
            $discoveryCheckpoint = new DiscoveryCheckpoint([], $assignments);
            $discoveryFinish = $finalizer->finish($discoveryLease, new StagePartial(
                new ScreeningProgress(
                    reaskOrdinal: 0,
                    result: $screeningData,
                    physicalCallId: new ProcessUuid($discoveryOutcome['operation']->physicalCallId),
                    receipt: $discoveryOutcome['receipt'],
                    discovery: $discoveryCheckpoint,
                    consumedRange: $wholeRange,
                ),
                new MissingParts([$stage === 'discovery' ? 'cli_discovery_only' : 'extraction']),
            ));
            $openLease = null;
            if (! $this->work->assertFinalizerApplied($console, $discoveryFinish, WorkState::Ready, 'discovery')) {
                return Command::FAILURE;
            }

            if ($stage === 'discovery') {
                return $this->report->emitLiveSuccess($console, $sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath);
            }

            $plansRepo = app(AnalysisPlanRepository::class);
            $chunksRepo = app(ChunkRepository::class);
            $capacity = app(StorageCapacityRepository::class);
            $blobs = app(BlobStore::class);
            $artifacts = app(ArtifactRepository::class);
            $representation = app(AnalysisRepresentation::class);
            $coverageJson = $coverageSpec->json();

            $planEntries = $this->work->storeWindows($plansRepo, $run, $discoveryCheckpoint, $works, $trackedWorkIds);
            $stitcher = app(ChunkStitcher::class);
            $screeningMetadata = ! $screeningData instanceof LegacyScreeningResult && $screeningData->estimate_subtype !== null
                ? ['estimate_subtype' => $screeningData->estimate_subtype->value]
                : [];
            foreach ($planEntries as ['plan' => $windowPlan, 'work_ids' => $workIds]) {
                foreach ($windowPlan->windows as $window) {
                    $windowWorkId = $workIds[$window->id->value];
                    $windowLease = $this->work->admitAndClaimCliWork($console, $windowWorkId, StageCode::Extraction, $run, 'extraction', $connection->pricing->upperBound);
                    if ($windowLease === null) {
                        return Command::FAILURE;
                    }
                    $openLease = $windowLease;
                    $windowRange = $window->range;
                    if (! $windowRange instanceof PageRange) {
                        $console->error('Ожидалось постраничное окно извлечения.');

                        return Command::FAILURE;
                    }
                    $windowText = $this->buildWindowPromptText($representation, $rawText, $coverageJson, $windowRange);
                    $windowOutcome = $this->calls->executeLiveCall(
                        $console,
                        $session,
                        lease: $windowLease,
                        purpose: TaskPurpose::Rows,
                        range: $windowRange,
                        promptText: $windowText,
                        inputHash: $window->subrangeInputHash($windowRange),
                        totalCost: $totalCost,
                        usageTotals: $usageTotals,
                        window: $window,
                    );
                    if ($windowOutcome === null) {
                        return Command::FAILURE;
                    }
                    $totalCost = bcadd($totalCost, $windowOutcome['settled_cost'], 8);
                    $primaryExtractCost = bcadd($primaryExtractCost, $windowOutcome['settled_cost'], 8);
                    $extractedRanges[] = $windowRange;
                    $validation = $windowOutcome['validation'];
                    $validationData = $validation?->data;
                    if (! $validationData instanceof ExtractionOutput
                        && ! $validationData instanceof ExtractionOutputV2
                        && ! $validationData instanceof PageExtractionOutput
                        && ! $validationData instanceof PageExtractionOutputV2) {
                        $console->error('Ответ окна не содержит структурированных данных.');

                        return Command::FAILURE;
                    }
                    $canonicalBytes = CanonicalJson::encode($validationData->toArray());
                    $artifact = $this->storage->storeCliBlob($canonicalBytes, $domains['durable'], $domains['temporary'], $capacity, $blobs);
                    $blobRef = app(ProcessTransaction::class)->run(function () use ($capacity, $artifacts, $domains, $artifact): ArtifactRef {
                        $capacity->lockDomains([$domains['durable']]);
                        $stored = $artifacts->acquireLocked($artifact);

                        return new ArtifactRef($stored->disk, $stored->objectKey, $stored->hash);
                    });
                    $subrangeKey = $window->subrangeKey($windowRange)->hex;
                    $chunkId = ProcessUuid::derived('analysis-chunk:'.$run->id->value.':'.$window->windowKey.':'.$run->recipe->hash->hex.':'.$subrangeKey.':0');
                    $chunk = new ValidatedChunk(
                        $chunkId,
                        $window,
                        $windowRange,
                        0,
                        $blobRef,
                        new StructuredResult(StructuredDisposition::Accepted, $validationData),
                    );
                    $checkpoint = new ExtractionCheckpoint([], [new ChunkReference($chunkId, $chunk->outputHash)]);
                    $windowPartial = $finalizer->finish($windowLease, new StagePartial(
                        new ExtractionProgress(
                            checkpoint: $checkpoint,
                            chunks: [$chunk],
                            physicalCallId: new ProcessUuid($windowOutcome['operation']->physicalCallId),
                            receipt: $windowOutcome['receipt'],
                            consumedRange: $windowRange,
                        ),
                        new MissingParts(['window_completion']),
                    ));
                    $openLease = null;
                    if (! $this->work->assertFinalizerApplied($console, $windowPartial, WorkState::Ready, 'window_chunk')) {
                        return Command::FAILURE;
                    }
                    $completionLease = $this->work->admitAndClaimCliWork($console, $windowWorkId, StageCode::Extraction, $run, 'extraction', '0.00000000');
                    if ($completionLease === null) {
                        return Command::FAILURE;
                    }
                    $openLease = $completionLease;
                    $windowComplete = $finalizer->finish($completionLease, new StageSucceeded(new ExtractionCompleted($checkpoint)));
                    $openLease = null;
                    if (! $this->work->assertFinalizerApplied($console, $windowComplete, WorkState::Succeeded, 'window_completion')) {
                        return Command::FAILURE;
                    }
                }

                $committedChunks = [];
                foreach ($windowPlan->windows as $window) {
                    foreach ($chunksRepo->forWindow($window) as $committedChunk) {
                        $committedChunks[] = $committedChunk;
                    }
                }

                try {
                    $stitched = $stitcher->stitch($windowPlan, $committedChunks);
                } catch (PublicationBlocked $blocked) {
                    $console->error("Целостность сметы #{$windowPlan->estimateOrdinal} не подтверждена ({$blocked->reason->value}).");

                    return Command::FAILURE;
                }

                $extractedEstimates[] = [
                    'ordinal' => $stitched->plan->estimateOrdinal,
                    'estimate_number' => $stitched->estimateNumber,
                    'passport' => $stitched->passport,
                    'rows' => array_map(static fn (AnchoredEstimateRow $row): array => $row->row->toArray(), $stitched->rows),
                    'totals' => array_map(static fn (FlatTotalNode $node): array => $node->toArray(), $stitched->totals),
                    'reconciled_boundaries' => $stitched->reconciledBoundaries,
                ];
            }

            $verificationSummary = $extractedEstimates !== []
                ? $this->verification->verifyExtractedChunks(
                    chunks: $extractedEstimates,
                    passportMetadata: $screeningMetadata,
                    manifest: $manifest,
                    windowRanges: $extractedRanges,
                    recipe: $recipe,
                    primaryCostUsd: $primaryExtractCost,
                    reaskCount: 0,
                    cumulativeReaskCostUsd: '0.00000000',
                    reaskEstimatedCostUsd: $connection->pricing->upperBound,
                )
                : null;

            if ($verificationSummary !== null
                && is_array($verificationSummary['reask_decision'] ?? null)
                && ($verificationSummary['reask_decision']['should_reask'] ?? false) === true) {
                /** @var list<array<string, mixed>> $repairTargets */
                $repairTargets = is_array($verificationSummary['reask_decision']['targets'] ?? null)
                    ? array_values(array_filter($verificationSummary['reask_decision']['targets'], 'is_array'))
                    : [];
                $verificationSummary['repair_target_range'] = $this->verification->resolveRepairRange($repairTargets, $extractedRanges)->fields();
                $terminalReason = bccomp(bcadd($totalCost, $connection->pricing->upperBound, 8), $capUsd, 8) > 0
                    ? 'live_cap_exceeded'
                    : 'cli_post_stitch_repair_deferred';
                $verificationSummary = $this->verification->finalizeTerminalCliSummary($verificationSummary, 0, '0.00000000', $terminalReason);
            }

            return $this->report->emitLiveSuccess($console, $sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath, $verificationSummary);
        } finally {
            $this->work->cleanupOutstandingCliWork($finalizer, $openLease, $trackedWorkIds);
        }
    }

    private function buildWindowPromptText(
        AnalysisRepresentation $representation,
        string $rawText,
        string $coverageJson,
        PageRange $range,
    ): string {
        $targetAnchored = $representation->anchored($rawText, $range, coverage: $coverageJson);
        if ($range->start <= 0) {
            return $targetAnchored;
        }
        $contextPage = $range->start - 1;
        $contextAnchored = $representation->anchored($rawText, new PageRange($contextPage, $contextPage + 1), coverage: $coverageJson);
        if ($contextAnchored === '') {
            return $targetAnchored;
        }

        return "[READ-ONLY CONTEXT PAGE {$contextPage} — ONLY for closing split boundary rows and inheriting section_header/work_type_name; DO NOT extract target rows from this page]\n"
            .$contextAnchored
            ."[TARGET WINDOW PAGES]\n"
            .$targetAnchored;
    }
}
