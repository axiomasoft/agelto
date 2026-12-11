<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate;

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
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
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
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
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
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
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\CatalogProfileBuilder;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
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
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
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
        private readonly EstimateArithmeticVerifier $arithmeticVerifier = new EstimateArithmeticVerifier,
        private readonly ChunkStitcher $chunkStitcher = new ChunkStitcher,
        private readonly ReaskPolicy $reaskPolicy = new ReaskPolicy,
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
                rawText: $prepared['raw'],
                anchoredText: $prepared['anchored'],
                preparationHash: $prepared['hash'],
                manifest: $manifest,
                coverageSpec: $prepared['coverage'],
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
        string $rawText,
        string $anchoredText,
        ContentHash $preparationHash,
        PageSourceManifest $manifest,
        RepresentationCoverage $coverageSpec,
        CoverageStrategy $coverage,
        array $windows,
        string $stage,
    ): int {
        $profileOption = $this->optionNullableString('profile');

        try {
            $target = $this->resolveDryRunProfile($profileOption, $this->localAnalysisInput($manifest, $coverageSpec, $rawText));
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
        $capParsed = $capRaw !== null ? EstimateBcMath::parse($capRaw) : null;
        if ($capParsed === null || bccomp($capParsed, '0', 8) <= 0) {
            $this->error('Режим --live требует явного положительного --cap=<USD>.');

            return self::FAILURE;
        }
        $capUsd = bcadd($capParsed, '0', 8);

        $profileOption = $this->optionNullableString('profile');

        try {
            $connection = $this->resolveActiveConnection($profileOption, $this->localAnalysisInput($manifest, $coverageSpec, $rawText));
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
            $totalCost = '0.00000000';
            $primaryExtractCost = '0.00000000';
            $usageTotals = ['uncached_input' => 0, 'cached_input' => 0, 'output' => 0, 'thinking' => 0];
            $extractedEstimates = [];
            $extractedRanges = [];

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
            $screeningMetadata = ! $screeningData instanceof LegacyScreeningResult && $screeningData->estimate_subtype !== null
                ? ['estimate_subtype' => $screeningData->estimate_subtype->value]
                : [];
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
                    $primaryExtractCost = bcadd($primaryExtractCost, $windowOutcome['settled_cost'], 8);
                    $extractedRanges[] = $windowRange;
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

            $verificationSummary = $extractedEstimates !== []
                ? $this->verifyExtractedChunks(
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
                $verificationSummary['repair_target_range'] = $this->resolveRepairRange($repairTargets, $extractedRanges)->fields();
                $terminalReason = bccomp(bcadd($totalCost, $connection->pricing->upperBound, 8), $capUsd, 8) > 0
                    ? 'live_cap_exceeded'
                    : 'cli_post_stitch_repair_deferred';
                $verificationSummary = $this->finalizeTerminalCliSummary($verificationSummary, 0, '0.00000000', $terminalReason);
            }

            return $this->emitLiveSuccess($sourcePath, $format, $connection, $usageTotals, $totalCost, $extractedEstimates, $defaultGoldPath, $verificationSummary);
        } finally {
            $this->cleanupOutstandingCliWork($finalizer, $openLease, $trackedWorkIds);
        }
    }

    /**
     * @param  array{uncached_input: int, cached_input: int, output: int, thinking: int}  $usageTotals
     * @param  list<array<string, mixed>>  $extractedEstimates
     * @param  array<string, mixed>|null  $verificationSummary
     */
    private function emitLiveSuccess(
        string $sourcePath,
        string $format,
        AnalysisProviderConnection $connection,
        array $usageTotals,
        string $totalCost,
        array $extractedEstimates,
        ?string $defaultGoldPath,
        ?array $verificationSummary = null,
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
            'verification' => $verificationSummary,
            'eval_diff' => $evalDiff,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($resultPayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("estimate:parse [live] — settled {$totalCost} USD");
        $this->line('Tokens: uncached='.$usageTotals['uncached_input'].', cached='.$usageTotals['cached_input'].', output='.$usageTotals['output'].', thinking='.$usageTotals['thinking']);
        $this->line('Extracted estimates: '.count($extractedEstimates));
        if ($verificationSummary !== null) {
            $vStatus = is_string($verificationSummary['status'] ?? null) ? $verificationSummary['status'] : 'unknown';
            $vDiags = is_array($verificationSummary['diagnostics'] ?? null) ? count($verificationSummary['diagnostics']) : 0;
            $this->line("Arithmetic verification: {$vStatus} (diagnostics={$vDiags})");
        }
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
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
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
        $settledCost = is_string($settled) && is_numeric($settled) ? bcadd($settled, '0', 8) : '0.00000000';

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
                    new CanonicalSchema((new JsonSchemaGenerator)->generate(PageDiscoveryOutput::class, canonical: true)),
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
        if ($purpose === TaskPurpose::Repair) {
            if ($window !== null) {
                return $validator->validate(
                    WindowExtractionTask::forRepair($window, $range),
                    $decoded->modelJson,
                    $decoded->finishReason,
                    unexpectedContent: $decoded->unexpectedContent,
                );
            }

            return $validator->validate(
                new StructuredTask(
                    PageExtractionOutput::class,
                    $snapshot->prompt,
                    TaskPurpose::Repair,
                    new ExtractionSemanticValidator(
                        expected: $range,
                        estimateOrdinal: 1,
                        sourceAnchors: $manifest->anchorsFor($range),
                        blankPages: $manifest->blankPages,
                        checkPositionTotals: false,
                        arithmetic: $recipe->arithmetic ?? ExtractionSemanticValidator::configuredArithmetic(),
                        allowEmptySubslice: ! ($range->start === 0 && $range->end === $manifest->pageCount),
                        validateTotalParents: $range->start === 0 && $range->end === $manifest->pageCount,
                    ),
                    new CanonicalSchema((new JsonSchemaGenerator)->generate(PageExtractionOutput::class, canonical: true)),
                ),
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
        if ($registry->handlerVersion(StageCode::Screening) !== AnalysisRuntime::versionFor(StageCode::Screening)
            || $registry->handlerVersion(StageCode::Extraction) !== AnalysisRuntime::versionFor(StageCode::Extraction)
            || $registry->handlerVersion(StageCode::Publication) !== AnalysisRuntime::versionFor(StageCode::Publication)) {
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
            $authority->registerHandler($stageCode, AnalysisRuntime::versionFor($stageCode));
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
            app(PipelineRunStateRepository::class)->putRunState(
                runId: $run->id->value,
                namespace: 'cli_live_authorization',
                payloadJson: CanonicalJson::encode([
                    'stage' => $authorizedStage,
                    'cap_usd' => $capUsd,
                ]),
                locked: true,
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
        $authPayload = app(PipelineRunStateRepository::class)
            ->getRunState($run->id->value, 'cli_live_authorization');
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
    private function resolveDryRunProfile(?string $profileName, LocalAnalysisInput $input): array
    {
        $connections = app(AnalysisProviderConnections::class);
        if ($profileName === null) {
            $routed = $connections->for(app(RerunAnalysisAction::class)->routedContextForLocalInput($input));

            return ['context' => $routed->context, 'pricing' => $routed->pricing, 'origin' => $routed->origin];
        }

        $configConnections = app(AnalysisConfiguration::class)->connections;
        $selectedName = $profileName;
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

    private function resolveActiveConnection(?string $profileName, LocalAnalysisInput $input): AnalysisProviderConnection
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

        return $registry->for(app(RerunAnalysisAction::class)->routedContextForLocalInput($input));
    }

    /**
     * Metrics for routing a CLI source the same way admission routes a stored representation:
     * the CLI stores its prepared text as a complete RepresentationKind::Text representation.
     */
    private function localAnalysisInput(PageSourceManifest $manifest, RepresentationCoverage $coverageSpec, string $rawText): LocalAnalysisInput
    {
        return new LocalAnalysisInput(
            kind: RepresentationKind::Text,
            pageCount: $manifest->pageCount,
            sizeBytes: strlen($rawText),
            coverageManifestJson: $coverageSpec->json(),
        );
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

    /**
     * Сшивает перекрывающиеся окна через `ChunkStitcher`, маппит все типизированные поля
     * в `VerifiableEstimate` / `VerifiableRow`, запускает 4-уровневый `EstimateArithmeticVerifier`
     * и возвращает решение `ReaskPolicy`.
     *
     * @param  list<array<string, mixed>>  $chunks
     * @param  array<string, mixed>|null  $passportMetadata
     * @param  list<PageRange>|null  $windowRanges
     * @return array<string, mixed>
     */
    private function verifyExtractedChunks(
        array $chunks,
        ?array $passportMetadata = null,
        ?PageSourceManifest $manifest = null,
        ?array $windowRanges = null,
        ?AnalysisRecipe $recipe = null,
        string $primaryCostUsd = '0.00000000',
        int $reaskCount = 0,
        string $cumulativeReaskCostUsd = '0.00000000',
        ?string $reaskEstimatedCostUsd = null,
        ?string $analysisTrack = null,
    ): array {
        [$anchoredRows, $totalNodes, $mergedPassport, $totalAmount, $currency, $estimateNumber] = $this->stitchChunksForVerification(
            chunks: $chunks,
            manifest: $manifest,
            windowRanges: $windowRanges,
            recipe: $recipe,
            passportMetadata: $passportMetadata,
        );

        $effectivePassport = array_merge($mergedPassport, $passportMetadata ?? []);
        $resolvedTotalAmount = $totalAmount ?? (is_string($effectivePassport['total_amount'] ?? null) ? $effectivePassport['total_amount'] : null);

        $estimate = VerifiableEstimate::fromAnchored(
            anchoredRows: $anchoredRows,
            totalNodes: $totalNodes,
            passportInput: $effectivePassport,
            totalAmount: $resolvedTotalAmount,
            ordinal: 1,
            currency: $currency,
            estimateNumber: $estimateNumber,
            analysisTrack: $analysisTrack,
        );

        $policy = $recipe?->arithmetic;
        $ctx = $policy !== null
            ? new VerificationContext(
                overrideLineToleranceRub: $policy->roundingTolerance,
                overrideCoefficientToleranceRub: $policy->coefficientTolerance,
            )
            : new VerificationContext;

        $result = $this->arithmeticVerifier->verify($estimate, $ctx);
        $nextCost = $reaskEstimatedCostUsd ?? $this->estimateLiveRepairCostUsd($primaryCostUsd, count($result->repairTargets), count($estimate->rows));
        $decision = $this->reaskPolicy->decide($result, new ReaskBudgetContext(
            reaskCount: $reaskCount,
            primaryCostUsd: $primaryCostUsd,
            reaskEstimatedCostUsd: $nextCost,
            cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
            analysisTrack: $analysisTrack,
        ));

        $notes = $decision->structuredValidationNotes ?? $result->structuredValidationNotes(
            reaskReason: $decision->reason,
            reaskAttempts: $reaskCount,
        );
        if ($decision->terminalStatus !== null) {
            $notes['status'] = $decision->terminalStatus->value;
        }
        $notes['rows_count'] = count($estimate->rows);
        $notes['reask_decision'] = [
            'should_reask' => $decision->shouldReask,
            'reason' => $decision->reason,
            'purpose' => $decision->purpose,
            'prompt_step' => $decision->promptStep,
            'escalation_model' => $decision->escalationModel,
            'escalation_effort' => $decision->escalationEffort,
            'targets' => array_map(static fn ($t): array => $t->toArray(), $decision->targets),
            'repair_payload' => $decision->repairPayload,
        ];

        return $notes;
    }

    /**
     * @param  list<array<string, mixed>>  $chunks
     * @param  list<PageRange>|null  $windowRanges
     * @param  array<string, mixed>|null  $passportMetadata
     * @return array{0: list<AnchoredEstimateRow>, 1: list<FlatTotalNode>, 2: array<string, mixed>, 3: ?string, 4: string, 5: ?string}
     */
    private function stitchChunksForVerification(
        array $chunks,
        ?PageSourceManifest $manifest,
        ?array $windowRanges,
        ?AnalysisRecipe $recipe,
        ?array $passportMetadata = null,
    ): array {
        $normalized = [];
        $inferredRanges = [];
        $allAnchors = [];
        $mergedPassport = [];
        $totalAmount = null;
        $currency = $recipe !== null ? $recipe->currency : 'RUB';
        $estimateNumber = null;

        foreach ($chunks as $idx => $chunk) {
            if (is_array($chunk['passport'] ?? null)) {
                /** @var array<string, mixed> $chunkPassport */
                $chunkPassport = $chunk['passport'];
                $mergedPassport = array_merge($mergedPassport, array_filter($chunkPassport, static fn (mixed $v): bool => $v !== null));
            }
            if (is_string($chunk['total_amount'] ?? null)) {
                $totalAmount = $chunk['total_amount'];
            }
            if (is_string($chunk['currency'] ?? null) && $chunk['currency'] !== '') {
                $currency = $chunk['currency'];
            }
            if (is_string($chunk['estimate_number'] ?? null) && $chunk['estimate_number'] !== '') {
                $estimateNumber = $chunk['estimate_number'];
            }

            $rawRows = is_array($chunk['rows'] ?? null) ? $chunk['rows'] : [];
            $normRows = [];
            $rowPages = [];
            foreach ($rawRows as $rPos => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $isAnchored = is_array($entry['row'] ?? null);
                /** @var array<string, mixed> $rowData */
                $rowData = $isAnchored ? $entry['row'] : $entry;
                $pageIdx = is_int($entry['page_index'] ?? null) ? $entry['page_index'] : $idx;
                $lineInPage = $rPos + 1;
                $rowIndex = is_int($rowData['row_index'] ?? null) ? $rowData['row_index'] : ($pageIdx * 100000 + $lineInPage);
                $rowData['row_index'] = $rowIndex;
                $anchor = is_string($entry['source_anchor'] ?? null) && $entry['source_anchor'] !== ''
                    ? $entry['source_anchor']
                    : 'page:'.$pageIdx.':line:'.($rowIndex - $pageIdx * 100000 > 0 ? $rowIndex - $pageIdx * 100000 : $lineInPage);
                $rowData['source_location'] = is_string($rowData['source_location'] ?? null) && $rowData['source_location'] !== ''
                    ? $rowData['source_location']
                    : $anchor;
                $estimateOrd = is_int($entry['estimate_ordinal'] ?? null) ? $entry['estimate_ordinal'] : 1;

                $normEntry = [
                    'estimate_ordinal' => $estimateOrd,
                    'page_index' => $pageIdx,
                    'source_anchor' => $anchor,
                    'row' => $rowData,
                ];
                foreach (['fot_curr', 'nr_rate_base', 'nr_coeff', 'nr_rate_applied', 'nr_amount', 'nr_table_item', 'sp_rate_base', 'sp_coeff', 'sp_rate_applied', 'sp_amount'] as $optField) {
                    if (array_key_exists($optField, $entry) && $entry[$optField] !== null) {
                        $normEntry[$optField] = $entry[$optField];
                    }
                }
                $normRows[] = $normEntry;
                $rowPages[] = $pageIdx;
                $allAnchors[$anchor] = $pageIdx;
            }

            $rawTotals = is_array($chunk['totals'] ?? null) ? $chunk['totals'] : [];
            $normTotals = [];
            $defaultTotalPage = $rowPages !== [] ? max($rowPages) : $idx;
            foreach ($rawTotals as $tPos => $node) {
                if (! is_array($node)) {
                    continue;
                }
                $nodeId = is_string($node['node_id'] ?? null) && $node['node_id'] !== '' ? $node['node_id'] : 't-'.$tPos;
                $totalAnchor = is_string($node['source_anchor'] ?? null) && $node['source_anchor'] !== ''
                    ? $node['source_anchor']
                    : 't-'.$defaultTotalPage.'-'.$nodeId;
                $totalPage = is_int($node['page_index'] ?? null) ? $node['page_index'] : $defaultTotalPage;
                $allAnchors[$totalAnchor] = $totalPage;
                $normTotals[] = array_merge($node, [
                    'node_id' => $nodeId,
                    'estimate_ordinal' => is_int($node['estimate_ordinal'] ?? null) ? $node['estimate_ordinal'] : 1,
                    'page_index' => $totalPage,
                    'source_anchor' => $totalAnchor,
                    'kind' => is_string($node['kind'] ?? null) ? $node['kind'] : TotalKind::Other->value,
                ]);
            }

            $range = $windowRanges[$idx] ?? null;
            if (! $range instanceof PageRange) {
                $covered = is_array($chunk['covered_pages'] ?? null) ? array_values(array_filter($chunk['covered_pages'], 'is_int')) : [];
                $pages = $covered !== [] ? $covered : ($rowPages !== [] ? $rowPages : [$idx]);
                $minP = min($pages);
                $maxP = max($pages);
                $range = new PageRange($minP, max($minP + 1, $maxP + 1));
            }
            $coveredPages = is_array($chunk['covered_pages'] ?? null) && $chunk['covered_pages'] !== []
                ? array_values(array_filter($chunk['covered_pages'], 'is_int'))
                : range($range->start, $range->end - 1);

            $inferredRanges[] = $range;
            $normalized[] = [
                'rows' => $normRows,
                'totals' => $normTotals,
                'covered_pages' => $coveredPages,
            ];
        }

        if ($normalized === []) {
            return [[], [], $mergedPassport, $totalAmount, $currency, $estimateNumber];
        }

        $stitched = $this->tryStitchViaChunkStitcher($normalized, $inferredRanges, $allAnchors, $manifest, $recipe, $passportMetadata);
        if ($stitched !== null) {
            return [$stitched->rows, $stitched->totals, array_merge($mergedPassport, $stitched->passport ?? []), $totalAmount, $currency, $estimateNumber];
        }

        // Fallback structural deduplication for ad-hoc test slices whose ranges do not form a contiguous AnalysisWindowPlan.
        $dedupRows = [];
        $seenRowIndices = [];
        $dedupTotals = [];
        foreach ($normalized as $chunkData) {
            $output = PageExtractionOutput::from($chunkData);
            foreach ($output->rows as $row) {
                if (! isset($dedupRows[$row->source_anchor]) && ! isset($seenRowIndices[$row->row->row_index])) {
                    $dedupRows[$row->source_anchor] = $row;
                    $seenRowIndices[$row->row->row_index] = true;
                }
            }
            foreach ($output->totals as $node) {
                $dedupTotals[$node->node_id] ??= $node;
            }
        }
        $orderedRows = array_values($dedupRows);
        usort($orderedRows, static fn (AnchoredEstimateRow $a, AnchoredEstimateRow $b): int => $a->row->row_index <=> $b->row->row_index);

        return [$orderedRows, array_values($dedupTotals), $mergedPassport, $totalAmount, $currency, $estimateNumber];
    }

    /**
     * @param  list<array<string, mixed>>  $normalized
     * @param  list<PageRange>  $ranges
     * @param  array<string, int>  $allAnchors
     * @param  array<string, mixed>|null  $passportMetadata
     */
    private function tryStitchViaChunkStitcher(
        array $normalized,
        array $ranges,
        array $allAnchors,
        ?PageSourceManifest $manifest,
        ?AnalysisRecipe $recipe,
        ?array $passportMetadata = null,
    ): ?StitchedEstimate {
        if ($ranges === []) {
            return null;
        }
        try {
            $spans = [];
            $ends = [];
            foreach ($ranges as $r) {
                $spans[] = max(1, $r->end - $r->start);
                $ends[] = $r->end;
            }
            $span = max($spans);
            $overlap = count($ranges) >= 2 ? max(0, $ranges[0]->end - $ranges[1]->start) : 0;
            $requiredStart = $ranges[0]->start;
            $requiredEnd = max(1, max($ends));
            $required = new PageRange($requiredStart, $requiredEnd);

            $repHash = $manifest !== null ? $manifest->representationHash : ContentHash::of('cli-verify-rep');
            if ($manifest !== null) {
                $effectiveManifest = $manifest;
            } else {
                $manifestAnchors = $allAnchors;
                for ($p = 0; $p < $requiredEnd; $p++) {
                    $manifestAnchors['page:'.$p] = $p;
                }
                $effectiveManifest = new PageSourceManifest(
                    representationHash: $repHash,
                    pageCount: $requiredEnd,
                    anchors: $manifestAnchors,
                    blankPages: [],
                );
            }
            $coverage = new CoverageStrategy(windowSpan: $span, overlap: min($overlap, max(0, $span - 1)));
            $effectiveRecipe = $recipe ?? $this->syntheticVerificationRecipe($coverage);
            $runId = ProcessUuid::derived('cli-verify-run');
            $run = new AnalysisRunSnapshot(
                id: $runId,
                documentVersionId: 1,
                representationId: 1,
                representationHash: $repHash,
                recipe: $effectiveRecipe,
                generation: 1,
                expectedDocumentHeadGeneration: 1,
                expectedAnalysisGeneration: 1,
                requestedReason: 'cli_verify',
                source: $effectiveManifest,
            );

            $windows = [];
            $validatedChunks = [];
            foreach ($normalized as $i => $chunkData) {
                $range = $ranges[$i];
                $window = new AnalysisWindowSnapshot(
                    id: ProcessUuid::derived('cli-verify-window:'.$i),
                    run: $run,
                    windowKey: 'w'.$i,
                    range: $range,
                    estimateOrdinal: 1,
                    sourceAnchors: $effectiveManifest->anchorsFor($range),
                );
                $windows[] = $window;
                $output = PageExtractionOutput::from($chunkData);
                $encoded = CanonicalJson::encode($output->toArray());
                $validatedChunks[] = new ValidatedChunk(
                    id: ProcessUuid::derived('cli-verify-chunk:'.$i),
                    window: $window,
                    range: $range,
                    outputOrdinal: 0,
                    outputRef: new ArtifactRef('local', 'cli-chunk-'.$i, ContentHash::of($encoded)),
                    result: new StructuredResult(StructuredDisposition::Accepted, $output),
                );
            }

            $plan = new AnalysisWindowPlan($run, 1, $required, $windows);

            return $this->chunkStitcher->stitch($plan, $validatedChunks, $passportMetadata);
        } catch (\Throwable) {
            return null;
        }
    }

    private function syntheticVerificationRecipe(CoverageStrategy $coverage): AnalysisRecipe
    {
        $prompt = new PromptSnapshot('cli verify', 1);
        $schema = (new StructuredTask(
            PageExtractionOutput::class,
            $prompt,
            TaskPurpose::Rows,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, []),
            new CanonicalSchema((new JsonSchemaGenerator)->generate(PageExtractionOutput::class, canonical: true)),
        ))->schema;

        return new AnalysisRecipe(
            preparationHash: ContentHash::of('cli-verify-prep'),
            analyzerVersion: 'estimate-pages/1',
            tasks: new TaskManifest([
                new TaskSnapshot(TaskPurpose::Rows, $prompt, $schema),
            ]),
            llm: new PinnedLlmContext('openai', 'default', 'v1', 'gpt-6.2-sol', 'default', [], []),
            coverage: $coverage,
            currency: 'RUB',
            locale: 'ru-RU',
            arithmetic: new ExtractionArithmeticPolicy('0.01', '0.01'),
        );
    }

    /**
     * Finalizes the CLI decision summary on every non-reverification exit path
     * so `should_reask` is never left stale `true`.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function finalizeTerminalCliSummary(
        array $summary,
        int $reaskAttempts,
        string $cumulativeRepairCost,
        string $reason,
    ): array {
        $summary['status'] = EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value;
        $summary['reask_attempts'] = $reaskAttempts;
        $summary['reask_reason'] = $reason;
        $summary['cumulative_reask_cost_usd'] = bcadd(EstimateBcMath::parse($cumulativeRepairCost) ?? '0', '0', 8);
        $decision = is_array($summary['reask_decision'] ?? null) ? $summary['reask_decision'] : [];
        $decision['should_reask'] = false;
        $decision['reason'] = $reason;
        $summary['reask_decision'] = $decision;

        return $summary;
    }

    /**
     * @param  list<array<string, mixed>>  $targets
     * @param  list<PageRange>  $extractedRanges
     */
    private function resolveRepairRange(array $targets, array $extractedRanges): PageRange
    {
        $first = $targets[0] ?? null;
        if (is_array($first)) {
            $zeroBased = SectionRepairTarget::resolveZeroBasedPageRange($first);
            if ($zeroBased !== null) {
                foreach ($extractedRanges as $range) {
                    if ($zeroBased->start >= $range->start && $zeroBased->end <= $range->end) {
                        return $range;
                    }
                }
                foreach ($extractedRanges as $range) {
                    if ($zeroBased->start < $range->end && $zeroBased->end > $range->start) {
                        return $range;
                    }
                }

                return $zeroBased;
            }
        }

        return $extractedRanges[0] ?? new PageRange(0, 1);
    }

    /**
     * @param  list<array<string, mixed>>  $extractedEstimates
     * @param  list<PageRange>  $extractedRanges
     * @param  array<string, mixed>  $repairedChunk
     * @return list<array<string, mixed>>
     *
     * @phpstan-ignore method.unused
     */
    private function applyRepairedChunk(array $extractedEstimates, array $extractedRanges, PageRange $targetRange, array $repairedChunk): array
    {
        foreach ($extractedRanges as $idx => $range) {
            if ($range == $targetRange) {
                $extractedEstimates[$idx] = $repairedChunk;

                return $extractedEstimates;
            }
        }
        $extractedEstimates[] = $repairedChunk;

        return $extractedEstimates;
    }

    /** @return numeric-string */
    private function estimateLiveRepairCostUsd(string $primaryCostUsd, int $targetCount, int $totalRows): string
    {
        $parsedPrimary = EstimateBcMath::parse($primaryCostUsd);
        if ($parsedPrimary === null || bccomp($parsedPrimary, '0', 8) <= 0 || $targetCount <= 0) {
            return '0.00000000';
        }
        $denominator = max(4, $totalRows);
        $numStr = (string) min($denominator, $targetCount);
        $denStr = (string) $denominator;
        $ratio = EstimateBcMath::div($numStr, $denStr, 8);
        if (bccomp($ratio, '0.25000000', 8) > 0) {
            $ratio = '0.25000000';
        }

        return EstimateBcMath::mul($parsedPrimary, $ratio, 8);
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
