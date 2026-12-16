<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchSendGate;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('direct-batch', 'daemon-reconciliation', 'provider-and-worker-recovery');

function cleanDirectBatchConcurrencyFixtures(): void
{
    DB::statement('TRUNCATE prc_direct_batch_items, prc_direct_batches, prc_analysis_llm_requests, prc_analysis_runs CASCADE');
    StoredDocumentFixtures::reset();
    DB::statement('TRUNCATE llm_provider_requests, llm_provider_calls, llm_budget_reservations, llm_budget_periods, llm_budget_accounts, llm_execution_targets, llm_models, llm_accounts, llm_providers CASCADE');
    DB::statement('TRUNCATE prc_source_targets CASCADE');
    $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = current_schema()
        AND tablename LIKE 'pxm\\_%' ESCAPE '\\' ORDER BY tablename");
    if ($tables !== []) {
        $names = array_map(static fn ($row): string => DB::connection()->getQueryGrammar()->wrap($row->tablename), $tables);
        DB::statement('TRUNCATE '.implode(', ', $names).' CASCADE');
    }
    DB::statement('TRUNCATE prc_proxyma_target_links');
}

beforeEach(function (): void {
    cleanDirectBatchConcurrencyFixtures();
    config()->set('llm.direct_batch.enabled', true);
    config()->set('llm.direct_batch.collect_window_seconds', 0);
    config()->set('llm.direct_batch.poll_interval_seconds', 5);
    config()->set('llm.direct_batch.max_poll_interval_seconds', 60);
    config()->set('llm.direct_batch.reconcile_deadline_seconds', 120);
});

afterEach(function (): void {
    cleanDirectBatchConcurrencyFixtures();
});

function concBatchOpenAiContext(): PinnedLlmContext
{
    return new PinnedLlmContext(
        provider: 'openai',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gpt-4o-mini',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: [],
    );
}

function concBatchGeminiContext(): PinnedLlmContext
{
    return new PinnedLlmContext(
        provider: 'gemini',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gemini-2.5-flash',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: [],
    );
}

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot, string, string}
 */
function concBatchSeedFirstWork(WireFixture $wire, PinnedLlmContext $llm): array
{
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($llm);

    $origin = rtrim($wire->url('/')->reveal(), '/');
    Provider::query()->updateOrCreate(
        ['code' => $llm->provider],
        ['driver' => $llm->provider, 'transport_kind' => 'http', 'base_url' => $origin, 'is_active' => true],
    );
    app(SourceCatalogSync::class)->syncProviders([$llm->provider]);
    ProxymaCallerFixtures::install($wire);

    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        context: $run->recipe->llm,
        origin: $origin,
        pricing: FinancialFixtures::pricing(),
        periodId: $period,
        profile: AnalysisProviderConnection::requestProfile(),
        apiKey: 'fixture-api-key',
        urlPolicy: $wire->policy(),
    ), preferred: true);

    app()->instance(DirectBatchTransport::class, app()->makeWith(DirectBatchTransport::class, ['urls' => $wire->policy()]));
    app()->instance(DirectBatchSendGate::class, app()->makeWith(DirectBatchSendGate::class, ['urls' => $wire->policy()]));

    return [$work, $lease, $run, $period, $origin];
}

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot}
 */
function concBatchSeedSiblingWork(AnalysisRunSnapshot $templateRun): array
{
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('conc sibling PDF bytes '.$document->id, $domain),
    );

    $text = "[page:1]\nСмета conc sibling строка 1\n[page:2]\nСмета conc sibling строка 2\n";
    $upload = DocumentStorageFixtures::upload($text, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        2,
        [new DocumentRange(0, 2)],
        [],
        array_map(static fn (int $page): PreparePage => new PreparePage($page, PageTextStatus::NativeText), range(1, 2)),
        'complete',
    );
    $source = (new AnalysisRepresentation)->source($text, ContentHash::of($text), $coverage->json());

    $repId = app(ProcessTransaction::class)->run(static function () use ($domain, $version, $upload, $templateRun, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $upload,
            $templateRun->recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            [],
        );
    });

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $upload->hash,
        recipe: $templateRun->recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'conc sibling',
        source: $source,
    );

    $work = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(static function () use ($run, $document, $work): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$document->id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $work,
            input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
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

    return [$work, FinalizeFixtures::running($work), $run];
}

function concBatchEnqueue(WorkId $work, ExecutionLease $lease, AnalysisRunSnapshot $run): string
{
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $outcome = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob);

    app(WorkFinalizer::class)->finish($lease, $outcome);

    $link = app(AnalysisRequestRepository::class)->active($work);
    expect($link)->not->toBeNull();

    return $link->physicalCallId;
}

function concBatchWorkerCode(string $origin, string $period, PinnedLlmContext $llm): string
{
    $storageDisk = app(DirectBatchWireStorage::class)->diskName();
    $receiptDisk = ReceiptStore::resolveDisk(app(ReceiptsOptions::class));
    $configuredDisks = config('filesystems.disks', []);
    $diskNames = array_values(array_unique(array_filter([
        ...array_keys(is_array($configuredDisks) ? $configuredDisks : []),
        'local',
        's3',
        'p31_tmp',
        $storageDisk,
        $receiptDisk,
    ], static fn (mixed $name): bool => is_string($name) && $name !== '')));

    $mirroredDisks = [];
    foreach ($diskNames as $name) {
        $baseConfig = is_array($configuredDisks[$name] ?? null) ? $configuredDisks[$name] : [];
        $root = rtrim(Storage::disk($name)->path(''), '/');
        if ($root !== '') {
            $mirroredDisks[$name] = array_merge($baseConfig, [
                'driver' => 'local',
                'root' => $root,
                'throw' => (bool) ($baseConfig['throw'] ?? true),
            ]);
        } elseif ($baseConfig !== []) {
            $mirroredDisks[$name] = $baseConfig;
        }
    }

    $originExport = var_export($origin, true);
    $periodExport = var_export($period, true);
    $contextExport = var_export($llm->json, true);
    $disksExport = var_export($mirroredDisks, true);

    return <<<PHP
config()->set('llm.direct_batch.enabled', true);
config()->set('llm.direct_batch.collect_window_seconds', 0);
config()->set('llm.direct_batch.poll_interval_seconds', 5);
config()->set('llm.direct_batch.max_poll_interval_seconds', 60);
config()->set('llm.direct_batch.reconcile_deadline_seconds', 120);
\$mirroredDisks = {$disksExport};
foreach (\$mirroredDisks as \$diskName => \$diskConfig) {
    config(["filesystems.disks.{\$diskName}" => \$diskConfig]);
}
\\Illuminate\\Support\\Facades\\Storage::forgetDisk(array_values(array_unique([
    ...array_keys(config('filesystems.disks', [])),
    ...array_keys(\$mirroredDisks),
])));
\\Tests\\Support\\ProcessCore\\ScreeningRuntimeFixtures::bind();
\\Tests\\Support\\ProcessCore\\ProxymaCallerFixtures::configure();
\$origin = {$originExport};
\$urlPolicy = new \\App\\Services\\Procurement\\Network\\UrlPolicy(
    [\\App\\Dto\\Procurement\\Platform\\Definition\\CanonicalOrigin::fromUrl(\$origin)],
    ['fixture.test' => ['127.0.0.1']],
);
\$llmContext = \\ControLlm\\Domain\\Dto\\Requests\\PinnedLlmContext::restore({$contextExport});
app(\\App\\Services\\Procurement\\Extraction\\Provider\\AnalysisProviderConnections::class)->register(
    new \\App\\Dto\\Procurement\\Ai\\Execution\\AnalysisProviderConnection(
        context: \$llmContext,
        origin: \$origin,
        pricing: \\Tests\\Support\\ProcessCore\\FinancialFixtures::pricing(),
        periodId: {$periodExport},
        profile: \\App\\Dto\\Procurement\\Ai\\Execution\\AnalysisProviderConnection::requestProfile(),
        apiKey: 'fixture-api-key',
        urlPolicy: \$urlPolicy,
    ),
    preferred: true,
);
app()->instance(
    \\App\\Services\\Procurement\\Extraction\\Batch\\DirectBatchTransport::class,
    app()->makeWith(\\App\\Services\\Procurement\\Extraction\\Batch\\DirectBatchTransport::class, ['urls' => \$urlPolicy]),
);
app()->instance(
    \\App\\Services\\Procurement\\Extraction\\Batch\\DirectBatchSendGate::class,
    app()->makeWith(\\App\\Services\\Procurement\\Extraction\\Batch\\DirectBatchSendGate::class, ['urls' => \$urlPolicy]),
);
\$logs = [];
\\Illuminate\\Support\\Facades\\Log::listen(static function (\\Illuminate\\Log\\Events\\MessageLogged \$event) use (&\$logs): void {
    \$logs[] = \$event->message.': '.json_encode(\$event->context);
});
\$daemon = app(\\App\\Services\\Procurement\\Process\\Daemons\\ReconcileDaemon::class);
\$tick = \$daemon->tick();
return [
    'processed' => \$tick->processed,
    'error' => \$tick->errorCode,
    'categories' => \$daemon->categories(),
    'logs' => \$logs,
    'pid' => \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
];
PHP;
}

test('два конкурирующих ReconcileDaemon тика на одной uploaded OpenAI партии делают строго 1 submit POST без дублей', function (): void {
    $wire = new WireFixture;
    try {
        $llm = concBatchOpenAiContext();
        [$work1, $lease1, $run1, $period, $origin] = concBatchSeedFirstWork($wire, $llm);
        [$work2, $lease2, $run2] = concBatchSeedSiblingWork($run1);

        $callId1 = concBatchEnqueue($work1, $lease1, $run1);
        concBatchEnqueue($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $storage = app(DirectBatchWireStorage::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;
        $wires = array_map(static fn ($item) => $storage->restore($item), $repo->itemsForBatch($batchId));
        $manifestHash = (new DirectBatch($wires))->hash;

        $storage->putArtifact($batchId, 'manifest', json_encode([
            'batch_id' => $batchId,
            'manifest_hash' => $manifestHash,
        ], JSON_THROW_ON_ERROR));

        app(ProcessTransaction::class)->run(static function () use ($repo, $batchId, $manifestHash): void {
            $batch = $repo->lockBatch($batchId);
            $sealed = $repo->markSealedLocked($batchId, $manifestHash, $batch->revision);
            $uploading = $repo->markUploadingLocked($batchId, $sealed->revision);
            $repo->saveUploadedFileLocked($batchId, 'file_in_race_oa_1', $uploading->revision, 200);
        });

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Uploaded);

        $wire->respond(
            '/v1/batches',
            json_encode(['id' => 'batch_race_oa_1', 'status' => 'validating'], JSON_THROW_ON_ERROR),
            status: 200,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
            recordBody: true,
        );

        $workerCode = concBatchWorkerCode($origin, $period, $llm);
        $results = ConcurrentTransactions::concurrently([
            'one' => $workerCode,
            'two' => $workerCode,
        ]);

        $submitPosts = array_values(array_filter(
            $wire->receipts(),
            static fn (array $req): bool => ($req['method'] ?? null) === 'POST' && ($req['path'] ?? null) === '/v1/batches',
        ));

        $after = $repo->findBatch($batchId);

        expect($results['one']['pid'])->not->toBe($results['two']['pid'])
            ->and($results['one']['error'])->toBeNull()
            ->and($results['two']['error'])->toBeNull()
            ->and($results['one']['categories'])->toContain('direct_batch')
            ->and($results['one']['processed'] + $results['two']['processed'])->toBe(1)
            ->and([$after->state, $after->lastErrorCode, $after->lastHttpStatus, $results['one']['logs'], $results['two']['logs']])->toBe([DirectBatchState::Polling, null, 200, [], []])
            ->and($submitPosts)->toHaveCount(1)
            ->and($after->remoteJobId)->toBe('batch_race_oa_1')
            ->and(DB::table('prc_direct_batches')->count())->toBe(1)
            ->and(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(2)
            ->and(DB::table('pxm_attempts')->count())->toBe(1);
    } finally {
        $wire->stop();
    }
});

test('два конкурирующих ReconcileDaemon тика на одной sealed Gemini партии делают строго 1 submit POST без дублей', function (): void {
    $wire = new WireFixture;
    try {
        $llm = concBatchGeminiContext();
        [$work1, $lease1, $run1, $period, $origin] = concBatchSeedFirstWork($wire, $llm);
        [$work2, $lease2, $run2] = concBatchSeedSiblingWork($run1);

        $callId1 = concBatchEnqueue($work1, $lease1, $run1);
        concBatchEnqueue($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $storage = app(DirectBatchWireStorage::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;
        $wires = array_map(static fn ($item) => $storage->restore($item), $repo->itemsForBatch($batchId));
        $manifestHash = (new DirectBatch($wires))->hash;

        $storage->putArtifact($batchId, 'manifest', json_encode([
            'batch_id' => $batchId,
            'manifest_hash' => $manifestHash,
        ], JSON_THROW_ON_ERROR));

        app(ProcessTransaction::class)->run(static function () use ($repo, $batchId, $manifestHash): void {
            $batch = $repo->lockBatch($batchId);
            $repo->markSealedLocked($batchId, $manifestHash, $batch->revision);
        });

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Sealed);

        $wire->respond(
            '/v1/models/gemini-2.5-flash:batchGenerateContent',
            json_encode([
                'name' => 'batches/gem_race_1',
                'metadata' => ['state' => 'JOB_STATE_PENDING', 'displayName' => $manifestHash],
            ], JSON_THROW_ON_ERROR),
            status: 200,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
            recordBody: true,
        );

        $workerCode = concBatchWorkerCode($origin, $period, $llm);
        $results = ConcurrentTransactions::concurrently([
            'one' => $workerCode,
            'two' => $workerCode,
        ]);

        $submitPosts = array_values(array_filter(
            $wire->receipts(),
            static fn (array $req): bool => ($req['method'] ?? null) === 'POST'
                && ($req['path'] ?? null) === '/v1/models/gemini-2.5-flash:batchGenerateContent',
        ));

        $after = $repo->findBatch($batchId);

        expect($results['one']['pid'])->not->toBe($results['two']['pid'])
            ->and($results['one']['error'])->toBeNull()
            ->and($results['two']['error'])->toBeNull()
            ->and($results['one']['categories'])->toContain('direct_batch')
            ->and($results['one']['processed'] + $results['two']['processed'])->toBe(1)
            ->and([$after->state, $after->lastErrorCode, $after->lastHttpStatus, $results['one']['logs'], $results['two']['logs']])->toBe([DirectBatchState::Polling, null, 200, [], []])
            ->and($submitPosts)->toHaveCount(1)
            ->and($after->remoteJobId)->toBe('batches/gem_race_1')
            ->and(DB::table('prc_direct_batches')->count())->toBe(1)
            ->and(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(2)
            ->and(DB::table('pxm_attempts')->count())->toBe(1);
    } finally {
        $wire->stop();
    }
});
