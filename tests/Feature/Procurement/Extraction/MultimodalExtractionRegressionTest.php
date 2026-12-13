<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Execution\ReanalysisSource;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\DiscoveredPage;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Analyzers\Estimate\EstimatePassport;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Exceptions\Procurement\Ai\PipelineDeadlineExceeded;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\ScreeningFinalizer;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedDocumentExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\AttachedDocumentWorkPlanner;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use App\Support\Database\PostgresBulkInserter;
use App\Support\Time\Monotonic;
use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\GeminiInteractionsClient;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Application\Routing\PricingSnapshotFactory;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Factories\Llm\ProviderFactory;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProviderReportFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

function resetTrack3Storage(): string
{
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();

    return $period;
}

function makeTrack3MinimalPdf(int $pages): string
{
    $objects = [];
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $kids = [];
    for ($i = 0; $i < $pages; $i++) {
        $objId = 3 + $i;
        $kids[] = "{$objId} 0 R";
    }
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [".implode(' ', $kids)."] /Count {$pages} >>\nendobj\n";
    for ($i = 0; $i < $pages; $i++) {
        $objId = 3 + $i;
        $objects[] = "{$objId} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n";
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $count = count($objects) + 1;
    $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
    for ($i = 1; $i < $count; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

    return $pdf;
}

/**
 * @param  array<string, int>  $anchors
 */
function makeTrack3WindowRun(int $pageCount = 2, int $overlap = 1, array $anchors = []): array
{
    $context = new PinnedLlmContext(
        provider: 'openai',
        account: 'acct-openai-track3',
        apiVersion: 'v1',
        model: 'gpt-6.1-terra',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 16_384],
        thinking: ['effort' => 'low'],
    );
    $recipe = (new AnalysisRecipeFactory)->make(
        ContentHash::of('prepare-track3/1'),
        $context,
        new CoverageStrategy(20, $overlap),
        'RUB',
        'ru-RU',
    );
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(new DocumentHead($document->id, 1, null), DocumentStorageFixtures::upload('%PDF-1.7 track3 source', $domain));
    $rep = DocumentStorageFixtures::upload('track3 anchored rep', $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($source, $rep, $recipe, $domain, $pageCount): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $rep,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, $pageCount, [new DocumentRange(0, $pageCount)], []),
        );
    });

    if ($anchors === []) {
        for ($p = 0; $p < $pageCount; $p++) {
            $anchors['page:'.$p] = $p;
            $anchors['page:'.$p.':line:0'] = $p;
        }
    }
    $manifest = new PageSourceManifest($rep->hash, $pageCount, $anchors, []);
    $run = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $source->id, $repId, $rep->hash, $recipe, 1, $source->head->generation, 2, 'track3-test', source: $manifest);

    return [$document, $source, $run, $manifest];
}

test('Gemini 4 uses Files API and multi-turn Interactions previous_interaction_id chaining with zero cachedContents calls', function (): void {
    $geminiContext = new PinnedLlmContext(
        provider: 'gemini',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 32_768, 'api_surface' => 'interactions'],
        thinking: ['level' => 'LOW'],
    );
    PermitFixtures::clean();
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($geminiContext);
    Provider::query()->where('code', 'gemini')->first() ?? ProviderFactory::new()->create(['code' => 'gemini', 'is_active' => true]);
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);

    $server = new WireFixture;
    try {
        $origin = CanonicalOrigin::fromUrl($server->url('/')->reveal())->value();
        $profile = TransportFixtures::profile(['total_seconds' => 4]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('gemini'), [
            new SourceTargetDefinition('provider:gemini:generate', 'provider', CanonicalOrigin::fromUrl($origin), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $targetId = (string) DB::table('prc_source_targets')->where('provider_key', 'gemini')->soleValue('id');
        ProxymaProviderFixtures::installTarget($targetId, $origin, providerCode: 'gemini');
        $server->respond('/upload/v1/files', json_encode([
            'file' => [
                'name' => 'files/gem4-track3-pdf',
                'uri' => 'https://generativelanguage.googleapis.com/v1/files/gem4-track3-pdf',
                'mimeType' => 'application/pdf',
                'state' => 'ACTIVE',
                'expirationTime' => gmdate('c', time() + 86400),
            ],
        ], JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);

        $execContext = app(ExecutionContextFactory::class)->open($lease);
        $connection = new AnalysisProviderConnection($geminiContext, $origin, FinancialFixtures::pricing(), $period, $profile, 'test-gem4-key', $server->policy());

        $asset = app(AnalysisGeneration::class)->prepareGeminiAssets($run, $geminiContext, $execContext, $connection);

        expect($asset)->toBeInstanceOf(ProviderFileAsset::class)
            ->and($asset?->uri)->toBe('https://generativelanguage.googleapis.com/v1/files/gem4-track3-pdf');

        $receipts = $server->receipts();
        expect($receipts)->toHaveCount(1)
            ->and($receipts[0]['path'])->toStartWith('/upload/v1/files');
        foreach ($receipts as $receipt) {
            expect($receipt['path'])->not->toContain('cachedContents');
        }
    } finally {
        $server->stop();
    }

    $interactions = new GeminiInteractionsClient;
    $caps = new ProviderCapabilities($geminiContext, 'interactions', 'catalog/2', '2027-12-31T23:59:59Z', files: true, explicitCache: false, implicitCache: true, minimumCacheTokens: 4096, maximumFileBytes: 52_428_800, maximumTtlSeconds: 172800, evidence: 'gemini 4 implicit only');
    $pricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 500_000, 65_536, 65_536, false, 300_000, 2_500_000, 2_500_000, 0, 0, 2048, 0, 'catalog:gemini-4-hydrogen', '2027-12-31T23:59:59Z', 15_000, 2, 0, 0);
    $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false]));

    $turn1Plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, '00000000-0000-4000-8000-000000000031'),
        context: $geminiContext,
        pricing: $pricing,
        consumerCorrelationId: 'corr-turn1',
        generation: new ProviderGenerationInput(
            system: new PromptSnapshot('Extract estimate structure.', 1),
            user: 'Run discovery across the PDF.',
            schema: $schema,
            files: [$asset],
            capabilities: $caps,
            purpose: TaskPurpose::Discovery,
        ),
    );

    $req1 = $interactions->compileGeneration($turn1Plan, 'https://generativelanguage.googleapis.com');
    $body1 = json_decode($req1->body, true, flags: JSON_THROW_ON_ERROR);
    expect($req1->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/interactions')
        ->and($req1->authScheme)->toBe(AuthHeaderScheme::XGoogApiKey)
        ->and(array_key_exists('previous_interaction_id', $body1))->toBeFalse()
        ->and(array_key_exists('cached_content', $body1))->toBeFalse()
        ->and(array_key_exists('cachedContent', $body1))->toBeFalse();

    $decoded1 = $interactions->decode(json_encode(['id' => 'int_discovery_001', 'text' => '{"ok":true}', 'finish_reason' => 'STOP', 'usage' => ['input_tokens' => 4500, 'output_tokens' => 50, 'cached_tokens' => 0]], JSON_THROW_ON_ERROR), 200);
    expect($decoded1->interactionId)->toBe('int_discovery_001');

    app(ProcessTransaction::class)->run(function () use ($run, $decoded1): void {
        app(AnalysisRequestRepository::class)->storeInteractionId($run->id, (string) $decoded1->interactionId);
    });
    $storedInteractionId = app(AnalysisRequestRepository::class)->interactionId($run->id);
    expect($storedInteractionId)->toBe('int_discovery_001');

    $turn2Plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('a', 64), str_repeat('c', 64), OperationPurpose::Generate, 0, '00000000-0000-4000-8000-000000000032'),
        context: $geminiContext,
        pricing: $pricing,
        consumerCorrelationId: 'corr-turn2',
        generation: new ProviderGenerationInput(
            system: new PromptSnapshot('Extract estimate structure.', 1),
            user: 'Extract window pages 1-3 without re-uploading document.',
            schema: $schema,
            files: [$asset],
            capabilities: $caps,
            purpose: TaskPurpose::Rows,
        ),
    );
    $req2 = $interactions->compileContinuation($turn2Plan, (string) $storedInteractionId, 'https://generativelanguage.googleapis.com');
    $body2 = json_decode($req2->body, true, flags: JSON_THROW_ON_ERROR);
    expect($body2['previous_interaction_id'])->toBe('int_discovery_001')
        ->and($body2['input'][0]['text'])->toBe('Extract window pages 1-3 without re-uploading document.')
        ->and(array_key_exists('cached_content', $body2))->toBeFalse();

    $turn3Req = $interactions->compilePageSlice($turn2Plan, $asset, 2, 3, ['page_image', 'page_text'], 'high', 'application/pdf', 'int_window_002');
    $body3 = json_decode($turn3Req->body, true, flags: JSON_THROW_ON_ERROR);
    expect($body3['previous_interaction_id'])->toBe('int_window_002')
        ->and($body3['input'][0]['processing']['page_options']['start_page'])->toBe(2)
        ->and($body3['input'][0]['processing']['page_options']['end_page'])->toBe(3);
});

test('OpenAI Scenario A compiles N=1 explicit without breakpoints and N>=2 with developer breakpoint and capability TTL', function (): void {
    resetTrack3Storage();
    [, $source, $run] = makeTrack3WindowRun(pageCount: 2);

    $screening = ScreeningOutputV2::from(json_decode(ScreeningRuntimeFixtures::raw(), true, flags: JSON_THROW_ON_ERROR));
    $metrics = new PrepareRoutingMetrics(
        representationKind: 'text',
        extension: 'pdf',
        pageCount: 2,
        ocrPageRatio: 1.0,
        lowConfidencePages: 2,
        hasVectorTextLayer: false,
        estimatedInputTokens: 20_000,
    );

    $client = new OpenAiResponsesClient;
    $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema(['type' => 'object', 'properties' => ['rows' => ['type' => 'array']], 'required' => ['rows'], 'additionalProperties' => false]));
    $contextN1 = new PinnedLlmContext('openai', 'acct-oai', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 16_384, 'expected_prefix_reuses' => 1, 'prompt_cache_ttl' => '30m'], ['effort' => 'low']);
    $capsWithBreakpoints = new ProviderCapabilities($contextN1, 'responses', 'catalog/2', '2027-12-31T23:59:59Z', false, false, false, 4096, 52_428_800, 3600, 'openai explicit', promptCacheTtls: ['30m', '12h'], promptCacheBreakpoints: true);
    $pricingN1 = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 128_000, 16_384, 16_384, true, 1_000_000, 5_000_000, 5_000_000, 0, 0, 0, 0, 'catalog:gpt-6.1-terra', '2027-12-31T23:59:59Z', 50_000, 2, 1_250_000, 2_500_000, plannedCacheTtl: null);

    $planN1 = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, '00000000-0000-4000-8000-000000000041'),
        context: $contextN1,
        pricing: $pricingN1,
        consumerCorrelationId: 'corr-oai-n1',
        generation: new ProviderGenerationInput(
            system: new PromptSnapshot('Developer rules.', 1),
            user: 'Single-shot extract.',
            schema: $schema,
            capabilities: $capsWithBreakpoints,
            purpose: TaskPurpose::Rows,
        ),
    );
    $wireN1 = json_decode($client->compileGeneration($planN1, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($wireN1['prompt_cache_options'])->toBe(['mode' => 'explicit'])
        ->and(array_key_exists('prompt_cache_breakpoint', $wireN1['input'][0]['content'][0]))->toBeFalse();

    $contextN3 = new PinnedLlmContext('openai', 'acct-oai', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 16_384, 'expected_prefix_reuses' => 3, 'prompt_cache_ttl' => '30m'], ['effort' => 'low']);
    $capsN3 = new ProviderCapabilities($contextN3, 'responses', 'catalog/2', '2027-12-31T23:59:59Z', false, false, false, 4096, 52_428_800, 3600, 'openai explicit', promptCacheTtls: ['30m', '12h'], promptCacheBreakpoints: true);
    $pricingN3 = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 128_000, 16_384, 16_384, true, 1_000_000, 5_000_000, 5_000_000, 0, 0, 0, 0, 'catalog:gpt-6.1-terra', '2027-12-31T23:59:59Z', 50_000, 2, 1_250_000, 2_500_000, plannedCacheTtl: '30m');
    $planN3 = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('a', 64), str_repeat('c', 64), OperationPurpose::Generate, 0, '00000000-0000-4000-8000-000000000042'),
        context: $contextN3,
        pricing: $pricingN3,
        consumerCorrelationId: 'corr-oai-n3',
        generation: new ProviderGenerationInput(
            system: new PromptSnapshot('Developer rules.', 1),
            user: 'Window extract 1.',
            schema: $schema,
            capabilities: $capsN3,
            purpose: TaskPurpose::Rows,
        ),
    );
    $wireN3 = json_decode($client->compileGeneration($planN3, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($wireN3['prompt_cache_options'])->toBe(['mode' => 'explicit', 'ttl' => '30m'])
        ->and($wireN3['input'][0]['role'])->toBe('developer')
        ->and($wireN3['input'][0]['content'][0]['prompt_cache_breakpoint'] ?? null)->toBe(['mode' => 'explicit', 'ttl' => '30m']);

    $guard = app(ComplexityGuard::class);
    $guardResult = $guard->evaluate($screening, $metrics);
    $req = $guard->buildExtractionTargetRequest($screening, $guardResult, $metrics, $source->id, expectedPrefixReuses: 4);
    expect($req->expectedPrefixReuses)->toBe(4);
});

test('qpdf splits >120 page PDF deterministically without dropping pages or duplicating targets', function (): void {
    $slicer = app(PdfPageSlicer::class);
    $tmpPdf = sys_get_temp_dir().'/track3_130p_'.bin2hex(random_bytes(4)).'.pdf';
    file_put_contents($tmpPdf, makeTrack3MinimalPdf(130));

    $chunks = [];
    try {
        expect($slicer->pageCount($tmpPdf))->toBe(130);
        $chunks = $slicer->splitLargePdf($tmpPdf, maxPagesPerChunk: 120, overlapPages: 1);

        expect($chunks)->toHaveCount(2)
            ->and($chunks[0]['target_start'])->toBe(1)
            ->and($chunks[0]['target_end'])->toBe(120)
            ->and($chunks[0]['slice_start'])->toBe(1)
            ->and($chunks[0]['slice_end'])->toBe(120)
            ->and($chunks[0]['context_lead_pages'])->toBe(0)
            ->and($chunks[1]['target_start'])->toBe(121)
            ->and($chunks[1]['target_end'])->toBe(130)
            ->and($chunks[1]['slice_start'])->toBe(120)
            ->and($chunks[1]['slice_end'])->toBe(130)
            ->and($chunks[1]['context_lead_pages'])->toBe(1);

        expect($slicer->pageCount($chunks[0]['path']))->toBe(120)
            ->and($slicer->pageCount($chunks[1]['path']))->toBe(11);
    } finally {
        foreach ($chunks as $chunk) {
            @unlink($chunk['path']);
        }
        @unlink($tmpPdf);
    }
});

test('ChunkStitcher skips read-only overlap, reconciles split boundary rows and missing_total_parent', function (): void {
    resetTrack3Storage();
    $anchors = [
        'page:0' => 0,
        'page:0:line:0' => 0,
        'page:1' => 1,
        'page:1:line:0' => 1,
        'page:2' => 2,
        'page:2:line:0' => 2,
    ];
    [, , $run, $manifest] = makeTrack3WindowRun(pageCount: 3, overlap: 1, anchors: $anchors);
    $win1 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:0:2', new PageRange(0, 2), 1, $manifest->anchorsFor(new PageRange(0, 2)));
    $win2 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:1:3', new PageRange(1, 3), 1, $manifest->anchorsFor(new PageRange(1, 3)));
    $plan = new AnalysisWindowPlan($run, 1, new PageRange(0, 3), [$win1, $win2]);

    $row0 = new AnchoredEstimateRow(
        1,
        'page:0:line:0',
        0,
        new EstimateRow(0, RowType::Item, 'Подготовка площадки', unit: 'м2', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '1'),
    );
    $row1 = new AnchoredEstimateRow(
        1,
        'page:1:line:0',
        1,
        new EstimateRow(100000, RowType::Item, 'Земляные работы (начало', unit: 'м3', quantity: '10', unit_price_curr: '100', total_price_curr: '1000.00', source_position_number: '2'),
    );
    $row1Reconciled = new AnchoredEstimateRow(
        1,
        'page:1:line:0',
        1,
        new EstimateRow(100000, RowType::Item, 'Земляные работы (начало и продолжение)', unit: 'м3', quantity: '10', unit_price_curr: '100.00', total_price_curr: '1000.00', source_position_number: '2'),
    );
    $row2 = new AnchoredEstimateRow(
        1,
        'page:2:line:0',
        2,
        new EstimateRow(200000, RowType::Item, 'Обратная засыпка', unit: 'м3', quantity: '5', unit_price_curr: '50', total_price_curr: '250.00', source_position_number: '3'),
    );

    $subValidator = new ExtractionSemanticValidator(
        expected: new PageRange(1, 2),
        estimateOrdinal: 1,
        sourceAnchors: ['page:1:line:0' => 1],
        arithmetic: ExtractionSemanticValidator::configuredArithmetic(),
        allowEmptySubslice: true,
        validateTotalParents: false,
    );
    expect($subValidator->errors(new PageExtractionOutput(
        [],
        [new FlatTotalNode(1, 'child', 'missing_root', 'page:1:line:0', 'НДС', '200')],
        [1],
    )))->toBe([]);

    $outA = new PageExtractionOutput([$row0, $row1], [new FlatTotalNode(1, 'root', null, 'page:0:line:0', 'Итого по разделам', '1100.00')], [0, 1]);
    $outB = new PageExtractionOutput([$row1Reconciled, $row2], [new FlatTotalNode(1, 'grand', 'root', 'page:2:line:0', 'Всего по смете', '1350.00')], [1, 2]);
    $hashA = ContentHash::of(CanonicalJson::encode($outA->toArray()));
    $hashB = ContentHash::of(CanonicalJson::encode($outB->toArray()));
    $chunkA = new ValidatedChunk(
        LedgerFixtures::uuid(),
        $win1,
        new PageRange(0, 2),
        0,
        new ArtifactRef('local', 'chunk-a', $hashA),
        new StructuredResult(StructuredDisposition::Accepted, $outA, []),
    );
    $chunkB = new ValidatedChunk(
        LedgerFixtures::uuid(),
        $win2,
        new PageRange(1, 3),
        0,
        new ArtifactRef('local', 'chunk-b', $hashB),
        new StructuredResult(StructuredDisposition::Accepted, $outB, []),
    );

    $stitched = (new ChunkStitcher)->stitch($plan, [$chunkB, $chunkA]);
    expect($stitched->rows)->toHaveCount(3)
        ->and($stitched->rows[1]->row->name)->toBe('Земляные работы (начало и продолжение)')
        ->and($stitched->reconciledBoundaries)->toBe(['page:1:line:0'])
        ->and($stitched->totals)->toHaveCount(2);

    $doc = CanonicalEstimateDocument::fromStitched(
        new StitchedEstimate($plan, $stitched->rows, $stitched->totals, $stitched->rowChunks, $stitched->totalChunks, $stitched->reconciledBoundaries, 'ЛСР-101', ['calc_method' => CalcMethod::BaseIndex->value, 'tax_regime' => TaxRegime::TransitionalVat20->value]),
        null,
        1,
    );
    $prov0 = json_decode((string) $doc->items[0]['columns']['analysis_provenance'], true, flags: JSON_THROW_ON_ERROR);
    $prov1 = json_decode((string) $doc->items[1]['columns']['analysis_provenance'], true, flags: JSON_THROW_ON_ERROR);
    $prov2 = json_decode((string) $doc->items[2]['columns']['analysis_provenance'], true, flags: JSON_THROW_ON_ERROR);
    expect($doc->header['estimate_number'])->toBe('ЛСР-101')
        ->and($doc->header['source_page_start'])->toBe(1)
        ->and($doc->header['source_page_end'])->toBe(3)
        ->and($doc->header['calc_method'])->toBe(CalcMethod::BaseIndex->value)
        ->and($doc->header['tax_regime'])->toBe(TaxRegime::TransitionalVat20->value)
        ->and($doc->header['total_amount'])->toBe('1350.00')
        ->and($prov0['reconciled_boundary'] ?? false)->toBeFalse()
        ->and($prov1['reconciled_boundary'] ?? false)->toBeTrue()
        ->and($prov2['reconciled_boundary'] ?? false)->toBeFalse();
});

test('WindowPlanner dense pages, CanonicalSchemaValidator limit, StructuredTaskValidator ordering, and AnalysisRepresentation', function (): void {
    resetTrack3Storage();
    $anchors = ['page:0' => 0, 'page:1' => 1];
    for ($i = 0; $i < 2500; $i++) {
        $anchors['page:0:line:'.$i] = 0;
        $anchors['page:1:line:'.$i] = 1;
    }
    [, , $run] = makeTrack3WindowRun(pageCount: 2, overlap: 1, anchors: $anchors);

    $densePlan = (new WindowPlanner)->plan($run, 1, new PageRange(0, 2), $anchors);
    expect($densePlan->windows)->toHaveCount(2)
        ->and($densePlan->windows[0]->range->start)->toBe(0)
        ->and($densePlan->windows[0]->range->end)->toBe(1)
        ->and($densePlan->windows[1]->range->start)->toBe(1)
        ->and($densePlan->windows[1]->range->end)->toBe(2);

    $schema = new CanonicalSchema([
        'type' => 'object',
        'properties' => ['blob' => ['type' => 'string']],
        'required' => ['blob'],
        'additionalProperties' => false,
    ]);
    $payloadOver1M = json_encode(['blob' => str_repeat('a', 1_100_000)], JSON_THROW_ON_ERROR);
    $schemaValidator = new CanonicalSchemaValidator;
    expect($schemaValidator->validate($payloadOver1M, $schema)->valid())->toBeFalse()
        ->and($schemaValidator->validate($payloadOver1M, $schema, CanonicalSchemaValidator::ATTACHED_MAX_BYTES)->valid())->toBeTrue();

    $task = AiFixtures::extractionTask(new RowRange(0, 1), 1, ['p0:r0' => 0]);
    $taskValidator = app(StructuredTaskValidator::class);
    expect($taskValidator->validate($task, '{"rows":[]}', 'MAX_TOKENS', unexpectedContent: true)->disposition)->toBe(StructuredDisposition::SplitRequired)
        ->and($taskValidator->validate($task, '{"rows":[]}', 'SAFETY', unexpectedContent: true)->disposition)->toBe(StructuredDisposition::Refusal)
        ->and($taskValidator->validate(
            new StructuredTask(
                FlatTotalNode::class,
                new PromptSnapshot('sys', 1),
                TaskPurpose::Rows,
                new class implements SemanticValidator
                {
                    public function errors(object $data): array
                    {
                        return [];
                    }
                },
                AiFixtures::schema(FlatTotalNode::class),
            ),
            '{}',
            'STOP',
        )->disposition)->toBe(StructuredDisposition::InvalidSchema);

    $clean = (new UntrustedDocumentSanitizer)->sanitize("Hello \x80\xFF world\x0C\n");
    expect(mb_check_encoding($clean, 'UTF-8'))->toBeTrue();

    $exact4096Lines = "[page:1]\n".implode("\n", array_map(static fn (int $n): string => "row {$n}", range(1, 4096)))."\n\x0C";
    $repStorage = app(AnalysisRepresentation::class);
    $coverageJson = json_encode([
        'unit' => 'page',
        'source_units' => 1,
        'covered' => [[0, 1]],
        'missing' => [],
        'pages' => [['page' => 1, 'status' => 'native_text']],
    ], JSON_THROW_ON_ERROR);
    $manifest = $repStorage->source($exact4096Lines, ContentHash::of($exact4096Lines), $coverageJson);
    expect($manifest->anchors)->toHaveCount(4097);

    [, , $run4096] = makeTrack3WindowRun(pageCount: 1, overlap: 1, anchors: $manifest->anchors);
    $snap4096 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run4096, 'pages:0:1', new PageRange(0, 1), 1, $manifest->anchors);
    expect($snap4096->sourceAnchors)->toHaveCount(4097);
});

test('sparse PostgresBulkInserter and manual platform_id=NULL reanalysis & LaunchCandidateAnalysisAction guard', function (): void {
    app(ProcessTransaction::class)->run(function (): void {
        DB::statement('CREATE TEMP TABLE tmp_bulk_sparse_align (label text, opt text, created_at timestamptz, updated_at timestamptz) ON COMMIT DROP');
        PostgresBulkInserter::bulkInsert(
            'tmp_bulk_sparse_align',
            ['label' => 'text', 'opt' => 'text'],
            [
                ['label' => 'first'],
                ['label' => 'second', 'opt' => 'present-on-2'],
            ],
        );
        $rows = DB::select('SELECT label, opt FROM tmp_bulk_sparse_align ORDER BY label');
        expect($rows[0]->label)->toBe('first')->and($rows[0]->opt)->toBeNull()
            ->and($rows[1]->label)->toBe('second')->and($rows[1]->opt)->toBe('present-on-2');
    });

    [$screeningWork, $lease, $run, $period] = PageRuntimeFixtures::work();
    $versionRow = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->first();
    $docId = (int) $versionRow->document_id;
    DB::table('prc_documents')->where('id', $docId)->update(['procurement_id' => null]);

    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $screeningHandler = app(ScreeningHandler::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    PageRuntimeFixtures::capture($lease, $run, $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($lease, $screeningHandler->execute($input, $contexts->open($lease)));
    $lease = FinalizeFixtures::running($screeningWork);
    $discovery = PageDiscoveryOutput::from(['pages' => array_map(
        static fn (int $page): array => ['page_index' => $page, 'estimate_ordinal' => 1], range(0, 3),
    ), 'ambiguous_pages' => []]);
    PageRuntimeFixtures::capture($lease, $run, $period, $discovery->toJson(), new PageRange(0, 4));
    $finalizer->finish($lease, $screeningHandler->execute($input, $contexts->open($lease)));
    $lease = FinalizeFixtures::running($screeningWork);
    $finalizer->finish($lease, $screeningHandler->execute($input, $contexts->open($lease)));

    // Mark created window work items as succeeded so run is eligible for manual reanalysis.
    DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->update(['state' => 'succeeded']);
    DB::table('prc_process_work')->whereIn('analysis_window_id', fn ($q) => $q->select('id')->from('prc_analysis_windows')->where('run_id', $run->id->value))->update(['state' => 'succeeded']);
    DB::table('prc_document_versions')->where('id', $run->documentVersionId)->update(['current_analysis_run_id' => $run->id->value]);

    $manualNullPlatform = new ReanalysisSource(1, 3, $screeningWork, null, 'manual');
    expect($manualNullPlatform->platformId)->toBeNull();

    $reanalysis = app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->rerunSourceLocked($run, LedgerFixtures::uuid()));
    expect($reanalysis)->not->toBeNull()
        ->and($reanalysis?->cohortKey)->toBe('manual');
});

test('LaunchCandidateAnalysisAction rejects missing basis plan before inserting candidate run and uses expectedAnalysisGeneration', function (): void {
    [$emptyBasis, $docId, $period] = PageRuntimeFixtures::prepared();
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($emptyBasis->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, TransportFixtures::profile(), 'key'),
        name: 'openai',
    );
    app(ProcessTransaction::class)->run(function () use ($emptyBasis, $docId): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$docId]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$emptyBasis->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($emptyBasis);
    });
    DB::table('prc_document_versions')->where('id', $emptyBasis->documentVersionId)->update(['published_analysis_run_id' => $emptyBasis->id->value]);
    DB::table('prc_analysis_runs')->where('id', $emptyBasis->id->value)->update([
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode('".str_repeat('a', 64)."', 'hex')"),
    ]);
    $runsBefore = DB::table('prc_analysis_runs')->count();
    $action = app(LaunchCandidateAnalysisAction::class);

    expect(fn () => $action->launch(new CandidateLaunchCommand(
        commandId: LedgerFixtures::uuid()->value,
        documentVersionId: $emptyBasis->documentVersionId,
        basisRunId: $emptyBasis->id->value,
        inputMode: AnalysisInputMode::WindowedStructured,
        targetRef: 'openai',
        actorId: null,
    )))->toThrow(InvalidArgumentException::class, 'непустой план окон');

    expect(DB::table('prc_analysis_runs')->count())->toBe($runsBefore);

    // When basis plan exists, candidate work gets basis version's analysis_generation (2) instead of head_generation (1).
    $sealedPlan = (new WindowPlanner)->plan($emptyBasis, 1, new PageRange(0, 4), $emptyBasis->source?->anchors ?? []);
    app(ProcessTransaction::class)->run(function () use ($emptyBasis, $sealedPlan): void {
        foreach ($sealedPlan->windows as $window) {
            app(AnalysisRepository::class)->storeWindowLocked($window);
        }
        app(AnalysisPlanRepository::class)->sealLocked($emptyBasis, [$sealedPlan]);
    });
    DB::table('prc_document_versions')->where('id', $emptyBasis->documentVersionId)->update(['analysis_generation' => 5]);
    $candidateRunId = $action->launch(new CandidateLaunchCommand(
        commandId: LedgerFixtures::uuid()->value,
        documentVersionId: $emptyBasis->documentVersionId,
        basisRunId: $emptyBasis->id->value,
        inputMode: AnalysisInputMode::WindowedStructured,
        targetRef: 'openai',
        actorId: null,
    ));
    $workRevisions = DB::table('prc_process_work')
        ->whereIn('analysis_window_id', fn ($q) => $q->select('id')->from('prc_analysis_windows')->where('run_id', $candidateRunId))
        ->pluck('input_revision')
        ->all();
    expect($workRevisions)->toBe([5, 5])
        ->and($emptyBasis->expectedDocumentHeadGeneration)->toBe(2);
});

test('EstimatePublisher multi-window stitching and ParseEstimateCommand live reservation id query', function (): void {
    resetTrack3Storage();
    $anchors = [
        'page:0' => 0,
        'page:0:line:0' => 0,
        'page:1' => 1,
        'page:1:line:0' => 1,
    ];
    [, , $run, $manifest] = makeTrack3WindowRun(pageCount: 2, overlap: 1, anchors: $anchors);
    $dom = DocumentStorageFixtures::domain();

    $w1 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:0:1', new PageRange(0, 1), 1, $manifest->anchorsFor(new PageRange(0, 1)));
    $w2 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:1:2', new PageRange(1, 2), 1, $manifest->anchorsFor(new PageRange(1, 2)));
    $plan = new AnalysisWindowPlan($run, 1, new PageRange(0, 2), [$w1, $w2]);
    $out1 = new PageExtractionOutput(
        [new AnchoredEstimateRow(1, 'page:0:line:0', 0, new EstimateRow(0, RowType::Item, 'Позиция 1', unit: 'шт', quantity: '1', unit_price_curr: '100', total_price_curr: '100.00'))],
        [],
        [0],
    );
    $out2 = new PageExtractionOutput(
        [new AnchoredEstimateRow(1, 'page:1:line:0', 1, new EstimateRow(100000, RowType::Item, 'Позиция 2', unit: 'шт', quantity: '2', unit_price_curr: '50', total_price_curr: '100.00'))],
        [],
        [1],
    );
    $art1 = DocumentStorageFixtures::upload(CanonicalJson::encode($out1->toArray()), $dom);
    $art2 = DocumentStorageFixtures::upload(CanonicalJson::encode($out2->toArray()), $dom);
    foreach ([$art1, $art2] as $art) {
        DB::statement(
            "INSERT INTO prc_document_blobs (id, storage_domain_id, content_hash, disk, object_key, size_bytes, verified_at)
             VALUES (?::uuid, ?::uuid, decode(?, 'hex'), ?, ?, ?, clock_timestamp())",
            [LedgerFixtures::uuid()->value, $art->reservation->domainId->value, $art->hash->hex, $art->reservation->disk, $art->reservation->objectKey(), max(1, $art->sizeBytes)],
        );
    }

    app(ProcessTransaction::class)->run(function () use ($run, $plan, $w1, $w2, $out1, $out2, $art1, $art2): void {
        DB::select('SELECT id FROM prc_documents WHERE id=(SELECT document_id FROM prc_document_versions WHERE id=?) FOR UPDATE', [$run->documentVersionId]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        app(AnalysisRepository::class)->storeWindowLocked($w1);
        app(AnalysisRepository::class)->storeWindowLocked($w2);
        app(AnalysisPlanRepository::class)->sealLocked($run, [$plan]);
        $chunks = app(ChunkRepository::class);
        $ref1 = new ArtifactRef($art1->reservation->disk, $art1->reservation->objectKey(), $art1->hash);
        $ref2 = new ArtifactRef($art2->reservation->disk, $art2->reservation->objectKey(), $art2->hash);
        $chunks->storeLocked(new ValidatedChunk(LedgerFixtures::uuid(), $w1, new PageRange(0, 1), 0, $ref1, new StructuredResult(StructuredDisposition::Accepted, $out1, [])));
        $chunks->storeLocked(new ValidatedChunk(LedgerFixtures::uuid(), $w2, new PageRange(1, 2), 0, $ref2, new StructuredResult(StructuredDisposition::Accepted, $out2, [])));
    });
    $publication = app(EstimatePublisher::class)->estimates(new PublicationInput($run->id, $run->recipe->hash, $run->generation));
    expect($publication)->toHaveCount(1)
        ->and($publication[0]->rows)->toHaveCount(2);

    expect(Schema::hasColumn('llm_budget_reservations', 'id'))->toBeTrue()
        ->and(Schema::hasColumn('llm_budget_reservations', 'physical_call_id'))->toBeFalse();
});

test('130-page attached qpdf dispatch, screening preview never suppresses PDF upload, account/model-scoped interactions, and multi-poll PROCESSING->ACTIVE', function (): void {
    // 1. 130-page attached/qpdf dispatch via ScreeningFinalizer + AttachedDocumentExtractionHandler
    PermitFixtures::clean();
    $pdf130 = makeTrack3MinimalPdf(130);
    $geminiAttachedBase = new PinnedLlmContext(
        provider: 'gemini',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'catalog/2',
        options: ['max_output_tokens' => 4096],
        thinking: ['level' => 'LOW'],
    );
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($geminiAttachedBase);

    // Replace document blob with real 130-page PDF and 130-page representation
    $domain = DocumentStorageFixtures::domain(capacity: 10_000_000);
    $pdfUpload = DocumentStorageFixtures::upload($pdf130, $domain);
    $pages130Text = implode("\n", array_map(static fn (int $p): string => "[page:{$p}]\nСтрока {$p}", range(1, 130)))."\n";
    $repUpload = DocumentStorageFixtures::upload($pages130Text, $domain);
    $coverage130 = new RepresentationCoverage(
        CoverageUnit::Page,
        130,
        [new DocumentRange(0, 130)],
        [],
        array_map(static fn (int $p): PreparePage => new PreparePage($p, PageTextStatus::NativeText), range(1, 130)),
        'complete',
    );
    $source130 = (new AnalysisRepresentation)->source($pages130Text, $repUpload->hash, $coverage130->json());
    $versionRow = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->sole();
    $revision130 = DocumentStorageFixtures::observe(new DocumentHead((int) $versionRow->document_id, 2, $run->documentVersionId), $pdfUpload);
    $rep130Id = app(ProcessTransaction::class)->run(function () use ($domain, $revision130, $repUpload, $run, $coverage130): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $revision130->head,
            $repUpload,
            $run->recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage130,
            pageCount: 130,
        );
    });
    $run130 = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $revision130->id, $rep130Id, $repUpload->hash, $run->recipe, 1, $revision130->head->generation, 2, '130p-attached', source: $source130);
    $work130 = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($run130, $versionRow, $work130): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$versionRow->document_id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run130->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run130);
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $work130,
            input: new ScreeningInput($run130->documentVersionId, $run130->representationHash, $run130->recipe->hash),
            inputRevision: $run130->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    $lease130 = FinalizeFixtures::running($work130);
    Provider::query()->where('code', 'gemini')->first() ?? ProviderFactory::new()->create(['code' => 'gemini', 'is_active' => true]);
    $screeningRaw = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.96,
        'summary' => 'Крупная 130-страничная смета',
        'estimate_cardinality' => 'single',
        'tags' => [],
        'complexity_tier' => 'high',
        'complexity_signals' => [
            'has_two_level_pricing' => true,
            'has_multi_row_headers' => true,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => true,
            'estimated_positions_bucket' => 'large',
        ],
        'estimate_subtype' => 'lsr_bim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => null,
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease130, $run130, $period, $screeningRaw);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $screeningHandler = app(ScreeningHandler::class);
    $input130 = new ScreeningInput($run130->documentVersionId, $run130->representationHash, $run130->recipe->hash);
    $finalizer->finish($lease130, $screeningHandler->execute($input130, $contexts->open($lease130)));

    $lease130 = FinalizeFixtures::running($work130);
    $discovery130 = new PageDiscoveryOutput(
        pages: array_map(static fn (int $p): DiscoveredPage => new DiscoveredPage($p, 1), range(0, 129)),
        ambiguous_pages: [],
    );
    PageRuntimeFixtures::capture($lease130, $run130, $period, $discovery130->toJson(), new PageRange(0, 130));
    $finalizer->finish($lease130, $screeningHandler->execute($input130, $contexts->open($lease130)));

    // Set up AgentHub attached context for ScreeningFinalizer successor dispatch
    $hubWire = new WireFixture;
    try {
        AgentHubFixtures::install($hubWire);
        $catalog130 = AgentHubFixtures::catalog();
        $catalog130['targets'][0]['capabilities']['raw_pdf_vision'] = true;
        AgentHubFixtures::json($hubWire, '/v1/catalog', $catalog130);
        app(AgentHubCatalogSynchronizer::class)->sync();
        $hubModel = LlmModel::query()->where('model_key', 'fixture-model')->sole();
        LlmRoutingPolicy::query()->create([
            'scope_key' => 'any',
            'purpose' => 'rows',
            'complexity_tier' => 'high',
            'priority' => -10,
            'model_id' => $hubModel->id,
            'preferred_execution_via' => 'agenthub_cli',
            'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
            'max_output_tokens' => null,
            'effort' => 'high',
            'is_active' => true,
        ]);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', '130p attached');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $lease130 = FinalizeFixtures::running($work130);
        $stageOut = $screeningHandler->execute($input130, $contexts->open($lease130));
        $finRes = $finalizer->finish($lease130, $stageOut);
        expect($stageOut)->toBeInstanceOf(StageSucceeded::class)
            ->and($finRes->status->value)->toBe('applied')
            ->and(app(AnalysisRequestRepository::class)->effectiveInputMode($run130))->toBe(AnalysisInputMode::AttachedDocumentDialogue);

        $attachedRows = DB::table('prc_process_work')->where('analysis_run_id', $run130->id->value)->where('stage', 'extraction')->get();
        expect($attachedRows)->toHaveCount(8);
        $codec = app(ProcessPayloadCodec::class);
        $inputs = [];
        foreach ($attachedRows as $row) {
            $decodedInput = $codec->decodeInput(new VersionedPayload($row->input_payload, (int) $row->input_schema_version));
            expect($decodedInput)->toBeInstanceOf(DocumentExtractionInput::class);
            $inputs[$decodedInput->sliceIndex] = $decodedInput;
        }
        // Планировщик вложений ограничивает каждый файл 20 страницами, включая две страницы контекста.
        ksort($inputs);
        expect(array_keys($inputs))->toBe(range(0, 7));
        $nextPage = 1;
        foreach ($inputs as $index => $input) {
            $lead = $index === 0 ? 0 : 2;
            $lastPage = min(130, $nextPage + 19 - $lead);
            expect($input->targetStartPage)->toBe($nextPage)
                ->and($input->targetEndPage)->toBe($lastPage)
                ->and($input->sliceStartPage)->toBe($nextPage - $lead)
                ->and($input->sliceEndPage)->toBe($lastPage)
                ->and($input->contextLeadPages)->toBe($lead);
            $nextPage = $lastPage + 1;
        }
        expect($nextPage)->toBe(131);

        // Второй файл содержит 19..38, для извлечения предназначены 21..38.
        $tmp130 = sys_get_temp_dir().'/slice_size_check_'.bin2hex(random_bytes(4)).'.pdf';
        file_put_contents($tmp130, $pdf130);
        $probeSlicePath = (new PdfPageSlicer)->sliceRange($tmp130, 19, 38);
        $expectedSliceBytes = filesize($probeSlicePath);
        @unlink($probeSlicePath);
        @unlink($tmp130);
        expect($expectedSliceBytes)->toBeInt()->toBeGreaterThan(0);

        $hubWire->respond('/v1/files', json_encode([
            'id' => AgentHubFixtures::FILE,
            'bytes' => $expectedSliceBytes,
            'filename' => 'document_slice_1.pdf',
        ], JSON_THROW_ON_ERROR), 201, ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);
        $hubWire->respond('/v1/jobs', json_encode(['job_id' => AgentHubFixtures::JOB, 'status' => 'queued'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);
        $slice1Row = $attachedRows->first(function (object $r) use ($codec): bool {
            $inp = $codec->decodeInput(new VersionedPayload($r->input_payload, (int) $r->input_schema_version));

            return $inp instanceof DocumentExtractionInput && $inp->sliceIndex === 1;
        });
        $slice1Work = new WorkId(new ProcessUuid($slice1Row->id));
        $slice1Lease = FinalizeFixtures::running($slice1Work);
        $slice1Outcome = app(AttachedDocumentExtractionHandler::class)->execute($inputs[1], $contexts->open($slice1Lease));
        expect($slice1Outcome)->toBeInstanceOf(StageDeferred::class);

        $sliceReceipts = collect($hubWire->receipts());
        $fileReceipt = $sliceReceipts->firstWhere('path', '/v1/files');
        $jobReceipt = $sliceReceipts->firstWhere('path', '/v1/jobs');
        expect($fileReceipt)->not->toBeNull()
            ->and($jobReceipt)->not->toBeNull();
        $jobSubmit = json_decode(base64_decode($jobReceipt['body_base64'], true), true, flags: JSON_THROW_ON_ERROR);
        expect($jobSubmit['messages'][1]['content'])->toContain('19..38')
            ->and($jobSubmit['messages'][1]['content'])->toContain('21..38');
    } finally {
        $hubWire->stop();
        PermitFixtures::clean();
    }

    // 2. Account/model-scoped interaction IDs and non-leakage across accounts/models/works
    $reqRepo = app(AnalysisRequestRepository::class);
    $workA = new WorkId(LedgerFixtures::uuid());
    $workB = new WorkId(LedgerFixtures::uuid());
    $reqRepo->storeInteractionId($run->id, 'int_acctA_m1_disc', account: 'acct-A', model: 'gemini-4-hydrogen', documentBearing: true, scopeOverride: 'discovery');
    $reqRepo->storeInteractionId($run->id, 'int_acctB_m1_workA', account: 'acct-B', model: 'gemini-4-hydrogen', workId: $workA, predecessorId: 'int_acctA_m1_disc', documentBearing: true);

    expect($reqRepo->interactionId($run->id, 'acct-A', 'gemini-4-hydrogen'))->toBe('int_acctA_m1_disc')
        ->and($reqRepo->interactionId($run->id, 'acct-B', 'gemini-4-hydrogen'))->toBeNull()
        ->and($reqRepo->interactionId($run->id, 'acct-A', 'gemini-4-other'))->toBeNull()
        ->and($reqRepo->interactionId($run->id, 'acct-B', 'gemini-4-hydrogen', $workA))->toBe('int_acctB_m1_workA')
        ->and($reqRepo->interactionId($run->id, 'acct-B', 'gemini-4-hydrogen', $workB))->toBeNull();

    // Screening interactions never become predecessors
    $reqRepo->storeInteractionId($run->id, 'int_screening_never', account: 'acct-C', model: 'gemini-4-hydrogen', documentBearing: true, scopeOverride: 'screening');
    expect($reqRepo->interactionId($run->id, 'acct-C', 'gemini-4-hydrogen'))->toBeNull();

    // 3. Multi-poll Gemini PROCESSING -> PROCESSING -> ACTIVE + screening preview never suppresses PDF upload
    app()->instance(StageRegistry::class, new StageRegistry);
    $gemContext = new PinnedLlmContext('gemini', 'fixture-account', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 32_768, 'api_surface' => 'interactions'], ['level' => 'LOW']);
    [$workGem, $leaseGem, $runGem, $periodGem] = PageRuntimeFixtures::work($gemContext);
    // Store valid PDF bytes on version so requirePdfMagic passes
    $domGem = DocumentStorageFixtures::domain();
    $realPdfUpload = DocumentStorageFixtures::upload(makeTrack3MinimalPdf(1), $domGem);
    $gemVer = DB::table('prc_document_versions')->where('id', $runGem->documentVersionId)->sole();
    DB::table('prc_document_blobs')->where('id', $gemVer->blob_id)->update([
        'disk' => $realPdfUpload->reservation->disk,
        'object_key' => $realPdfUpload->reservation->objectKey(),
        'content_hash' => DB::raw("decode('{$realPdfUpload->hash->hex}', 'hex')"),
        'size_bytes' => $realPdfUpload->sizeBytes,
    ]);
    $reqRepo->storeDocumentRoutingInputs($runGem->documentVersionId, new TargetSelectionRequest('estimate', TaskPurpose::Discovery, ComplexityTier::Medium, requiresRawPdfVision: true, pageCount: 1));
    Provider::query()->where('code', 'gemini')->first() ?? ProviderFactory::new()->create(['code' => 'gemini', 'is_active' => true]);
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);

    $gemWire = new WireFixture;
    try {
        $gemOrigin = CanonicalOrigin::fromUrl($gemWire->url('/')->reveal())->value();
        $gemProfile = TransportFixtures::profile(['total_seconds' => 4]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('gemini'), [
            new SourceTargetDefinition('provider:gemini:poll', 'provider', CanonicalOrigin::fromUrl($gemOrigin), [$gemProfile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        ProxymaProviderFixtures::installTarget((string) DB::table('prc_source_targets')->where('provider_key', 'gemini')->soleValue('id'), $gemOrigin, providerCode: 'gemini');

        $gemWire->respond('/upload/v1/files', json_encode([
            'file' => ['name' => 'files/gem-poll-01', 'uri' => 'https://generativelanguage.googleapis.com/v1/files/gem-poll-01', 'mimeType' => 'application/pdf', 'state' => 'PROCESSING', 'expirationTime' => gmdate('c', time() + 86400)],
        ], JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json'], method: 'POST');
        $gemWire->respond('/v1/files/gem-poll-01', json_encode([
            'name' => 'files/gem-poll-01', 'uri' => 'https://generativelanguage.googleapis.com/v1/files/gem-poll-01', 'mimeType' => 'application/pdf', 'state' => 'PROCESSING', 'expirationTime' => gmdate('c', time() + 86400),
        ], JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json'], method: 'GET');
        $gemWire->respond('/v1/files/gem-poll-01', json_encode([
            'name' => 'files/gem-poll-01', 'uri' => 'https://generativelanguage.googleapis.com/v1/files/gem-poll-01', 'mimeType' => 'application/pdf', 'state' => 'ACTIVE', 'expirationTime' => gmdate('c', time() + 86400),
        ], JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json'], method: 'GET');

        $gemExec = $contexts->open($leaseGem);
        $gemConn = new AnalysisProviderConnection($gemContext, $gemOrigin, FinancialFixtures::pricing(), $periodGem, $gemProfile, 'test-gem-poll-key', $gemWire->policy());
        $gen = app(AnalysisGeneration::class);

        // Even when screening preview exists, raw PDF upload still fires and polls PROCESSING -> PROCESSING -> ACTIVE
        expect((new ScreeningPreviewBuilder(app(AnalysisRepresentation::class)))->buildForRun($runGem, $gemExec))->not->toBe('')
            ->and(fn () => $gen->prepareGeminiAssets($runGem, $gemContext, $gemExec, $gemConn, requirePdfMagic: true))
            ->toThrow(OperationDenied::class, 'provider_file_processing');

        expect(fn () => $gen->prepareGeminiAssets($runGem, $gemContext, $gemExec, $gemConn, requirePdfMagic: true))
            ->toThrow(OperationDenied::class, 'provider_file_processing');

        $activeAsset = $gen->prepareGeminiAssets($runGem, $gemContext, $gemExec, $gemConn, requirePdfMagic: true);
        expect($activeAsset)->toBeInstanceOf(ProviderFileAsset::class)
            ->and($activeAsset?->state)->toBe('ACTIVE')
            ->and($gemWire->receipts())->toHaveCount(3);
    } finally {
        $gemWire->stop();
    }
});

test('fail-closed raw vision, heartbeat qpdf deadline, multimodal reservations, OpenAI breakpoints, WindowPlanner, stitcher conflict/passport/totals, total_amount guard, 16 MiB result, Opis O(1) cache', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);

    // 6. Fail-closed missing raw vision (missing/non-PDF blob throws OperationDenied instead of text fallback)
    $oaiVisionCtx = new PinnedLlmContext('openai', 'fixture-account', 'v1', 'gpt-6-luna', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    [$workVis, $leaseVis, $runVis, $periodVis] = PageRuntimeFixtures::work($oaiVisionCtx);
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    app(AnalysisRequestRepository::class)->storeDocumentRoutingInputs($runVis->documentVersionId, new TargetSelectionRequest('estimate', TaskPurpose::Discovery, ComplexityTier::Medium, requiresRawPdfVision: true, pageCount: 1));
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($oaiVisionCtx, 'https://api.openai.com', FinancialFixtures::pricing(), $periodVis, TransportFixtures::profile(), 'key'),
        name: 'oai-vision-fail-closed',
    );
    $snapDiscovery = $runVis->recipe->tasks->task(TaskPurpose::Discovery);
    $taskDiscovery = new StructuredTask(PageDiscoveryOutput::class, $snapDiscovery->prompt, TaskPurpose::Discovery, new DiscoverySemanticValidator(new PageRange(0, 4)), $snapDiscovery->schema);
    expect(fn () => app(AnalysisGeneration::class)->discoveryReceipt($runVis, new PageRange(0, 4), 0, $taskDiscovery, app(ExecutionContextFactory::class)->open($leaseVis)))
        ->toThrow(OperationDenied::class, 'raw_pdf_vision_source_unavailable');

    // 7. Streaming heartbeat-bounded qpdf rejects exhausted execution slice
    $clock = new class implements ProcessClock
    {
        public function dbNow(): DbInstant
        {
            return new DbInstant(new DateTimeImmutable);
        }

        public function monotonicNs(): int
        {
            return Monotonic::nanoseconds();
        }

        public function sleep(Duration $duration): void {}
    };
    $keeper = new class implements LeaseKeeper
    {
        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            return LeaseRenewal::renewed(new DbInstant(new DateTimeImmutable('+60 seconds')));
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            throw new LogicException('unused');
        }
    };
    $exhaustedCtx = new ExecutionContext(
        $leaseVis,
        $keeper,
        $clock,
        slice: new Duration(500),
        leaseDuration: Duration::seconds(60),
        heartbeatInterval: new Duration(100),
        finalizationReserve: Duration::seconds(30),
        leaseSafety: Duration::seconds(30),
    );
    $tmpPdf = sys_get_temp_dir().'/exhausted_slice_'.bin2hex(random_bytes(4)).'.pdf';
    file_put_contents($tmpPdf, makeTrack3MinimalPdf(2));
    try {
        expect(fn () => app(PdfPageSlicer::class)->pageCount($tmpPdf, execution: $exhaustedCtx))
            ->toThrow(PipelineDeadlineExceeded::class);
    } finally {
        @unlink($tmpPdf);
    }

    // 8. Multimodal reservations: tightenCatalogPricing inflates inputMaxTokens for inline/file PDFs and previousInteractionId
    $basePricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 8_192, 4_096, 4_096, true, 1_000_000, 5_000_000, 5_000_000, 0, 0, 0, 0, 'catalog:gpt-6-luna', '2027-12-31T23:59:59Z');
    $schemaCompiled = (new ProviderSchemaCompiler)->compile(new CanonicalSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false]));
    $inlinePdf = new InlineFileAttachment('slice.pdf', 'application/pdf', base64_encode(str_repeat('%PDF', 1024)), 'high');
    $genWithInline = new ProviderGenerationInput(new PromptSnapshot('sys', 1), 'user', $schemaCompiled, inlineFiles: [$inlinePdf]);
    $tightenMethod = new ReflectionMethod(AnalysisGeneration::class, 'tightenCatalogPricing');
    /** @var PricingSnapshot $tightened */
    $tightened = $tightenMethod->invoke(app(AnalysisGeneration::class), $basePricing, 'sys', 'user', $genWithInline, 'openai', new PageRange(0, 5), 'int_prev_01', 12_000);
    // 5 pages * 3000 = 15000 + 12000 inherited + textBound (>= 4096) => strictly > 30000
    expect($tightened->inputMaxTokens)->toBeGreaterThan(30_000);

    // 9. OpenAI prompt_cache_breakpoints in the routing price snapshot.
    app(LlmCatalogSeeder::class)->run();
    $oaiProvider = Provider::query()->where('code', 'openai')->sole();
    $accountNoBp = LlmAccount::query()->create([
        'provider_id' => $oaiProvider->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-bp-check',
        'credential_key' => 'openai',
        'budget_account_id' => 'oai-bp-check',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $modelNoBp = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $policyBp = new LlmRoutingPolicy(['purpose' => 'extraction', 'complexity_tier' => 'medium', 'input_mode' => 'windowed_structured', 'max_output_tokens' => 4096]);
    $targetNoBp = new ExecutionTarget([
        'account_id' => $accountNoBp->id,
        'model_id' => $modelNoBp->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'openai',
        'availability' => 'ready',
        'capabilities_override' => ['prompt_cache_ttls' => ['30m', '12h'], 'prompt_cache_breakpoints' => false],
        'pricing_override' => ['currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 5_000_000, 'cache_write_30m_per_1m' => 1_250_000],
    ]);
    $targetNoBp->setRelation('account', $accountNoBp->setRelation('provider', $oaiProvider));
    $targetNoBp->setRelation('model', $modelNoBp);
    $pricingFactory = app(PricingSnapshotFactory::class);
    $selReq = new TargetSelectionRequest('estimate', TaskPurpose::Rows, ComplexityTier::Medium, expectedPrefixReuses: 4);
    /** @var array{0: PricingSnapshot, 1: string, 2: string} $noBpResult */
    $noBpResult = $pricingFactory->build($selReq, $policyBp, $targetNoBp, $accountNoBp, $modelNoBp, $targetNoBp->effectiveCapabilities(), [], [], CarbonImmutable::now('UTC'));
    expect($noBpResult[0]->plannedCacheTtl)->toBe('none');

    $targetWithBp = clone $targetNoBp;
    $targetWithBp->capabilities_override = ['prompt_cache_ttls' => ['30m', '12h'], 'prompt_cache_breakpoints' => true];
    /** @var array{0: PricingSnapshot, 1: string, 2: string} $withBpResult */
    $withBpResult = $pricingFactory->build($selReq, $policyBp, $targetWithBp, $accountNoBp, $modelNoBp, $targetWithBp->effectiveCapabilities(), [], [], CarbonImmutable::now('UTC'));
    expect($withBpResult[0]->plannedCacheTtl)->toBe('30m');

    // 10. Disjoint WindowPlanner on PageRange even when coverage->overlap > 0
    $anchors5 = [];
    for ($p = 0; $p < 5; $p++) {
        $anchors5['page:'.$p] = $p;
        $anchors5['page:'.$p.':line:0'] = $p;
    }
    $ctxDisjoint = new PinnedLlmContext('openai', 'acct-disj', 'v1', 'gpt-6-luna', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $recipeDisjoint = (new AnalysisRecipeFactory)->make(ContentHash::of('prep-disjoint'), $ctxDisjoint, new CoverageStrategy(2, 1));
    $runDisjoint = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $runVis->documentVersionId, $runVis->representationId, $runVis->representationHash, $recipeDisjoint, 1, $runVis->expectedDocumentHeadGeneration, 2, 'disjoint', source: new PageSourceManifest($runVis->representationHash, 5, $anchors5, []));
    $disjointPlan = (new WindowPlanner)->plan($runDisjoint, 1, new PageRange(0, 5), $anchors5);
    expect($disjointPlan->windows)->toHaveCount(3)
        ->and([$disjointPlan->windows[0]->range->start, $disjointPlan->windows[0]->range->end])->toBe([0, 2])
        ->and([$disjointPlan->windows[1]->range->start, $disjointPlan->windows[1]->range->end])->toBe([2, 4])
        ->and([$disjointPlan->windows[2]->range->start, $disjointPlan->windows[2]->range->end])->toBe([4, 5]);

    // 11. ChunkStitcher: conflict review (estimate_number / passport conflict), distinct-page subtotals, passport propagation, and CanonicalEstimateDocument total_amount guard
    $recipeStitch = (new AnalysisRecipeFactory)->make(ContentHash::of('prep-stitch'), $ctxDisjoint, new CoverageStrategy(3, 1));
    $runStitch = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $runVis->documentVersionId, $runVis->representationId, $runVis->representationHash, $recipeStitch, 1, $runVis->expectedDocumentHeadGeneration, 2, 'stitch', source: new PageSourceManifest($runVis->representationHash, 5, $anchors5, []));
    $wA = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $runStitch, 'pages:0:2', new PageRange(0, 2), 1, $runStitch->source->anchorsFor(new PageRange(0, 2)));
    $wB = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $runStitch, 'pages:2:5', new PageRange(2, 5), 1, $runStitch->source->anchorsFor(new PageRange(2, 5)));
    $stitchPlan = new AnalysisWindowPlan($runStitch, 1, new PageRange(0, 5), [$wA, $wB]);
    $r0 = new AnchoredEstimateRow(1, 'page:0:line:0', 0, new EstimateRow(0, RowType::Item, 'Позиция 1', unit: 'шт', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00'));
    $r1 = new AnchoredEstimateRow(1, 'page:2:line:0', 2, new EstimateRow(200_000, RowType::Item, 'Позиция 2', unit: 'шт', quantity: '1', unit_price_curr: '200.00', total_price_curr: '200.00'));

    // Conflict on estimate_number -> PublicationBlocked('chunk_conflict')
    $outNum1 = new PageExtractionOutputV2([$r0], [], [0, 1], estimate_number: 'ЛСР-1');
    $outNum2 = new PageExtractionOutputV2([$r1], [], [2, 3, 4], estimate_number: 'ЛСР-2');
    $cNum1 = new ValidatedChunk(LedgerFixtures::uuid(), $wA, new PageRange(0, 2), 0, new ArtifactRef('local', 'k1', ContentHash::of(CanonicalJson::encode($outNum1->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $outNum1));
    $cNum2 = new ValidatedChunk(LedgerFixtures::uuid(), $wB, new PageRange(2, 5), 0, new ArtifactRef('local', 'k2', ContentHash::of(CanonicalJson::encode($outNum2->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $outNum2));
    expect(fn () => (new ChunkStitcher)->stitch($stitchPlan, [$cNum1, $cNum2]))->toThrow(PublicationBlocked::class, 'chunk_conflict');

    // Distinct-page subtotals sharing node_id 'sub' + passport propagation across windows
    $pass1 = new EstimatePassport(address: 'г. Москва, ул. Ленина, 1', generator: 'Гранд-Смета');
    $pass2 = new EstimatePassport(tax_regime: TaxRegime::TransitionalVat20);
    $sub1 = new FlatTotalNode(1, 'sub', null, 'page:1:line:0', 'Итого по разделу', '100.00', TotalKind::SubtotalNoVat, chapter_number: 1);
    $sub2 = new FlatTotalNode(1, 'sub', null, 'page:3:line:0', 'Итого по разделу', '200.00', TotalKind::SubtotalNoVat, chapter_number: 2);
    $outOk1 = new PageExtractionOutputV2([$r0], [$sub1], [0, 1], estimate_number: 'ЛСР-ОК', passport: $pass1);
    $outOk2 = new PageExtractionOutputV2([$r1], [$sub2], [2, 3, 4], estimate_number: 'ЛСР-ОК', passport: $pass2);
    $cOk1 = new ValidatedChunk(LedgerFixtures::uuid(), $wA, new PageRange(0, 2), 0, new ArtifactRef('local', 'k3', ContentHash::of(CanonicalJson::encode($outOk1->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $outOk1));
    $cOk2 = new ValidatedChunk(LedgerFixtures::uuid(), $wB, new PageRange(2, 5), 0, new ArtifactRef('local', 'k4', ContentHash::of(CanonicalJson::encode($outOk2->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $outOk2));
    $stitchedOk = (new ChunkStitcher)->stitch($stitchPlan, [$cOk1, $cOk2]);
    expect($stitchedOk->totals)->toHaveCount(2)
        ->and($stitchedOk->totals[1]->node_id)->toBe('sub@p3')
        ->and($stitchedOk->passport['address'])->toBe('г. Москва, ул. Ленина, 1')
        ->and($stitchedOk->passport['generator'])->toBe('Гранд-Смета')
        ->and($stitchedOk->passport['tax_regime'])->toBe(TaxRegime::TransitionalVat20->value);

    // CanonicalEstimateDocument::total_amount guard: chapter-level subtotals must NOT leak into header['total_amount']
    $docGuard = CanonicalEstimateDocument::fromStitched($stitchedOk, null, 1);
    expect($docGuard->header['total_amount'])->toBeNull();

    // 12. 16 MiB attached result support (AgentHubNetwork profile + ReceiptStore + CanonicalSchemaValidator)
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default' => [
            'origin' => 'https://hub.test',
            'budget_account' => 'acct',
            'credential_key' => 'agenthub_default',
            'request_timeout_seconds' => 30,
            'poll_interval_seconds' => 5,
            'max_wait_seconds' => 540,
            'max_upload_bytes' => 52_428_800,
        ],
        'llm.credentials.agenthub_default' => 'token',
    ]);
    $hubConn = AgeltoAgentHubConnection::configured('default');
    expect(AgentHubNetwork::profile($hubConn)->maxEntityBytes)->toBeGreaterThanOrEqual(20_971_520);
    $largePayload = json_encode([
        'estimates' => [[
            'ordinal' => 1,
            'estimate_number' => null,
            'currency' => 'RUB',
            'source_sheet_name' => null,
            'source_row_start' => null,
            'source_row_end' => null,
            'source_page_start' => 1,
            'source_page_end' => 1,
            'total_amount' => null,
            'passport' => [
                'estimate_type' => 'local_estimate',
                'reference' => null,
                'target' => null,
                'form_variant' => null,
                'calc_method' => null,
                'tax_regime' => null,
                'vat_rate' => null,
                'input_vat_compensation_amount' => null,
                'base_year' => null,
                'price_level' => null,
                'regulatory_base' => null,
                'regulatory_amendments' => null,
                'frsn_date' => null,
                'index_letter' => null,
                'estimate_guid' => null,
                'object_name' => null,
                'address' => null,
                'software' => null,
                'document_number' => null,
                'document_date' => null,
                'period_start' => null,
                'period_end' => null,
                'contract_number' => null,
                'contract_date' => null,
                'labor_hours_workers' => null,
                'labor_hours_machinists' => null,
                'unit_scale_rub' => 1,
                'rows_expected' => 1,
            ],
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'item',
                'source_position_number' => null,
                'code' => null,
                'name' => str_repeat('А', 2_000_000),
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
                'source_location' => 'p1',
                'resources' => [],
            ]],
            'totals' => [],
        ]],
    ], JSON_THROW_ON_ERROR);
    expect(strlen($largePayload))->toBeGreaterThan(1_048_576)
        ->and((new CanonicalSchemaValidator)->validate($largePayload, AttachedEstimateContract::schema(), CanonicalSchemaValidator::ATTACHED_MAX_BYTES)->valid())->toBeTrue();

    // Verify ReceiptStore accepts >16 MiB AgentHub terminal receipt body (wrapping 16 MiB result string)
    $agentHubDummyCall = new ProviderCall(
        new AuthorizedProviderOperation('op-l', 'op-p', 1, 'tok', 'a', 1, 'op-res'),
        OperationPurpose::Generate,
        str_repeat('a', 64),
        str_repeat('b', 64),
        new PinnedLlmContext('agenthub', 'acct', 'v1', 'fixture-model', 'agenthub/1', ['connection_id' => 'default', 'failover_policy' => 'none'], []),
        'USD',
        'period-1',
        '0.00',
        'pending',
        true,
        'rec-1',
        'local',
        'receipts/rec-1.json',
        null,
        null,
        null,
    );
    $maxBytesMethod = new ReflectionMethod(ReceiptStore::class, 'maxBodyBytesFor');
    expect($maxBytesMethod->invoke(app(ReceiptStore::class), $agentHubDummyCall))->toBe(37_748_736)
        ->toBeGreaterThan(ReceiptStore::MAX_BYTES);

    // 13. Opis O(1) bounded compiledSchemas cache in CanonicalSchemaValidator
    $opisValidator = new CanonicalSchemaValidator;
    $simpleSchema = new CanonicalSchema(['type' => 'object', 'properties' => ['x' => ['type' => 'integer']], 'required' => ['x'], 'additionalProperties' => false]);
    $opisValidator->validate('{"x":1}', $simpleSchema);
    $opisValidator->validate('{"x":2}', $simpleSchema);
    $cacheProp = new ReflectionProperty(CanonicalSchemaValidator::class, 'compiledSchemas');
    /** @var array<string, mixed> $cachedMap */
    $cachedMap = $cacheProp->getValue($opisValidator);
    expect($cachedMap)->toHaveCount(1)
        ->and(array_key_exists($simpleSchema->hash, $cachedMap))->toBeTrue();
});

test('AnalysisDocumentResultRepository isolates slice estimate_ordinal, deduplicates by source_location, validates totals post-merge, and keeps order-invariant provenance', function (): void {
    PageRuntimeFixtures::prepared();
    [, , $baseRun] = makeTrack3WindowRun(pageCount: 150);
    Provider::query()->where('code', 'openai')->first() ?? ProviderFactory::new()->create(['code' => 'openai', 'is_active' => true]);
    $policies = app(ReceiptPolicies::class);
    $prevOpenAiPolicy = $policies->for('openai');
    $policies->register('openai', new FinancialFixtures);
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount($baseRun->recipe->llm->account, 'USD', 1, null, 'fixture', 'track3');
    $period = $finance->openPeriod($baseRun->recipe->llm->account, 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    try {

        $seedAttachedSliceRun = function (int $sliceCount, array $ordinals) use ($baseRun, $period): array {
            $doc = DocumentStorageFixtures::document();
            $domain = DocumentStorageFixtures::domain();
            $source = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload('%PDF-1.7 slice', $domain));
            $rep = DocumentStorageFixtures::upload('rep', $domain);
            $repId = app(ProcessTransaction::class)->run(function () use ($source, $rep, $baseRun, $domain): int {
                app(StorageCapacityRepository::class)->lockDomains([$domain]);

                return app(DocumentRepresentationRepository::class)->storeLocked(
                    $source->head,
                    $rep,
                    $baseRun->recipe->preparationHash,
                    RepresentationKind::Text,
                    'complete',
                    'fixture/1',
                    'text/plain',
                    new RepresentationCoverage(CoverageUnit::Page, 150, [new DocumentRange(0, 150)], []),
                );
            });
            $attachedRecipe = new AnalysisRecipe(
                preparationHash: $baseRun->recipe->preparationHash,
                analyzerVersion: 'attached-estimate/1',
                tasks: $baseRun->recipe->tasks,
                coverage: $baseRun->recipe->coverage,
                llm: $baseRun->recipe->llm,
                currency: 'RUB',
                locale: 'ru-RU',
            );
            $run = new AnalysisRunSnapshot(
                LedgerFixtures::uuid(),
                $source->id,
                $repId,
                $rep->hash,
                $attachedRecipe,
                1,
                $source->head->generation,
                2,
                'attached-slice-test',
                inputMode: AnalysisInputMode::AttachedDocumentDialogue,
            );
            app(ProcessTransaction::class)->run(function () use ($doc, $run): void {
                DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$doc->id]);
                DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
                app(AnalysisRepository::class)->storeRunLocked($run);
            });

            $codec = app(ProcessPayloadCodec::class);
            $snapshot = $run->recipe->tasks->task(TaskPurpose::Rows);
            $slices = [];
            for ($i = 0; $i < $sliceCount; $i++) {
                $input = new DocumentExtractionInput(
                    analysisRunId: $run->id,
                    recipeHash: $run->recipe->hash,
                    sliceIndex: $i,
                    targetStartPage: ($i * 50) + 1,
                    targetEndPage: ($i + 1) * 50,
                    sliceStartPage: ($i * 50) + 1,
                    sliceEndPage: ($i + 1) * 50,
                    contextLeadPages: 0,
                    estimateOrdinal: $ordinals[$i] ?? null,
                );
                $workId = new WorkId(LedgerFixtures::uuid());
                $remoteJobId = LedgerFixtures::uuid();
                $encodedInput = $codec->encodeInput($input);
                $inputHash = WorkStoreRepository::inputHash($encodedInput->json);

                app(ProcessTransaction::class)->run(function () use ($run, $input, $workId): void {
                    app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                        id: $workId,
                        input: $input,
                        inputRevision: $run->expectedAnalysisGeneration,
                        intentId: null,
                        cohortKey: 'manual',
                        platformId: null,
                        originRunId: null,
                        priority: 100,
                        eventId: LedgerFixtures::uuid(),
                        projectionMessageId: LedgerFixtures::uuid(),
                    ));
                });
                $lease = FinalizeFixtures::running($workId);
                $plan = new ProviderOperationPlan(
                    new RequestIdentity($run->recipe->hash->hex, $inputHash->hex, OperationPurpose::Generate, 0, $run->id->value),
                    $run->recipe->llm,
                    new PricingSnapshot('USD', 'fixture-price/1', OperationPurpose::Generate, 1000, 16_384, 1000, false, 1_000_000, 1_000_000, 1_000_000, 1000, 0, 0, 0, 'fixture', '2027-01-01T00:00:00Z'),
                    $workId->value->value,
                    generation: new ProviderGenerationInput($snapshot->prompt, 'fixture attached slice '.$i, (new ProviderSchemaCompiler)->compile($snapshot->schema), purpose: TaskPurpose::Rows),
                );
                $operation = app(AnalysisCallCoordinator::class)->authorize($lease, $run->id, $plan, $period);
                FinancialFixtures::claim($operation);
                $body = json_encode(['fixture_receipt' => 1, 'outcome' => 'success', 'cost' => '0.00200001',
                    'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{"ok":true}']]]]]], JSON_THROW_ON_ERROR);
                $reqRepo = app(RequestRepository::class);
                app(RequestLedger::class)->capture(
                    $reqRepo->get($operation->physicalCallId),
                    200,
                    $body,
                );
                app(ReceiptStore::class)->inspect($reqRepo->get($operation->physicalCallId));
                app(AsyncOperationRepository::class)->create($operation->physicalCallId, 'default', hash('sha256', 'req-'.$i), null, 540);
                DB::table('llm_async_operations')->where('physical_call_id', $operation->physicalCallId)->update([
                    'remote_job_id' => $remoteJobId->value,
                    'remote_status' => 'completed',
                ]);

                $slices[] = [
                    'input' => $input,
                    'workId' => $workId->value->value,
                    'physicalCallId' => new ProcessUuid($operation->physicalCallId),
                    'remoteJobId' => $remoteJobId,
                    'sourceHash' => $source->blob->hash,
                ];
            }

            return [$run, $slices];
        };

        $makePayload = static function (array $rows, array $totals, ?string $estNumber = 'ЛСР-1', string $currency = 'RUB', ?string $totalAmount = null, int $ordinal = 1): string {
            return json_encode([
                'estimates' => [[
                    'ordinal' => $ordinal,
                    'estimate_number' => $estNumber,
                    'currency' => $currency,
                    'source_sheet_name' => null,
                    'source_row_start' => null,
                    'source_row_end' => null,
                    'source_page_start' => 1,
                    'source_page_end' => 100,
                    'total_amount' => $totalAmount,
                    'passport' => ['estimate_type' => 'local_estimate'],
                    'rows' => $rows,
                    'totals' => $totals,
                ]],
            ], JSON_THROW_ON_ERROR);
        };
        $makeRow = static fn (int $idx, string $name, string $total, string $loc, ?string $pos = '1'): array => [
            'row_index' => $idx,
            'row_type' => 'item',
            'source_position_number' => $pos,
            'code' => 'ФЕР01-01',
            'name' => $name,
            'unit' => 'шт',
            'quantity' => '1',
            'is_deductible' => false,
            'unit_price_base' => null,
            'unit_price_curr' => $total,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => null,
            'total_price_curr' => $total,
            'work_type_name' => null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $loc,
            'resources' => [],
        ];
        $repo = app(AnalysisDocumentResultRepository::class);
        $markSucceeded = static function (string $workId): void {
            DB::table('prc_process_work')->where('id', $workId)->update([
                'state' => 'succeeded',
                'owner_token' => null,
                'lease_until' => null,
            ]);
        };

        // 1a. Conflicting identity for same estimateOrdinal rejects before merging
        [$runConflict, $slicesConflict] = $seedAttachedSliceRun(2, [1, 1]);
        $p1 = $makePayload([$makeRow(1, 'Кабель ВВГ', '100.00', 'page:1:line:1')], [], 'ЛСР-А', 'RUB');
        $p2 = $makePayload([$makeRow(1, 'Труба ПНД', '200.00', 'page:55:line:1')], [], 'ЛСР-Б', 'RUB');
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked(
            $slicesConflict[0]['input'],
            new DocumentExtractionCompleted($slicesConflict[0]['physicalCallId'], $slicesConflict[0]['remoteJobId'], $slicesConflict[0]['sourceHash'], ContentHash::of($p1), $p1),
        ));
        $markSucceeded($slicesConflict[0]['workId']);
        expect(fn () => app(ProcessTransaction::class)->run(fn () => $repo->storeLocked(
            $slicesConflict[1]['input'],
            new DocumentExtractionCompleted($slicesConflict[1]['physicalCallId'], $slicesConflict[1]['remoteJobId'], $slicesConflict[1]['sourceHash'], ContentHash::of($p2), $p2),
        )))->toThrow(PublicationBlocked::class, 'chunk_conflict');

        // 1b. Two slices carrying separate discovery estimateOrdinal (1 and 2) where both JSONs emit slice-local ordinal=1 MUST NOT merge
        [$runDistinct, $slicesDistinct] = $seedAttachedSliceRun(2, [1, 2]);
        $d1 = $makePayload([$makeRow(1, 'Кабель сметы 1', '100.00', 'page:1:line:1')], [['node_id' => 'g1', 'parent_id' => null, 'kind' => 'grand_total', 'label' => 'Всего', 'value' => '100.00', 'source_location' => 'page:2:line:1']], 'ЛСР-1', 'RUB', '100.00', 1);
        $d2 = $makePayload([$makeRow(1, 'Кабель сметы 2', '200.00', 'page:60:line:1')], [['node_id' => 'g2', 'parent_id' => null, 'kind' => 'grand_total', 'label' => 'Всего', 'value' => '200.00', 'source_location' => 'page:61:line:1']], 'ЛСР-2', 'USD', '200.00', 1);
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesDistinct[0]['input'], new DocumentExtractionCompleted($slicesDistinct[0]['physicalCallId'], $slicesDistinct[0]['remoteJobId'], $slicesDistinct[0]['sourceHash'], ContentHash::of($d1), $d1)));
        $markSucceeded($slicesDistinct[0]['workId']);
        $pub = app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesDistinct[1]['input'], new DocumentExtractionCompleted($slicesDistinct[1]['physicalCallId'], $slicesDistinct[1]['remoteJobId'], $slicesDistinct[1]['sourceHash'], ContentHash::of($d2), $d2)));
        expect($pub)->toBeInstanceOf(PublicationInput::class);
        $storedDistinct = json_decode($repo->get($runDistinct)->string('canonical_payload'), true, flags: JSON_THROW_ON_ERROR);
        expect($storedDistinct['estimates'])->toHaveCount(2)
            ->and($storedDistinct['estimates'][0]['ordinal'])->toBe(1)
            ->and($storedDistinct['estimates'][1]['ordinal'])->toBe(2);

        // 1c. Same estimate: identical items on separate pages/chapters preserved, conflicting value at SAME source_location rejected,
        // and whole-estimate totals validated ONLY post-merge + completion-order-invariant slice_receipts
        [$runOrderA, $slicesOrderA] = $seedAttachedSliceRun(2, [1, 1]);
        [$runOrderB, $slicesOrderB] = $seedAttachedSliceRun(2, [1, 1]);
        $sameItemPage1 = $makeRow(1, 'Кабель ВВГ', '100.00', 'page:1:line:1', '1');
        $sameItemPage2 = $makeRow(1, 'Кабель ВВГ', '100.00', 'page:51:line:1', '1'); // same pos & name, different page -> preserved!
        $slice0Payload = $makePayload([$sameItemPage1], [], 'ЛСР-1', 'RUB', null, 1);
        $slice1Payload = $makePayload([$sameItemPage2], [['node_id' => 'g', 'parent_id' => null, 'kind' => 'grand_total', 'label' => 'Всего по смете', 'value' => '200.00', 'source_location' => 'page:52:line:1']], 'ЛСР-1', 'RUB', '200.00', 1);

        // Commit [0, 1] in runA
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesOrderA[0]['input'], new DocumentExtractionCompleted($slicesOrderA[0]['physicalCallId'], $slicesOrderA[0]['remoteJobId'], $slicesOrderA[0]['sourceHash'], ContentHash::of($slice0Payload), $slice0Payload)));
        $markSucceeded($slicesOrderA[0]['workId']);
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesOrderA[1]['input'], new DocumentExtractionCompleted($slicesOrderA[1]['physicalCallId'], $slicesOrderA[1]['remoteJobId'], $slicesOrderA[1]['sourceHash'], ContentHash::of($slice1Payload), $slice1Payload)));
        // Commit [1, 0] in reverse order in runB
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesOrderB[1]['input'], new DocumentExtractionCompleted($slicesOrderB[1]['physicalCallId'], $slicesOrderB[1]['remoteJobId'], $slicesOrderB[1]['sourceHash'], ContentHash::of($slice1Payload), $slice1Payload)));
        $markSucceeded($slicesOrderB[1]['workId']);
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesOrderB[0]['input'], new DocumentExtractionCompleted($slicesOrderB[0]['physicalCallId'], $slicesOrderB[0]['remoteJobId'], $slicesOrderB[0]['sourceHash'], ContentHash::of($slice0Payload), $slice0Payload)));

        $rowA = $repo->get($runOrderA);
        $rowB = $repo->get($runOrderB);
        $sumA = json_decode($rowA->string('validation_summary'), true, flags: JSON_THROW_ON_ERROR);
        $sumB = json_decode($rowB->string('validation_summary'), true, flags: JSON_THROW_ON_ERROR);
        $canonA = json_decode($rowA->string('canonical_payload'), true, flags: JSON_THROW_ON_ERROR);
        expect($canonA['estimates'][0]['rows'])->toHaveCount(2)
            ->and($rowA->string('remote_job_id'))->toBe($slicesOrderA[0]['remoteJobId']->value)
            ->and($rowB->string('remote_job_id'))->toBe($slicesOrderB[0]['remoteJobId']->value)
            ->and($sumA['slice_receipts'][0]['slice_index'])->toBe(0)
            ->and($sumB['slice_receipts'][0]['slice_index'])->toBe(0)
            ->and($sumA['row_provenance']['1']['1'])->toBe(0)
            ->and($sumA['row_provenance']['1']['2'])->toBe(1);

        // Same source_location with conflicting total -> PublicationBlocked('chunk_conflict')
        [$runDupBad, $slicesDupBad] = $seedAttachedSliceRun(2, [1, 1]);
        $badDup = $makePayload([$makeRow(1, 'Кабель ВВГ', '999.00', 'page:1:line:1', '1')], [], 'ЛСР-1', 'RUB', '999.00', 1);
        app(ProcessTransaction::class)->run(fn () => $repo->storeLocked($slicesDupBad[0]['input'], new DocumentExtractionCompleted($slicesDupBad[0]['physicalCallId'], $slicesDupBad[0]['remoteJobId'], $slicesDupBad[0]['sourceHash'], ContentHash::of($slice0Payload), $slice0Payload)));
        $markSucceeded($slicesDupBad[0]['workId']);
        expect(fn () => app(ProcessTransaction::class)->run(fn () => $repo->storeLocked(
            $slicesDupBad[1]['input'],
            new DocumentExtractionCompleted($slicesDupBad[1]['physicalCallId'], $slicesDupBad[1]['remoteJobId'], $slicesDupBad[1]['sourceHash'], ContentHash::of($badDup), $badDup),
        )))->toThrow(PublicationBlocked::class, 'chunk_conflict');
    } finally {
        if ($prevOpenAiPolicy !== null) {
            $policies->register('openai', $prevOpenAiPolicy);
        }
    }
});

test('AttachedDocumentWorkPlanner dispatches single work for <=20p/non-PDF and bounded slices for >20p including LaunchCandidateAnalysisAction', function (): void {
    $period = resetTrack3Storage();
    [, , $run18] = makeTrack3WindowRun(pageCount: 18);
    app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->storeRunLocked($run18));
    $discovery18 = new DiscoveryCheckpoint([], array_merge(array_fill(0, 9, 1), array_fill(0, 9, 2)));
    $planned18 = (new AttachedDocumentWorkPlanner)->planForRun($run18, discovery: $discovery18);
    expect($planned18)->toHaveCount(1)
        ->and($planned18[0]->sliceIndex)->toBeNull();

    // Non-PDF attachment even with >20 pages metadata -> single whole-file job
    $xlsxDoc = DocumentStorageFixtures::document();
    $xlsxDomain = DocumentStorageFixtures::domain();
    $xlsxSrc = DocumentStorageFixtures::observe(
        new DocumentHead($xlsxDoc->id, 1, null),
        DocumentStorageFixtures::upload('xlsx-bytes', $xlsxDomain),
        new SourceDocumentMetadata('big.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
    );
    $xlsxRep = DocumentStorageFixtures::upload('xlsx-rep', $xlsxDomain);
    $xlsxRepId = app(ProcessTransaction::class)->run(function () use ($xlsxSrc, $xlsxRep, $run18, $xlsxDomain): int {
        app(StorageCapacityRepository::class)->lockDomains([$xlsxDomain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $xlsxSrc->head,
            $xlsxRep,
            $run18->recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 150, [new DocumentRange(0, 150)], []),
        );
    });
    $runXlsx = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $xlsxSrc->id, $xlsxRepId, $xlsxRep->hash, $run18->recipe, 1, $xlsxSrc->head->generation, 2, 'xlsx-test');
    app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->storeRunLocked($runXlsx));
    expect((new AttachedDocumentWorkPlanner)->planForRun($runXlsx))->toHaveCount(1);

    // >20p PDF reanalysis via LaunchCandidateAnalysisAction -> bounded slices with unique work owners (37p -> 2 slices: 1..20 + 19..37 lead=2)
    [, , $basisRun] = makeTrack3WindowRun(pageCount: 37);
    $sealedPlan = (new WindowPlanner)->plan($basisRun, 1, new PageRange(0, 37), $basisRun->source?->anchors ?? []);
    app(ProcessTransaction::class)->run(function () use ($basisRun, $sealedPlan): void {
        app(AnalysisRepository::class)->storeRunLocked($basisRun);
        foreach ($sealedPlan->windows as $window) {
            app(AnalysisRepository::class)->storeWindowLocked($window);
        }
        app(AnalysisPlanRepository::class)->sealLocked($basisRun, [$sealedPlan]);
    });
    DB::table('prc_document_versions')->where('id', $basisRun->documentVersionId)->update([
        'published_analysis_run_id' => $basisRun->id->value,
    ]);
    DB::table('prc_analysis_runs')->where('id', $basisRun->id->value)->update([
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode('".str_repeat('b', 64)."', 'hex')"),
    ]);
    $hubWire = new WireFixture;
    try {
        AgentHubFixtures::install($hubWire);
        AgentHubFixtures::json($hubWire, '/v1/catalog', AgentHubFixtures::catalog());
        app(AgentHubCatalogSynchronizer::class)->sync();
        $target = ExecutionTarget::query()->sole();
        $candidateId = app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand(
            commandId: LedgerFixtures::uuid()->value,
            documentVersionId: $basisRun->documentVersionId,
            basisRunId: $basisRun->id->value,
            inputMode: AnalysisInputMode::AttachedDocumentDialogue,
            targetRef: $target->id,
            actorId: null,
            reasoningEffort: 'low',
        ));
        $candidateWorks = DB::table('prc_process_work')->where('analysis_run_id', $candidateId)->orderBy('id')->get();
        expect($candidateWorks)->toHaveCount(2);
    } finally {
        $hubWire->stop();
    }
});

test('Gemini physical call & catalogAccountId scoping, DiscoveryCheckpoint raw vision flag, RowRange preservation, 50 MiB bound, and multimodal reservation', function (): void {
    resetTrack3Storage();
    // 4a. FileAssetKey + AnalysisRequestRepository scoped by catalogAccountId & physicalCallId
    $ctxCat1 = new PinnedLlmContext('gemini', 'shared-budget', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['api_surface' => 'interactions'], [], catalogAccountId: 'cat-1');
    $ctxCat2 = new PinnedLlmContext('gemini', 'shared-budget', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['api_surface' => 'interactions'], [], catalogAccountId: 'cat-2');
    $hash = str_repeat('a', 64);
    $key1 = new FileAssetKey($ctxCat1, $hash, 'application/pdf');
    $key2 = new FileAssetKey($ctxCat2, $hash, 'application/pdf');
    expect($key1->hash)->not->toBe($key2->hash)
        ->and(fn () => $key1->assertContext($ctxCat2))->toThrow(InvalidArgumentException::class);

    $reqRepo = app(AnalysisRequestRepository::class);
    // Per-run interaction state has a foreign key to the analysis run, so the run has to be a stored one.
    [$scopedDocument, , $scopedRun] = makeTrack3WindowRun(pageCount: 2);
    app(ProcessTransaction::class)->run(function () use ($scopedDocument, $scopedRun): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$scopedDocument->id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$scopedRun->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($scopedRun);
    });
    $runId = $scopedRun->id;
    // The call state rows reference a real provider call, so it comes from the canonical ledger fixture.
    $callId = ProviderReportFixtures::store(['provider' => 'gemini'])->physical_call_id;
    $reqRepo->storeCallInteraction($callId, $runId, 'int_b', 'shared-budget', 'cat-1', 'gemini-4-hydrogen', 'int_a', 'window:w1', true, 12_345);
    $reqRepo->storeInteractionId($runId, 'int_cat1', account: 'shared-budget', model: 'gemini-4-hydrogen', predecessorId: 'int_a', documentBearing: true, scopeOverride: 'discovery', catalogAccountId: 'cat-1', usedTokens: 9_999);
    expect($reqRepo->callInteraction($callId)['predecessor_id'] ?? null)->toBe('int_a')
        ->and($reqRepo->callInteraction($callId)['interaction_id'] ?? null)->toBe('int_b')
        ->and($reqRepo->interactionRecord($runId, 'shared-budget', 'gemini-4-hydrogen', 'discovery', 'cat-1')['interaction_id'] ?? null)->toBe('int_cat1')
        ->and($reqRepo->interactionRecord($runId, 'shared-budget', 'gemini-4-hydrogen', 'discovery', 'cat-2'))->toBeNull();

    // 4b. DiscoveryCheckpoint preserves requiresRawPdfVision
    $cp = DiscoveryCheckpoint::restore(CanonicalJson::encode((new DiscoveryCheckpoint([], [0 => 1, 1 => 1], requiresRawPdfVision: true))->fields()));
    expect($cp->requiresRawPdfVision)->toBeTrue()
        ->and($cp->fields()['requires_raw_pdf_vision'] ?? false)->toBeTrue();

    // 4c. AnalysisGeneration unit-preserving resolveTargetRange, bounded 50 MiB file check, and multimodal tightenCatalogPricing
    $gen = app(AnalysisGeneration::class);
    [, , $run50] = makeTrack3WindowRun(pageCount: 60);
    $resolveMethod = new ReflectionMethod(AnalysisGeneration::class, 'resolveTargetRange');
    $rowRangeRes = $resolveMethod->invoke($gen, $run50, TaskPurpose::Rows, ['range' => ['unit' => 'row', 'start' => 40, 'end' => 50]]);
    expect($rowRangeRes)->toBeInstanceOf(RowRange::class)
        ->and([$rowRangeRes->start, $rowRangeRes->end])->toBe([40, 50]);

    $bigTmp = sys_get_temp_dir().'/oversize_'.bin2hex(random_bytes(4)).'.bin';
    $fh = fopen($bigTmp, 'wb');
    ftruncate($fh, InlineFileAttachment::MAX_DECODED_BYTES + 1);
    fclose($fh);
    try {
        $readBounded = new ReflectionMethod(AnalysisGeneration::class, 'readBoundedFileBytes');
        expect(fn () => $readBounded->invoke($gen, $bigTmp, InlineFileAttachment::MAX_DECODED_BYTES, null))
            ->toThrow(OperationDenied::class, 'immutable_file_or_capability_mismatch');
    } finally {
        @unlink($bigTmp);
    }

    $tightenMethod = new ReflectionMethod(AnalysisGeneration::class, 'tightenCatalogPricing');
    $pricing = FinancialFixtures::pricing();
    $providerGen = new ProviderGenerationInput(
        system: new PromptSnapshot('sys', 1),
        user: 'prompt',
        schema: (new ProviderSchemaCompiler)->compile(new CanonicalSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false])),
        files: [new ProviderFileAsset($key1, 'https://generativelanguage.googleapis.com/v1/files/1', 'ACTIVE', gmdate('c', time() + 3600), 1024)],
        purpose: TaskPurpose::Rows,
    );
    $tight = $tightenMethod->invoke(
        $gen,
        $pricing,
        'sys',
        'prompt',
        $providerGen,
        'gemini',
        new PageRange(5, 10),
        'int_prev',
        0,
        6,
        25_000,
        TaskPurpose::Rows,
        60,
    );
    expect($tight->inputMaxTokens)->toBeGreaterThanOrEqual(4_096 + (6 * 1_500) + 25_000);
});

test('CanonicalEstimateDocument header guard, ChunkStitcher child-before-parent & boundary conflicts, AgentHub 36 MiB, and PageExtractionOutput v1/v2', function (): void {
    resetTrack3Storage();
    [, , $run] = makeTrack3WindowRun(pageCount: 4, anchors: [
        'page:0' => 0, 'page:0:line:0' => 0,
        'page:1' => 1, 'page:1:line:0' => 1, 'page:1:line:5' => 1,
        'page:2' => 2, 'page:2:line:0' => 2,
        'page:3' => 3, 'page:3:line:0' => 3, 'page:3:line:1' => 3,
    ]);
    $w1 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:0:2', new PageRange(0, 2), 1, $run->source->anchorsFor(new PageRange(0, 2)));
    $w2 = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:2:4', new PageRange(2, 4), 1, $run->source->anchorsFor(new PageRange(2, 4)));
    $plan = new AnalysisWindowPlan($run, 1, new PageRange(0, 4), [$w1, $w2]);
    $rowA = new AnchoredEstimateRow(1, 'page:0:line:0', 0, new EstimateRow(0, RowType::Item, 'Монтаж', code: 'ФЕР-1', unit: 'шт', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '1'));
    $rowB = new AnchoredEstimateRow(1, 'page:2:line:0', 2, new EstimateRow(200_000, RowType::Item, 'Монтаж', code: 'ФЕР-1', unit: 'шт', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '2'));

    // 6a. Child-before-parent colliding node_id in chunk 2 rewrites parent_id after resolving colliding parent ID
    $subP0 = new FlatTotalNode(1, 'sec', null, 'page:1:line:0', 'Итого по разделу', '100.00', TotalKind::SubtotalNoVat);
    $subP2 = new FlatTotalNode(1, 'sec', null, 'page:3:line:0', 'Итого по разделу', '100.00', TotalKind::SubtotalNoVat);
    $childBeforeParent = new FlatTotalNode(1, 'sub_vat', 'sec', 'page:3:line:1', 'НДС по разделу', '20.00', TotalKind::Vat);
    $out1 = new PageExtractionOutputV2([$rowA], [$subP0], [0, 1], estimate_number: 'ЛСР-СТ');
    $out2 = new PageExtractionOutputV2([$rowB], [$childBeforeParent, $subP2], [2, 3], estimate_number: 'ЛСР-СТ');
    $c1 = new ValidatedChunk(LedgerFixtures::uuid(), $w1, new PageRange(0, 2), 0, new ArtifactRef('local', 's1', ContentHash::of(CanonicalJson::encode($out1->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $out1));
    $c2 = new ValidatedChunk(LedgerFixtures::uuid(), $w2, new PageRange(2, 4), 0, new ArtifactRef('local', 's2', ContentHash::of(CanonicalJson::encode($out2->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $out2));
    $stitched = (new ChunkStitcher)->stitch($plan, [$c1, $c2]);
    expect($stitched->totals[1]->parent_id)->toBe('sec@p3')
        ->and($stitched->totals[2]->node_id)->toBe('sec@p3');

    // CanonicalEstimateDocument must NOT promote 'Итого по разделу' (SubtotalNoVat) to total_amount -> null
    expect(CanonicalEstimateDocument::fromStitched($stitched, null, 1)->header['total_amount'])->toBeNull();

    // 6b. Conflicting populated unit or code on boundary rows MUST throw ChunkConflict
    $w2Overlap = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'pages:1:4', new PageRange(1, 4), 1, $run->source->anchorsFor(new PageRange(1, 4)));
    $planOverlap = new AnalysisWindowPlan($run, 1, new PageRange(0, 4), [$w1, $w2Overlap]);
    $boundaryA = new AnchoredEstimateRow(1, 'page:1:line:5', 1, new EstimateRow(100_005, RowType::Item, 'Арматура', code: 'ТЦ-1', unit: 'т', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '10'));
    $boundaryB = new AnchoredEstimateRow(1, 'page:1:line:5', 1, new EstimateRow(100_005, RowType::Item, 'Арматура', code: 'ТЦ-999', unit: 'кг', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '10'));
    $bOut1 = new PageExtractionOutputV2([$boundaryA], [], [0, 1]);
    $bOut2 = new PageExtractionOutputV2([$boundaryB], [], [1, 2, 3]);
    $cb1 = new ValidatedChunk(LedgerFixtures::uuid(), $w1, new PageRange(0, 2), 0, new ArtifactRef('local', 'b1', ContentHash::of(CanonicalJson::encode($bOut1->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $bOut1));
    $cb2 = new ValidatedChunk(LedgerFixtures::uuid(), $w2Overlap, new PageRange(1, 4), 0, new ArtifactRef('local', 'b2', ContentHash::of(CanonicalJson::encode($bOut2->toArray()))), new StructuredResult(StructuredDisposition::Accepted, $bOut2));
    expect(fn () => (new ChunkStitcher)->stitch($planOverlap, [$cb1, $cb2]))->toThrow(PublicationBlocked::class, 'chunk_conflict');

    // 7. AgentHubNetwork 36 MiB ceiling, v1 vs v2 schemas, and shared CanonicalSchemaValidator cache
    expect(AgentHubNetwork::JOB_MAX_BYTES)->toBe(37_748_736);
    $schemaGen = new JsonSchemaGenerator;
    $v1Props = array_keys($schemaGen->generate(PageExtractionOutput::class, canonical: true)['properties']);
    $v2Props = array_keys($schemaGen->generate(PageExtractionOutputV2::class, canonical: true)['properties']);
    $extV1Props = array_keys($schemaGen->generate(ExtractionOutput::class, canonical: true)['properties']);
    $extV2Props = array_keys($schemaGen->generate(ExtractionOutputV2::class, canonical: true)['properties']);
    expect($v1Props)->not->toContain('estimate_number', 'passport')
        ->and($v2Props)->toContain('estimate_number', 'passport')
        ->and($extV1Props)->not->toContain('estimate_number', 'passport')
        ->and($extV2Props)->toContain('estimate_number', 'passport');

    $attachedProp = new ReflectionProperty(AttachedEstimateContract::class, 'sharedValidator');
    $attachedProp->setValue(null, null);
    // schema() caches the compiled schema and skips the validator once cached; reset both so
    // the shared validator is created here and its reuse by validate() is observable.
    (new ReflectionProperty(AttachedEstimateContract::class, 'cachedSchema'))->setValue(null, null);
    AttachedEstimateContract::schema();
    $vInst = $attachedProp->getValue(null);
    try {
        (new AttachedEstimateContract)->validate(json_encode(['estimates' => []], JSON_THROW_ON_ERROR), AttachedEstimateContract::schema());
    } catch (InvalidArgumentException) {
        // Expected validation failure for empty estimates; sharedValidator should still be reused.
    }
    expect($attachedProp->getValue(null))->toBe($vInst);
});

test('план PDF сохраняет каждую целевую страницу ровно один раз вокруг границы 20', function (int $pages, array $expected): void {
    resetTrack3Storage();
    [, , $run] = makeTrack3WindowRun(pageCount: $pages);
    $work = (new AttachedDocumentWorkPlanner)->planForRun($run);
    if ($pages <= 20) {
        expect($work)->toHaveCount(1)->and($work[0]->sliceIndex)->toBeNull();

        return;
    }
    expect(array_map(static fn (DocumentExtractionInput $input): array => [
        $input->sliceStartPage, $input->targetStartPage, $input->targetEndPage,
    ], $work))->toBe($expected);
})->with([
    [19, []],
    [20, []],
    [21, [[1, 1, 20], [19, 21, 21]]],
    [41, [[1, 1, 20], [19, 21, 38], [37, 39, 41]]],
]);
