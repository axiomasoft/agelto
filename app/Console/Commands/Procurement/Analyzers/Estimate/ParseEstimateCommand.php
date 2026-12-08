<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate;

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Requests\StructuredResult;
use App\Dto\Llm\Requests\StructuredTask;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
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
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\CompletionResult;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\AuthHeaderScheme;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ReceiptOutcome;
use App\Enums\Llm\StructuredDisposition;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Llm\Request\FinancialReservationRepository;
use App\Repositories\Llm\Request\RequestRepository;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Repositories\Procurement\Process\Work\WorkFinalizationRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Llm\Execution\ProviderCodecs;
use App\Services\Llm\Execution\ProviderGenerationInput;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ReceiptStore;
use App\Services\Llm\Execution\SendClaimResult;
use App\Services\Llm\Execution\StructuredCallExecutor;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use App\Services\Llm\Schema\ProviderSchemaCompiler;
use App\Services\Llm\Validation\StructuredTaskValidator;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\CatalogProfileBuilder;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningPolicy;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Локальный CLI-инструмент разбора сметы (.pdf/.xlsx/.xls/.gsfx или код эталона).
 * По умолчанию работает в режиме --dry-run (ноль HTTP, ноль расходов).
 * Режим --live требует явного --cap= и активного provisioned-подключения, исполняясь строго через
 * RequestLedger + ReceiptStore + StructuredCallExecutor + AnalysisProviderSendGate.
 */
#[Description('Разобрать смету локально (--dry-run по умолчанию, --live через канонический леджер)')]
#[AsCommand(name: 'estimate:parse')]
#[Signature('estimate:parse
        {source : Path to .pdf/.xlsx/.xls/.gsfx file or fixture code}
        {--profile= : Explicit LLM profile from config/llm.php}
        {--dry-run : Compile wire & inspect plan without HTTP}
        {--live : Execute through canonical RequestLedger + AnalysisProviderSendGate}
        {--cap= : Explicit USD budget cap required for --live}
        {--stage=all : screening|discovery|all}
        {--gold= : Optional path to .gold.json for EvalMetrics diff}
        {--json : Machine-readable JSON output}')]
final class ParseEstimateCommand extends Command
{
    private const int DEFAULT_WINDOW_SPAN = 10;

    private const int DEFAULT_OVERLAP = 2;

    public function __construct(
        private readonly LocalEstimateSourcePreparer $sourcePreparer,
        private readonly AnalysisRecipeFactory $recipeFactory,
        private readonly StructuredCallExecutor $executor,
        private readonly CanonicalSchemaValidator $schemaValidator,
        private readonly ProviderSchemaCompiler $schemaCompiler,
        private readonly EvalMetrics $evalMetrics,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $live = (bool) $this->option('live');
        if ($live && $this->option('dry-run')) {
            $this->error('Выберите один режим разбора: --dry-run или --live.');

            return self::FAILURE;
        }

        $stage = $this->optionString('stage', 'all');
        if (! in_array($stage, ['screening', 'discovery', 'all'], true)) {
            $this->error("Недопустимый --stage={$stage} (ожидается screening|discovery|all).");

            return self::FAILURE;
        }

        $sourceArg = $this->argument('source');
        $resolved = $this->sourcePreparer->resolveSource($sourceArg);
        if ($resolved === null) {
            $this->error("Источник не найден или формат не поддерживается: {$sourceArg}");

            return self::FAILURE;
        }

        try {
            $prepared = $this->sourcePreparer->prepareDocument($resolved['path'], $resolved['format']);
        } catch (\Throwable $failure) {
            $this->error('Ошибка подготовки документа: '.$failure->getMessage());

            return self::FAILURE;
        }

        $manifest = $prepared['manifest'];
        $wholeRange = new PageRange(0, $manifest->pageCount);
        $coverage = new CoverageStrategy(
            windowSpan: min(self::DEFAULT_WINDOW_SPAN, max(1, $manifest->pageCount)),
            overlap: $manifest->pageCount > 2 ? min(self::DEFAULT_OVERLAP, $manifest->pageCount - 1) : 0,
        );
        $windows = $this->planWindows($wholeRange, $coverage, $manifest->anchors);

        if (! $live) {
            return $this->runDryRun(
                format: $resolved['format'],
                sourcePath: $resolved['path'],
                anchoredText: $prepared['anchored'],
                preparationHash: $prepared['hash'],
                manifest: $manifest,
                coverage: $coverage,
                windows: $windows,
                stage: $stage,
            );
        }

        return $this->runLive(
            format: $resolved['format'],
            sourcePath: $resolved['path'],
            rawText: $prepared['raw'],
            anchoredText: $prepared['anchored'],
            preparationHash: $prepared['hash'],
            manifest: $manifest,
            coverageSpec: $prepared['coverage'],
            coverage: $coverage,
            stage: $stage,
            defaultGoldPath: $resolved['gold_path'],
        );
    }

    /**
     * @param  list<PageRange>  $windows
     */
    private function runDryRun(
        string $format,
        string $sourcePath,
        string $anchoredText,
        ContentHash $preparationHash,
        PageSourceManifest $manifest,
        CoverageStrategy $coverage,
        array $windows,
        string $stage,
    ): int {
        $profileOption = $this->optionNullableString('profile');

        try {
            $target = $this->resolveDryRunProfile($profileOption);
        } catch (\Throwable $failure) {
            $this->error('Не удалось разрешить LLM-профиль для --dry-run: '.$failure->getMessage());

            return self::FAILURE;
        }

        $recipe = $this->recipeFactory->make($preparationHash, $target['context'], $coverage);
        foreach ($recipe->tasks->tasks as $task) {
            $this->schemaValidator->assertSchema($task->schema);
        }

        $screeningSnapshot = $recipe->tasks->task(TaskPurpose::Screening);
        $providerSchema = $this->schemaCompiler->compile($screeningSnapshot->schema);
        $token = substr(hash('sha256', $recipe->hash->hex.':'.$preparationHash->hex), 0, 12);
        $document = (new UntrustedDocumentSanitizer)->wrap($anchoredText, $token);
        $user = $document."\n\n".CanonicalJson::encode(['semantic_reask_ordinal' => 0]);

        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $recipe->hash->hex,
                inputHash: $preparationHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: (string) Str::uuid(),
            ),
            context: $target['context'],
            pricing: $target['pricing'],
            consumerCorrelationId: 'cli-dry-run',
            generation: new ProviderGenerationInput(
                system: $screeningSnapshot->prompt,
                user: $user,
                schema: $providerSchema,
                purpose: TaskPurpose::Screening,
            ),
        );

        $wire = $this->executor->compileGeneration($plan, $target['origin']);
        $authHeader = $this->redactAuthScheme($wire->authScheme);
        $plannedCalls = match ($stage) {
            'screening' => 1,
            'discovery' => 2,
            default => 2 + count($windows),
        };
        $totalUpperBound = bcmul($target['pricing']->upperBound, (string) $plannedCalls, 8);

        $report = [
            'mode' => 'dry-run',
            'source' => $sourcePath,
            'format' => $format,
            'page_count' => $manifest->pageCount,
            'char_count' => strlen($anchoredText),
            'provider' => $target['context']->provider,
            'model' => $target['context']->model,
            'endpoint_url' => $wire->endpoint,
            'auth_header_scheme' => $authHeader,
            'stage' => $stage,
            'window_plan' => [
                'window_span' => $coverage->windowSpan,
                'overlap' => $coverage->overlap,
                'window_count' => count($windows),
                'ranges' => array_map(static fn (PageRange $r): array => $r->fields(), $windows),
            ],
            'budget_upper_bound' => [
                'currency' => $target['pricing']->currency,
                'per_call' => $target['pricing']->upperBound,
                'planned_calls' => $plannedCalls,
                'total_upper_bound' => $totalUpperBound,
            ],
            'wire_body_sha256' => $wire->bodyHash,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('estimate:parse [dry-run] — 0 HTTP, 0 USD');
        $this->table(
            ['Параметр', 'Значение'],
            [
                ['Формат', $format],
                ['Страниц', (string) $manifest->pageCount],
                ['Символов (anchored)', (string) strlen($anchoredText)],
                ['Провайдер', $target['context']->provider],
                ['Модель', $target['context']->model],
                ['Endpoint URL', $wire->endpoint],
                ['Auth Header', $authHeader],
                ['Окон (plan)', count($windows)." (span={$coverage->windowSpan}, overlap={$coverage->overlap})"],
                ['Бюджет upper bound (call)', $target['pricing']->upperBound.' '.$target['pricing']->currency],
                ['Бюджет upper bound (total)', $totalUpperBound.' '.$target['pricing']->currency." ({$plannedCalls} calls)"],
            ],
        );

        return self::SUCCESS;
    }

    private function runLive(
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
        $capRaw = $this->optionNullableString('cap');
        if ($capRaw === null || ! is_numeric($capRaw) || (float) $capRaw <= 0.0) {
            $this->error('Режим --live требует явного положительного --cap=<USD>.');

            return self::FAILURE;
        }
        /** @var numeric-string $capUsd */
        $capUsd = number_format((float) $capRaw, 8, '.', '');

        $profileOption = $this->optionNullableString('profile');

        try {
            $connection = $this->resolveActiveConnection($profileOption);
        } catch (\Throwable $failure) {
            $this->error('Нет активного provisioned-подключения: '.$failure->getMessage());

            return self::FAILURE;
        }

        $targetRow = app(SourceCatalogRepository::class)->targetForCall(
            platformId: null,
            providerKey: $connection->context->provider,
            capability: 'provider',
            origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
        );
        if ($targetRow === null) {
            $this->error('Не зарегистрирован target в prc_source_targets для выбранного провайдера/origin.');

            return self::FAILURE;
        }

        $finance = app(FinancialReservationRepository::class);
        try {
            $periodId = $connection->periodId !== ''
                ? $connection->periodId
                : $finance->currentPeriod($connection->context->account, $connection->pricing->currency);
        } catch (OperationDenied $denied) {
            $this->error('Бюджетный период недоступен: '.$denied->getMessage());

            return self::FAILURE;
        }

        if (bccomp($connection->pricing->upperBound, $capUsd, 8) > 0) {
            $this->error("Превышен --cap={$capUsd} USD до запуска ".TaskPurpose::Screening->value.'.');

            return self::FAILURE;
        }

        $recipe = $this->recipeFactory->make($preparationHash, $connection->context, $coverage);
        $targetId = new ProcessUuid($targetRow->string('id'));
        $receipts = app(ReceiptStore::class);
        $requests = app(RequestRepository::class);
        $validator = app(StructuredTaskValidator::class);

        $this->ensureCliProcessAuthority();
        $domains = $this->ensureCliStorageDomains();
        $run = $this->persistCliAnalysisRun(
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
        $screeningWorkId = new WorkId(new ProcessUuid((string) Str::uuid()));
        $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
        app(ProcessTransaction::class)->run(static fn () => $works->storeWork(new StoreWorkData(
            id: $screeningWorkId,
            input: $screeningInput,
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: new ProcessUuid((string) Str::uuid()),
            projectionMessageId: new ProcessUuid((string) Str::uuid()),
        )));

        /** @var list<WorkId> $trackedWorkIds */
        $trackedWorkIds = [$screeningWorkId];
        $openLease = null;

        try {
            /** @var numeric-string $totalCost */
            $totalCost = '0.00000000';
            $usageTotals = ['uncached_input' => 0, 'cached_input' => 0, 'output' => 0, 'thinking' => 0];
            $extractedEstimates = [];

            $wholeRange = new PageRange(0, $manifest->pageCount);
            $screeningLease = $this->admitAndClaimCliWork($screeningWorkId, StageCode::Screening, $run, 'screening', $connection->pricing->upperBound);
            if ($screeningLease === null) {
                return self::FAILURE;
            }
            $openLease = $screeningLease;
            $screeningContext = app(ExecutionContextFactory::class)->open($screeningLease);
            $screeningText = (new ScreeningPreviewBuilder(app(AnalysisRepresentation::class)))->buildForRun($run, $screeningContext);
            $screeningOutcome = $this->executeLiveCall(
                lease: $screeningLease,
                run: $run,
                connection: $connection,
                targetId: $targetId,
                periodId: $periodId,
                purpose: TaskPurpose::Screening,
                range: $wholeRange,
                manifest: $manifest,
                promptText: $screeningText,
                inputHash: $run->screeningInputHash(),
                validator: $validator,
                coordinator: $coordinator,
                requests: $requests,
                receipts: $receipts,
                totalCost: $totalCost,
                capUsd: $capUsd,
                usageTotals: $usageTotals,
            );
            if ($screeningOutcome === null) {
                return self::FAILURE;
            }
            $totalCost = bcadd($totalCost, $screeningOutcome['settled_cost'], 8);
            $screeningData = $screeningOutcome['validation']?->data;
            if (! $screeningData instanceof ScreeningOutputV2
                && ! $screeningData instanceof ScreeningResult
                && ! $screeningData instanceof LegacyScreeningResult
                && ! $screeningData instanceof LegacyOptionalFieldsScreeningResult) {
                $this->error('Ответ скрининга не содержит типизированного результата.');

                return self::FAILURE;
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
            if (! $this->assertFinalizerApplied($screeningFinish, WorkState::Ready, 'screening')) {
                return self::FAILURE;
            }

            if ($stage === 'screening') {
                return $this->emitLiveSuccess($sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath);
            }

            if ((new ScreeningPolicy)->decide($screeningData, $run->recipe->screening)->disposition !== ScreeningDisposition::Extract) {
                $this->error('Скрининг отклонил документ для извлечения.');

                return self::FAILURE;
            }

            $discoveryLease = $this->admitAndClaimCliWork($screeningWorkId, StageCode::Screening, $run, 'discovery', $connection->pricing->upperBound);
            if ($discoveryLease === null) {
                return self::FAILURE;
            }
            $openLease = $discoveryLease;
            $discoveryOutcome = $this->executeLiveCall(
                lease: $discoveryLease,
                run: $run,
                connection: $connection,
                targetId: $targetId,
                periodId: $periodId,
                purpose: TaskPurpose::Discovery,
                range: $wholeRange,
                manifest: $manifest,
                promptText: $anchoredText,
                inputHash: $run->discoveryInputHash($wholeRange),
                validator: $validator,
                coordinator: $coordinator,
                requests: $requests,
                receipts: $receipts,
                totalCost: $totalCost,
                capUsd: $capUsd,
                usageTotals: $usageTotals,
            );
            if ($discoveryOutcome === null) {
                return self::FAILURE;
            }
            $totalCost = bcadd($totalCost, $discoveryOutcome['settled_cost'], 8);
            $discoveryData = $discoveryOutcome['validation']?->data;
            if (! $discoveryData instanceof PageDiscoveryOutput) {
                $this->error('Ответ discovery не содержит карты страниц.');

                return self::FAILURE;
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
            if (! $this->assertFinalizerApplied($discoveryFinish, WorkState::Ready, 'discovery')) {
                return self::FAILURE;
            }

            if ($stage === 'discovery') {
                return $this->emitLiveSuccess($sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath);
            }

            $plansRepo = app(AnalysisPlanRepository::class);
            $chunksRepo = app(ChunkRepository::class);
            $capacity = app(StorageCapacityRepository::class);
            $blobs = app(BlobStore::class);
            $artifacts = app(ArtifactRepository::class);
            $representation = app(AnalysisRepresentation::class);
            $coverageJson = $coverageSpec->json();

            /** @var list<array{plan: AnalysisWindowPlan, work_ids: array<string, WorkId>}> $planEntries */
            $planEntries = app(ProcessTransaction::class)->run(function () use ($plansRepo, $run, $discoveryCheckpoint, $works, &$trackedWorkIds): array {
                $plansRepo->sealDiscoveryLocked($run, $discoveryCheckpoint);
                $sealed = $plansRepo->plans($run);
                $entries = [];
                foreach ($sealed as $windowPlan) {
                    $workIds = [];
                    foreach ($windowPlan->windows as $window) {
                        $workId = new WorkId(new ProcessUuid((string) Str::uuid()));
                        $works->storeWork(new StoreWorkData(
                            id: $workId,
                            input: new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash),
                            inputRevision: $run->expectedDocumentHeadGeneration,
                            intentId: null,
                            cohortKey: 'manual',
                            platformId: null,
                            originRunId: null,
                            priority: 100,
                            eventId: new ProcessUuid((string) Str::uuid()),
                            projectionMessageId: new ProcessUuid((string) Str::uuid()),
                        ));
                        $workIds[$window->id->value] = $workId;
                        $trackedWorkIds[] = $workId;
                    }
                    $entries[] = ['plan' => $windowPlan, 'work_ids' => $workIds];
                }

                return $entries;
            });

            $stitcher = app(ChunkStitcher::class);
            foreach ($planEntries as ['plan' => $windowPlan, 'work_ids' => $workIds]) {
                foreach ($windowPlan->windows as $window) {
                    $windowWorkId = $workIds[$window->id->value];
                    $windowLease = $this->admitAndClaimCliWork($windowWorkId, StageCode::Extraction, $run, 'extraction', $connection->pricing->upperBound);
                    if ($windowLease === null) {
                        return self::FAILURE;
                    }
                    $openLease = $windowLease;
                    $windowRange = $window->range;
                    if (! $windowRange instanceof PageRange) {
                        $this->error('Ожидалось постраничное окно извлечения.');

                        return self::FAILURE;
                    }
                    $windowText = $this->buildWindowPromptText($representation, $rawText, $coverageJson, $windowRange);
                    $windowOutcome = $this->executeLiveCall(
                        lease: $windowLease,
                        run: $run,
                        connection: $connection,
                        targetId: $targetId,
                        periodId: $periodId,
                        purpose: TaskPurpose::Rows,
                        range: $windowRange,
                        manifest: $manifest,
                        promptText: $windowText,
                        inputHash: $window->subrangeInputHash($windowRange),
                        validator: $validator,
                        coordinator: $coordinator,
                        requests: $requests,
                        receipts: $receipts,
                        totalCost: $totalCost,
                        capUsd: $capUsd,
                        usageTotals: $usageTotals,
                        window: $window,
                    );
                    if ($windowOutcome === null) {
                        return self::FAILURE;
                    }
                    $totalCost = bcadd($totalCost, $windowOutcome['settled_cost'], 8);
                    $validation = $windowOutcome['validation'];
                    $validationData = $validation?->data;
                    if (! $validationData instanceof ExtractionOutput
                        && ! $validationData instanceof ExtractionOutputV2
                        && ! $validationData instanceof PageExtractionOutput
                        && ! $validationData instanceof PageExtractionOutputV2) {
                        $this->error('Ответ окна не содержит структурированных данных.');

                        return self::FAILURE;
                    }
                    $canonicalBytes = CanonicalJson::encode($validationData->toArray());
                    $artifact = $this->storeCliBlob($canonicalBytes, $domains['durable'], $domains['temporary'], $capacity, $blobs);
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
                            chunk: $chunk,
                            physicalCallId: new ProcessUuid($windowOutcome['operation']->physicalCallId),
                            receipt: $windowOutcome['receipt'],
                            consumedRange: $windowRange,
                        ),
                        new MissingParts(['window_completion']),
                    ));
                    $openLease = null;
                    if (! $this->assertFinalizerApplied($windowPartial, WorkState::Ready, 'window_chunk')) {
                        return self::FAILURE;
                    }
                    $completionLease = $this->admitAndClaimCliWork($windowWorkId, StageCode::Extraction, $run, 'extraction', '0.00000000');
                    if ($completionLease === null) {
                        return self::FAILURE;
                    }
                    $openLease = $completionLease;
                    $windowComplete = $finalizer->finish($completionLease, new StageSucceeded(new ExtractionCompleted($checkpoint)));
                    $openLease = null;
                    if (! $this->assertFinalizerApplied($windowComplete, WorkState::Succeeded, 'window_completion')) {
                        return self::FAILURE;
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
                    $this->error("Целостность сметы #{$windowPlan->estimateOrdinal} не подтверждена ({$blocked->reason->value}).");

                    return self::FAILURE;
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

            return $this->emitLiveSuccess($sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath);
        } finally {
            $this->cleanupOutstandingCliWork($finalizer, $openLease, $trackedWorkIds);
        }
    }

    /**
     * @param  array{uncached_input: int, cached_input: int, output: int, thinking: int}  $usageTotals
     * @param  list<array<string, mixed>>  $extractedEstimates
     */
    private function emitLiveSuccess(
        string $sourcePath,
        string $format,
        AnalysisProviderConnection $connection,
        array $usageTotals,
        string $totalCost,
        array $extractedEstimates,
        ?string $defaultGoldPath,
    ): int {
        $goldPath = $this->optionNullableString('gold') ?? $defaultGoldPath;
        $evalDiff = null;
        if ($goldPath !== null && is_file($goldPath)) {
            $goldRaw = json_decode((string) file_get_contents($goldPath), true);
            /** @var list<array<string, mixed>> $goldEstimates */
            $goldEstimates = is_array($goldRaw) && is_array($goldRaw['estimates'] ?? null) ? array_values(array_filter($goldRaw['estimates'], 'is_array')) : [];
            $evalDiff = $this->evalMetrics->compare($goldEstimates, $extractedEstimates);
        }

        $resultPayload = [
            'mode' => 'live',
            'source' => $sourcePath,
            'format' => $format,
            'provider' => $connection->context->provider,
            'model' => $connection->context->model,
            'usage' => $usageTotals,
            'settled_cost_usd' => $totalCost,
            'estimates' => $extractedEstimates,
            'eval_diff' => $evalDiff,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($resultPayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("estimate:parse [live] — settled {$totalCost} USD");
        $this->line('Tokens: uncached='.$usageTotals['uncached_input'].', cached='.$usageTotals['cached_input'].', output='.$usageTotals['output'].', thinking='.$usageTotals['thinking']);
        $this->line('Extracted estimates: '.count($extractedEstimates));
        if ($evalDiff !== null) {
            $this->line('EvalMetrics F1: '.$evalDiff['overall']['f1'].' (row_coverage='.$evalDiff['row_coverage'].')');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{uncached_input: int, cached_input: int, output: int, thinking: int}  $usageTotals
     * @param  numeric-string  $totalCost
     * @param  numeric-string  $capUsd
     * @return array{operation: AuthorizedProviderOperation, receipt: VerifiedReceipt, decoded: GenerationResponse, validation: ?StructuredResult<Data>, settled_cost: numeric-string}|null
     */
    private function executeLiveCall(
        ExecutionLease $lease,
        AnalysisRunSnapshot $run,
        AnalysisProviderConnection $connection,
        ProcessUuid $targetId,
        string $periodId,
        TaskPurpose $purpose,
        PageRange $range,
        PageSourceManifest $manifest,
        string $promptText,
        ContentHash $inputHash,
        StructuredTaskValidator $validator,
        AnalysisCallCoordinator $coordinator,
        RequestRepository $requests,
        ReceiptStore $receipts,
        string $totalCost,
        string $capUsd,
        array &$usageTotals,
        ?AnalysisWindowSnapshot $window = null,
    ): ?array {
        if (bccomp(bcadd($totalCost, $connection->pricing->upperBound, 8), $capUsd, 8) > 0) {
            $this->error("Превышен --cap={$capUsd} USD до запуска {$purpose->value}.");

            return null;
        }

        $snapshot = $run->recipe->tasks->task($purpose);
        $token = substr(hash('sha256', $run->recipe->hash->hex.':'.$run->representationHash->hex), 0, 12);
        $meta = $window !== null
            ? ['estimate_ordinal' => $window->estimateOrdinal, 'range' => $range->fields(), 'semantic_reask_ordinal' => 0]
            : ['range' => $range->fields(), 'semantic_reask_ordinal' => 0];
        $user = (new UntrustedDocumentSanitizer)->wrap($promptText, $token)."\n\n".CanonicalJson::encode($meta);

        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $run->id->value,
            ),
            context: $connection->context,
            pricing: $connection->pricing,
            consumerCorrelationId: $lease->workId->value->value,
            generation: new ProviderGenerationInput(
                system: $snapshot->prompt,
                user: $user,
                schema: $this->schemaCompiler->compile($snapshot->schema),
                purpose: $purpose,
            ),
            documentVersionId: $run->documentVersionId,
        );

        $wire = $this->executor->compileGeneration($plan, $connection->origin);
        $operation = $coordinator->authorize(
            lease: $lease,
            runId: $run->id,
            plan: $plan,
            periodId: $periodId,
            wire: $wire,
        );

        $gate = app()->make(AnalysisProviderSendGate::class, [
            'context' => app(ExecutionContextFactory::class)->open($lease),
            'runId' => $run->id,
            'target' => $targetId,
            'profile' => $connection->profile,
            'urlPolicy' => $connection->urlPolicy,
            'apiKey' => $connection->credential(),
        ]);

        $outcome = $this->executor->execute($operation, $wire, $gate);
        if ($outcome instanceof SendClaimResult) {
            $this->error('Запрос отклонён SendGate: '.$outcome->denial?->value);

            return null;
        }

        $call = $requests->get($operation->physicalCallId);
        $receipt = $receipts->inspect($call);
        if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            $this->error("Провайдер вернул неуспешный receipt ({$call->outcome}).");

            return null;
        }

        $usage = $receipt->assessment->usage;
        if ($usage !== null) {
            $usageTotals['uncached_input'] += $usage->uncachedInput;
            $usageTotals['cached_input'] += $usage->cachedInput;
            $usageTotals['output'] += $usage->output;
            $usageTotals['thinking'] += $usage->thinking;
        }
        $settled = DB::table('llm_budget_reservations')->where('id', $operation->reservationId)->value('settled_amount');
        /** @var numeric-string $settledCost */
        $settledCost = is_string($settled) && is_numeric($settled) ? number_format((float) $settled, 8, '.', '') : '0.00000000';

        $decoded = $this->executor->decodeGeneration($receipt);
        $validation = $this->validateLiveOutput($validator, $purpose, $run->recipe, $range, $manifest, $decoded, $window);
        if ($validation !== null && $validation->disposition !== StructuredDisposition::Accepted) {
            $this->error("Ответ модели не прошёл валидацию ({$purpose->value}: {$validation->disposition->value}): ".implode(', ', $validation->errors));

            return null;
        }

        return [
            'operation' => $operation,
            'receipt' => $receipt,
            'decoded' => $decoded,
            'validation' => $validation,
            'settled_cost' => $settledCost,
        ];
    }

    /** @return ?StructuredResult<Data> */
    private function validateLiveOutput(
        StructuredTaskValidator $validator,
        TaskPurpose $purpose,
        AnalysisRecipe $recipe,
        PageRange $range,
        PageSourceManifest $manifest,
        GenerationResponse $decoded,
        ?AnalysisWindowSnapshot $window = null,
    ): ?StructuredResult {
        $snapshot = $recipe->tasks->task($purpose);

        if ($purpose === TaskPurpose::Screening) {
            $screeningTask = app(ScreeningContract::class)->taskForSnapshot($snapshot);

            return $screeningTask === null ? null : $validator->validate(
                $screeningTask,
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }
        if ($purpose === TaskPurpose::Discovery) {
            return $validator->validate(
                new StructuredTask(
                    PageDiscoveryOutput::class,
                    $snapshot->prompt,
                    TaskPurpose::Discovery,
                    new DiscoverySemanticValidator($range),
                ),
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }
        if ($purpose === TaskPurpose::Rows) {
            if ($window === null) {
                throw new \LogicException('Rows validation requires a persisted window snapshot.');
            }

            return $validator->validate(
                WindowExtractionTask::for($window, $range),
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }

        return null;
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

    private function ensureCliProcessAuthority(): void
    {
        $registry = app(StageRegistry::class);
        if ($registry->handlerVersion(StageCode::Screening) !== AnalysisRuntime::VERSION
            || $registry->handlerVersion(StageCode::Extraction) !== AnalysisRuntime::VERSION
            || $registry->handlerVersion(StageCode::Publication) !== AnalysisRuntime::VERSION) {
            $fresh = new StageRegistry;
            app()->instance(StageRegistry::class, $fresh);
            app(AnalysisRuntime::class)->register($fresh);
            foreach ([
                WorkFeeder::class,
                WorkStoreRepository::class,
                WorkFinalizationRepository::class,
                AuthorityRepository::class,
                AdmissionRepository::class,
                WorkFinalizer::class,
                AnalysisCallCoordinator::class,
            ] as $singleton) {
                app()->forgetInstance($singleton);
            }
        }
        $authority = app(ProcessAuthoritySync::class);
        $authority->ensureBaseline();
        foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stageCode) {
            $authority->registerHandler($stageCode, AnalysisRuntime::VERSION);
        }
    }

    /**
     * @return array{durable: ProcessUuid, temporary: ProcessUuid}
     */
    private function ensureCliStorageDomains(): array
    {
        $capacity = app(StorageCapacityRepository::class);
        $policies = config('documents.storage');
        $ids = [];
        foreach (['durable' => 'documents.originals', 'temporary' => 'documents.temporary'] as $role => $key) {
            $existing = LedgerRow::one('SELECT id FROM prc_storage_domains WHERE domain_key = ?', [$key]);
            if ($existing !== null) {
                $ids[$role] = new ProcessUuid($existing->string('id'));

                continue;
            }
            $limits = is_array($policies) ? ($policies[$key] ?? null) : null;
            $capacityBytes = is_array($limits) && is_int($limits['capacity_bytes'] ?? null) ? $limits['capacity_bytes'] : 64_000_000;
            $watermarkBytes = is_array($limits) && is_int($limits['high_watermark_bytes'] ?? null) ? $limits['high_watermark_bytes'] : 64_000_000;
            $id = ProcessUuid::derived('storage-domain:'.$key);
            $capacity->ensureDomain($id, $key, $capacityBytes, $watermarkBytes);
            $ids[$role] = $id;
        }

        return ['durable' => $ids['durable'], 'temporary' => $ids['temporary']];
    }

    /**
     * @param  array{durable: ProcessUuid, temporary: ProcessUuid}  $domains
     * @param  numeric-string  $capUsd
     */
    private function persistCliAnalysisRun(
        string $format,
        string $sourcePath,
        string $rawText,
        PageSourceManifest $manifest,
        RepresentationCoverage $coverageSpec,
        AnalysisRecipe $recipe,
        array $domains,
        string $authorizedStage,
        string $capUsd,
    ): AnalysisRunSnapshot {
        $capacity = app(StorageCapacityRepository::class);
        $blobs = app(BlobStore::class);
        $versions = app(DocumentVersionRepository::class);
        $representations = app(DocumentRepresentationRepository::class);
        $analyses = app(AnalysisRepository::class);

        $rawFileBytes = @file_get_contents($sourcePath);
        if (! is_string($rawFileBytes) || $rawFileBytes === '') {
            $rawFileBytes = $rawText;
        }
        $sourceUpload = $this->storeCliBlob($rawFileBytes, $domains['durable'], $domains['temporary'], $capacity, $blobs);
        $repUpload = $this->storeCliBlob($rawText, $domains['durable'], $domains['temporary'], $capacity, $blobs);

        $mime = match ($format) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'gsfx' => 'application/zip',
            default => 'application/octet-stream',
        };
        $filename = basename($sourcePath);

        return app(ProcessTransaction::class)->run(function () use (
            $domains,
            $sourceUpload,
            $repUpload,
            $mime,
            $filename,
            $coverageSpec,
            $recipe,
            $manifest,
            $capacity,
            $versions,
            $representations,
            $analyses,
            $authorizedStage,
            $capUsd,
        ): AnalysisRunSnapshot {
            $platform = Platform::withoutGlobalScopes()->firstOrCreate(
                ['code' => 'cli_eval'],
                [
                    'uuid' => (string) Str::uuid(),
                    'name' => 'CLI Evaluation',
                    'base_url' => 'https://localhost',
                    'is_active' => false,
                    'is_public' => false,
                ],
            );
            $document = Document::query()->create([
                'uuid' => (string) Str::uuid(),
                'procurement_id' => null,
                'platform_id' => $platform->id,
                'title' => $filename,
                'status' => DocumentStatus::Discovered,
            ]);
            DB::select('SELECT id FROM prc_documents WHERE id = ? FOR UPDATE', [$document->id]);
            $capacity->lockDomains([$domains['durable']]);
            $revision = $versions->observeLocked(
                new DocumentHead($document->id, 1, null),
                $sourceUpload,
                new SourceDocumentMetadata($filename, $mime),
            );
            $repId = $representations->storeLocked(
                $revision->head,
                $repUpload,
                $recipe->preparationHash,
                RepresentationKind::Text,
                'complete',
                'cli-parse-estimate/1',
                'text/plain',
                $coverageSpec,
                pageCount: $manifest->pageCount,
            );
            DB::select('SELECT id FROM prc_document_versions WHERE id = ? FOR UPDATE', [$revision->id]);
            $run = new AnalysisRunSnapshot(
                id: new ProcessUuid((string) Str::uuid()),
                documentVersionId: $revision->id,
                representationId: $repId,
                representationHash: $repUpload->hash,
                recipe: $recipe,
                generation: 1,
                expectedDocumentHeadGeneration: $revision->head->generation,
                expectedAnalysisGeneration: 2,
                requestedReason: "cli:estimate:parse --live stage={$authorizedStage} cap={$capUsd}",
                source: $manifest,
            );
            $analyses->storeRunLocked($run);
            $now = now();
            DB::table('prc_settings')->updateOrInsert(
                ['group' => 'cli_live_authorization', 'name' => $run->id->value],
                [
                    'locked' => true,
                    'payload' => CanonicalJson::encode([
                        'stage' => $authorizedStage,
                        'cap_usd' => $capUsd,
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );

            return $run;
        });
    }

    private function storeCliBlob(
        string $bytes,
        ProcessUuid $durableDomainId,
        ProcessUuid $temporaryDomainId,
        StorageCapacityRepository $capacity,
        BlobStore $blobs,
    ): VerifiedArtifact {
        $byteLen = max(1, strlen($bytes));
        $reservation = new StorageReservationRequest(
            new ProcessUuid((string) Str::uuid()),
            $durableDomainId,
            new ProcessUuid((string) Str::uuid()),
            1,
            $byteLen,
            StoragePhase::Download,
            'local',
        );
        $temporary = new StorageReservationRequest(
            new ProcessUuid((string) Str::uuid()),
            $temporaryDomainId,
            new ProcessUuid((string) Str::uuid()),
            1,
            $byteLen,
            StoragePhase::Download,
            'local',
        );
        app(ProcessTransaction::class)->run(function () use ($capacity, $reservation, $temporary): void {
            $capacity->lockDomains([$reservation->domainId, $temporary->domainId]);
            if (! $capacity->reserveLocked($reservation) || ! $capacity->reserveLocked($temporary)) {
                throw new \RuntimeException('Storage capacity exhausted for CLI live run.');
            }
        });
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open memory stream for CLI live run.');
        }
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new \RuntimeException('Unable to write memory stream for CLI live run.');
            }

            return $blobs->put($reservation, $stream, $temporary);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  numeric-string  $expectedUpperBound
     */
    private function admitAndClaimCliWork(
        WorkId $workId,
        StageCode $stage,
        AnalysisRunSnapshot $run,
        string $stepPurpose,
        string $expectedUpperBound,
    ): ?ExecutionLease {
        $authPayload = DB::table('prc_settings')
            ->where('group', 'cli_live_authorization')
            ->where('name', $run->id->value)
            ->value('payload');
        if (! is_string($authPayload) || $authPayload === '') {
            $this->error('Отсутствует запись авторизации --stage/--cap для CLI-разбора.');

            return null;
        }
        $auth = CanonicalJson::decodeAssocObject($authPayload);
        $authorizedStage = is_string($auth['stage'] ?? null) ? $auth['stage'] : '';
        $capUsd = is_string($auth['cap_usd'] ?? null) && is_numeric($auth['cap_usd'])
            ? number_format((float) $auth['cap_usd'], 8, '.', '')
            : null;
        if ($capUsd === null || ! in_array($authorizedStage, ['screening', 'discovery', 'all'], true)) {
            $this->error('Повреждена запись авторизации --stage/--cap для CLI-разбора.');

            return null;
        }
        $allowedSteps = match ($authorizedStage) {
            'screening' => ['screening'],
            'discovery' => ['screening', 'discovery'],
            'all' => ['screening', 'discovery', 'extraction'],
        };
        if (! in_array($stepPurpose, $allowedSteps, true)) {
            $this->error("Этап {$stepPurpose} запрещён авторизованным --stage={$authorizedStage}.");

            return null;
        }

        $committedRow = LedgerRow::one(
            "SELECT COALESCE(SUM(CASE WHEN b.state = 'settled' THEN COALESCE(b.settled_amount, 0)
                                       WHEN b.state = 'reserved' THEN b.upper_bound ELSE 0 END), 0) AS committed
             FROM prc_analysis_llm_requests r
             JOIN llm_provider_calls c ON c.physical_call_id = r.physical_call_id
             JOIN llm_budget_reservations b ON b.id = c.reservation_id
             WHERE r.analysis_run_id = ?",
            [$run->id->value],
        );
        $rawCommitted = $committedRow?->nullableString('committed') ?? '0';
        /** @var numeric-string $committedUsd */
        $committedUsd = is_numeric($rawCommitted) ? number_format((float) $rawCommitted, 8, '.', '') : '0.00000000';
        if (bccomp(bcadd($committedUsd, $expectedUpperBound, 8), $capUsd, 8) > 0) {
            $this->error("Превышен --cap={$capUsd} USD на допуске этапа {$stepPurpose}.");

            return null;
        }

        $feeder = app(WorkFeeder::class);
        $policy = app(ProcessPolicy::class);
        $works = app(WorkStoreRepository::class);
        $feeder->admitTargeted($policy->parentLane($stage), [$workId]);
        $row = LedgerRow::one('SELECT dispatch_generation FROM prc_process_work WHERE id = ?', [$workId->value->value])
            ?? throw new \RuntimeException('Persisted CLI work item is missing.');
        $claim = $works->claim($workId, new DeliveryGeneration($row->int('dispatch_generation')));

        return $claim->lease ?? throw new \RuntimeException('Unable to claim CLI work item: '.$claim->status->value);
    }

    private function assertFinalizerApplied(CompletionResult $result, WorkState $expectedState, string $step): bool
    {
        if ($result->status === CompletionStatus::Applied && $result->state === $expectedState) {
            return true;
        }

        $actualState = $result->state !== null ? $result->state->value : 'null';
        $this->error("Финализация CLI-этапа {$step} не применена (status={$result->status->value}, state={$actualState}).");

        return false;
    }

    /**
     * @param  list<WorkId>  $workIds
     */
    private function cleanupOutstandingCliWork(WorkFinalizer $finalizer, ?ExecutionLease $openLease, array $workIds): void
    {
        if ($openLease !== null) {
            try {
                $finalizer->finish($openLease, new StageBlocked(BlockedReason::PolicyReview));
            } catch (\Throwable) {
                // Continue cancelling any remaining non-terminal works below.
            }
        }

        $cancel = app(CancelWork::class);
        foreach ($workIds as $workId) {
            try {
                $row = LedgerRow::one('SELECT state FROM prc_process_work WHERE id = ?', [$workId->value->value]);
                if ($row === null) {
                    continue;
                }
                if (in_array($row->string('state'), ['succeeded', 'failed_item', 'cancelled', 'superseded'], true)) {
                    continue;
                }
                $cancel->execute($workId, 'cli_live_exit_cleanup');
            } catch (\Throwable) {
                // Best-effort cleanup on CLI exit.
            }
        }
    }

    /**
     * @return array{context: PinnedLlmContext, pricing: PricingSnapshot, origin: string}
     */
    private function resolveDryRunProfile(?string $profileName): array
    {
        $connections = app(AnalysisProviderConnections::class);
        if ($profileName === null) {
            try {
                $preferred = $connections->preferred();

                return ['context' => $preferred->context, 'pricing' => $preferred->pricing, 'origin' => $preferred->origin];
            } catch (OperationDenied) {
                // Fall back to config('llm.analysis_profile') or unified DB catalog below.
            }
        }

        $configConnections = app(AnalysisConfiguration::class)->connections;
        $selectedName = $profileName ?? (is_string(config('llm.analysis_profile')) && config('llm.analysis_profile') !== '' ? config('llm.analysis_profile') : 'openai');
        if (isset($configConnections[$selectedName])) {
            $conn = $configConnections[$selectedName];

            return ['context' => $conn->context, 'pricing' => $conn->pricing, 'origin' => $conn->origin];
        }

        $resolved = CatalogProfileBuilder::resolve($selectedName, ProviderCodecs::default(), 'catalog-dry-run/2');
        if ($resolved === null) {
            throw new \InvalidArgumentException("Unknown LLM profile: {$selectedName}");
        }

        return [
            'context' => $resolved['context'],
            'pricing' => $resolved['pricing'],
            'origin' => $resolved['origin'],
        ];
    }

    private function resolveActiveConnection(?string $profileName): AnalysisProviderConnection
    {
        $registry = app(AnalysisProviderConnections::class);

        if ($profileName !== null) {
            $connections = app(AnalysisConfiguration::class)->connections;
            if (isset($connections[$profileName])) {
                return $registry->for($connections[$profileName]->context);
            }

            try {
                return $registry->named($profileName);
            } catch (\InvalidArgumentException) {
                // Attempt explicit catalog profile resolution with configured credentials.
            }

            $resolved = CatalogProfileBuilder::resolve($profileName, app(ProviderCodecs::class), 'catalog/2');
            $credentials = config('llm.credentials', []);
            $secret = is_array($credentials) && $resolved !== null ? ($credentials[$resolved['credential_key']] ?? null) : null;
            if ($resolved === null || ! is_string($secret) || $secret === '') {
                throw new OperationDenied("profile_not_provisioned:{$profileName}");
            }

            try {
                return $registry->for($resolved['context']);
            } catch (OperationDenied) {
                // Register only when this immutable connection context is not yet registered.
            }

            $connection = new AnalysisProviderConnection(
                context: $resolved['context'],
                origin: $resolved['origin'],
                pricing: $resolved['pricing'],
                periodId: '',
                profile: new RequestProfile(
                    'provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [],
                    ResponseKind::Binary, null, 1,
                ),
                apiKey: $secret,
            );
            $registry->register($connection, preferred: false, name: $profileName);

            return $registry->for($connection->context);
        }

        return $registry->preferred();
    }

    /**
     * @param  array<string, int>  $sourceAnchors
     * @return list<PageRange>
     */
    private function planWindows(PageRange $whole, CoverageStrategy $coverage, array $sourceAnchors = []): array
    {
        $windows = [];
        for ($start = $whole->start; $start < $whole->end;) {
            $end = min($whole->end, $start + $coverage->windowSpan);
            if ($sourceAnchors !== []) {
                $countLineAnchors = static fn (int $sliceStart, int $sliceEnd): int => count(array_filter(
                    $sourceAnchors,
                    static fn (int $page, string $anchor): bool => $page >= $sliceStart && $page < $sliceEnd && preg_match('/^page:[0-9]+$/D', $anchor) !== 1,
                    ARRAY_FILTER_USE_BOTH,
                ));
                while ($end > $start + 1 && $countLineAnchors($start, $end) > 4096) {
                    $end--;
                }
            }
            $windows[] = new PageRange($start, $end);
            if ($end === $whole->end) {
                break;
            }
            $start = $end;
        }

        return $windows;
    }

    private function redactAuthScheme(AuthHeaderScheme $scheme): string
    {
        return match ($scheme) {
            AuthHeaderScheme::Bearer => 'Authorization: Bearer ***',
            AuthHeaderScheme::XGoogApiKey => 'x-goog-api-key: ***',
            AuthHeaderScheme::XApiKey => 'x-api-key: ***',
        };
    }

    private function optionString(string $key, string $default): string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function optionNullableString(string $key): ?string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
