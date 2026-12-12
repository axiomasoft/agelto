<?php

declare(strict_types=1);

use App\Actions\Admin\SavePipelineSettingsAction;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Projection\MeasurementState;
use App\Enums\Procurement\Process\Projection\ProjectionMode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Notifications\PipelineAlert;
use App\Repositories\Procurement\Process\Projection\PlatformMetricsReadRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Daemons\ProjectorDaemon;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\LlmRoutingSettings;
use App\Support\Files\PipelineTemporaryFile;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\SchemaInventory;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

function cp6ListEntries(string $directory): array
{
    if (! is_dir($directory)) {
        return [];
    }

    $entries = [];
    $prefix = rtrim($directory, '/').'/';
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        if ($item instanceof SplFileInfo) {
            $type = $item->isDir() ? 'dir:' : ($item->isLink() ? 'link:' : 'file:');
            $entries[] = $type.str_replace($prefix, '', $item->getPathname());
        }
    }

    sort($entries);

    return $entries;
}

function cp6SnapshotTempRoots(): array
{
    $testingTemp = config('testing.temp_root');
    $testingRoot = is_string($testingTemp) && $testingTemp !== ''
        ? rtrim($testingTemp, '/').'/agelto-pipeline'
        : rtrim(sys_get_temp_dir(), '/').'/agelto-pipeline';

    $tempDisk = config('documents.prepare.temporary_disk', 'local');
    $prepareRoot = is_string($tempDisk) && $tempDisk !== ''
        ? Storage::disk($tempDisk)->path('documents/uploads')
        : null;

    $roots = array_values(array_unique(array_filter([
        $testingRoot,
        $prepareRoot,
        storage_path('app/pipeline-tmp'),
        storage_path('app/private/pipeline-tmp'),
        is_string(config('documents.temporary_directory')) ? config('documents.temporary_directory') : null,
    ])));

    $snapshot = [];
    foreach ($roots as $dir) {
        $snapshot[$dir] = [
            'exists' => is_dir($dir),
            'entries' => cp6ListEntries($dir),
        ];
    }

    return $snapshot;
}

function cp6QueueScreeningWorks(int $count): void
{
    $works = app(WorkStoreRepository::class);
    $tx = app(ProcessTransaction::class);

    for ($i = 0; $i < $count; $i++) {
        $doc = Document::factory()->create(['procurement_id' => null]);
        $version = DocumentVersion::factory()->create(['document_id' => $doc->id]);
        $rep = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
        $run = AiFixtures::pinScreening($rep->id);
        $tx->run(static fn () => $works->storeWork(new StoreWorkData(
            id: new WorkId(LedgerFixtures::uuid()),
            input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        )));
    }
}

test('CP-6: 0 PostgreSQL ENUMs в схеме БД и schema inventory без нарушений', function (): void {
    $enumCount = (int) (DB::selectOne("SELECT count(*)::int AS cnt FROM pg_type WHERE typtype = 'e'")->cnt ?? -1);

    expect($enumCount)->toBe(0);

    /** @var array<string, mixed> $inventory */
    $inventory = json_decode(
        (string) file_get_contents(base_path('tests/Support/ProcessCore/schema-inventory.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
    $violations = SchemaInventory::violations(
        root: base_path(),
        inventory: $inventory,
        document: (string) file_get_contents(base_path('docs/dev/process-schema.md')),
    );

    expect($violations)->toBe([]);
});

test('CP-6: живое изменение параллелизма пула 10 -> 4 -> 12 через SavePipelineSettingsAction управляет prc_process_lanes и допуском WorkFeeder', function (): void {
    ExecutionFixtures::authority([StageCode::Screening]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Screening, 'manual');
    app()->forgetInstance(WorkFeeder::class);
    config()->set('horizon.defaults.supervisor-process-ai.maxProcesses', 24);

    $action = app(SavePipelineSettingsAction::class);
    $managedLanes = ['analysis', 'analysis.screening', 'analysis.extraction'];
    $originalState = $action->loadState(forgetCached: true);

    $assertLanes = static function (int $target, array &$previousVersions, bool $strictVersionBump = true) use ($managedLanes): void {
        $rows = DB::table('prc_process_lanes')
            ->whereIn('lane_key', $managedLanes)
            ->get(['lane_key', 'max_running', 'max_outstanding', 'low_watermark', 'refill_max', 'policy_version'])
            ->keyBy('lane_key');

        foreach ($managedLanes as $laneKey) {
            $row = $rows->get($laneKey);
            expect($row)->not->toBeNull()
                ->and((int) $row->max_running)->toBe($target)
                ->and((int) $row->max_outstanding)->toBe($target * 2)
                ->and((int) $row->low_watermark)->toBe($target)
                ->and((int) $row->refill_max)->toBe($target);

            if ($strictVersionBump) {
                expect((int) $row->policy_version)->toBeGreaterThan($previousVersions[$laneKey]);
            } else {
                expect((int) $row->policy_version)->toBeGreaterThanOrEqual($previousVersions[$laneKey]);
            }

            $previousVersions[$laneKey] = (int) $row->policy_version;
        }
    };

    try {
        $baselineVersions = DB::table('prc_process_lanes')
            ->whereIn('lane_key', $managedLanes)
            ->pluck('policy_version', 'lane_key')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        // 1. Limit = 10 via real production SavePipelineSettingsAction -> WorkFeeder admits 4 queued items
        $state10 = $action->loadState(forgetCached: true);
        $wasAlreadyTen = (int) $state10['pipeline_concurrency']['analysis_max_parallel_documents'] === 10;
        $state10['pipeline_concurrency']['analysis_max_parallel_documents'] = 10;
        $action->save($state10, $action->loadState(forgetCached: true));
        $assertLanes(10, $baselineVersions, strictVersionBump: ! $wasAlreadyTen);

        cp6QueueScreeningWorks(4);
        $feeder = app(WorkFeeder::class);
        expect($feeder->tick('analysis'))->toBe(4)
            ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'admitted')->count())->toBe(4);

        // 2. Drop limit to 4 via SavePipelineSettingsAction -> excess queued work waits at max_outstanding=8
        $state4 = $action->loadState(forgetCached: true);
        $state4['pipeline_concurrency']['analysis_max_parallel_documents'] = 4;
        $action->save($state4, $action->loadState(forgetCached: true));
        $assertLanes(4, $baselineVersions);

        cp6QueueScreeningWorks(10);
        expect($feeder->tick('analysis'))->toBe(4)
            ->and($feeder->tick('analysis'))->toBe(0)
            ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'admitted')->count())->toBe(8)
            ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'ready')->count())->toBe(6);

        // 3. Raise limit to 12 via SavePipelineSettingsAction -> all 6 waiting items are admitted immediately
        $state12 = $action->loadState(forgetCached: true);
        $state12['pipeline_concurrency']['analysis_max_parallel_documents'] = 12;
        $action->save($state12, $action->loadState(forgetCached: true));
        $assertLanes(12, $baselineVersions);

        expect($feeder->tick('analysis'))->toBe(6)
            ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'admitted')->count())->toBe(14)
            ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'ready')->count())->toBe(0);
    } finally {
        DB::table('prc_process_reservations')->delete();
        $action->save($originalState, $action->loadState(forgetCached: true));
    }
});

test('CP-6: failover провайдера, Telegram-алерт и доставка [RESOLVED] восстановления через PipelineAlert и SmartTargetResolver', function (): void {
    Notification::fake();
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'cp6-test-token',
        'services.telegram.chat_id' => '998877',
        'process.diagnostic_thresholds.alert_antispam_minutes' => 60,
    ]);

    foreach ([
        'pipeline_alert:llm_all_routes_exhausted',
        'pipeline_alert_active:llm_all_routes_exhausted',
        'pipeline_alert:gemini_prepay_402_paused:gcp-prepay-cp6',
        'pipeline_alert_active:gemini_prepay_402_paused:gcp-prepay-cp6',
    ] as $cacheKey) {
        Cache::forget($cacheKey);
    }

    $wire = new WireFixture;

    try {
        new PermitFixtures($wire);
        $profile = TransportFixtures::profile([
            'code' => 'notification.telegram',
            'attempts' => 1,
            'distinct_routes' => 1,
            'delays_ms' => [],
            'redirects' => 0,
        ]);
        $origin = $wire->url('/')->origin;
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('telegram'),
            [new SourceTargetDefinition('provider:telegram:notification', 'notification', $origin, [$profile])],
        ));
        ProxymaCallerFixtures::install($wire);
        config(['services.telegram.api_url' => $origin->value()]);
        app()->instance(TelegramOutbound::class, new TelegramOutbound($wire->policy()));

        for ($i = 0; $i < 6; $i++) {
            $wire->respond('/botcp6-test-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        }

        (new LlmCatalogSeeder)->run();
        $gemini = Provider::query()->where('code', 'gemini')->sole();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
        $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

        $gemAccount = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gemini-prepay-cp6',
            'credential_key' => 'gemini',
            'budget_account_id' => 'gemini-prepay-cp6',
            'billing_group_id' => 'gcp-prepay-cp6',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 10_000_000,
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);
        ExecutionTarget::query()->create([
            'account_id' => $gemAccount->id,
            'model_id' => $hydrogen->id,
            'remote_model_id' => $hydrogen->model_key,
            'quota_group' => $hydrogen->vendor,
            'allowed_efforts' => $hydrogen->allowed_efforts,
            'default_effort' => $hydrogen->default_effort,
            'availability' => 'ready',
            'priority' => 10,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        $oaiAccount = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'openai-fallback-cp6',
            'credential_key' => 'openai',
            'budget_account_id' => 'openai-fallback-cp6',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 20_000_000,
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);
        ExecutionTarget::query()->create([
            'account_id' => $oaiAccount->id,
            'model_id' => $sol->id,
            'remote_model_id' => $sol->model_key,
            'quota_group' => $sol->vendor,
            'allowed_efforts' => $sol->allowed_efforts,
            'default_effort' => $sol->default_effort,
            'availability' => 'ready',
            'priority' => 20,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount($gemAccount->budget_account_id, 'USD', 1, null, 'fixture', 'Основной маршрут CP-6');
        $finance->configureAccount($oaiAccount->budget_account_id, 'USD', 1, null, 'fixture', 'Резервный маршрут CP-6');
        DB::table('prc_settings')->delete();
        app()->forgetInstance(LlmRoutingSettings::class);
        app()->forgetInstance(BudgetAndLimitsSettings::class);
        app()->forgetInstance(AlertingAndDiagnosticsSettings::class);

        $resolver = app(SmartTargetResolver::class);
        $request = new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::Rows,
            tier: ComplexityTier::Medium,
            pageCount: 80,
            expectedPrefixReuses: 2,
        );

        // 1. Provider failover on HTTP 402 + Telegram incident alert.
        $visited = [];
        $failoverOutcome = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $resolved) use (&$visited): array|string {
            $visited[] = $resolved->account->label;
            if ($resolved->account->label === 'gemini-prepay-cp6') {
                return ['ok' => false, 'status' => 402, 'body' => '{"error":{"code":402,"message":"Prepay depleted"}}'];
            }

            return 'ok:'.$resolved->account->label;
        });

        expect($failoverOutcome)->toBe('ok:openai-fallback-cp6')
            ->and($visited)->toBe(['gemini-prepay-cp6', 'openai-fallback-cp6']);

        // 2. Fallback also exhausted -> AllTargetsExhausted + incident alert.
        $exhausted = $resolver->handleProviderFailure(
            account: $oaiAccount,
            providerCode: 'openai',
            httpStatus: 429,
            body: '{"error":{"code":"insufficient_quota","type":"insufficient_quota"}}',
            failoverRequest: $request,
        );

        expect($exhausted)->toBeInstanceOf(AllTargetsExhausted::class)
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'open')->count())->toBe(1);

        // 3. Top-up unpauses group + sends [RESOLVED] group notification; confirmed launch sends [RESOLVED] routes notification.
        app(RecordAccountTopUpAction::class)->executeUsd($gemAccount->id, '25.00', 'cp6@agelto.test', 'CP-6 top-up');
        $recoveredOutcome = $resolver->resolveWithFailover($request, static fn (ResolvedExecutionTarget $t): string => 'ok:'.$t->account->label);

        expect($recoveredOutcome)->toBe('ok:gemini-prepay-cp6')
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'resolved')->count())->toBe(1);

        // 4. Direct PipelineAlert recovery smoke check.
        $alert = app(PipelineAlert::class);
        expect($alert->notifyIncident('cp6_probe', 'CP6 Probe Alert', 'Simulated incident'))->toBeTrue()
            ->and($alert->notifyResolved('cp6_probe', 'CP6 Probe Recovered', 'Recovered cleanly'))->toBeTrue();

        $texts = array_map(
            static fn (array $r): string => (string) (json_decode((string) base64_decode((string) $r['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'] ?? ''),
            $wire->receipts(),
        );

        expect(collect($texts)->contains(static fn (string $t): bool => str_contains($t, 'gemini_prepay_402_paused')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, 'llm_all_routes_exhausted')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, '[RESOLVED]') && str_contains($t, 'gcp-prepay-cp6')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, '[RESOLVED]') && str_contains($t, 'Парсинг смет возобновлён')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, '[RESOLVED]') && str_contains($t, 'CP6 Probe Recovered')))->toBeTrue();

        Notification::assertNothingSent();
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('CP-6: закреплённые многострочный .xlsx и 10-страничный .pdf (и корпус при наличии) проходят estimate:parse --dry-run --json с нулевым остатком временных файлов и директорий', function (): void {
    Http::preventStrayRequests();
    $this->seed(LlmCatalogSeeder::class);
    app(PromptSeeder::class)->run();

    $xlsxPath = base_path('tests/Fixtures/Documents/estimate-realistic.xlsx');
    $expectedXlsxSha = '897427678adb06c137f1ac8ebda4b9a0386057aee968682cb5c04b8a63531bd3';
    $pdfPath = base_path('tests/Fixtures/Documents/sample-multi-page.pdf');
    $expectedPdfSha = 'e79fc483d01b9e430cc875243bcba3483f969109fd66e7183a2e738f1ff184d5';

    expect(is_file($xlsxPath))->toBeTrue('Missing pinned estimate-realistic.xlsx fixture')
        ->and(hash_file('sha256', $xlsxPath))->toBe($expectedXlsxSha)
        ->and(is_file($pdfPath))->toBeTrue('Missing pinned sample-multi-page.pdf fixture')
        ->and(hash_file('sha256', $pdfPath))->toBe($expectedPdfSha);

    // The pipeline temporary root is a persistent shared directory created on first use;
    // the zero-residue contract is about its entries, so materialise the root before the baseline.
    PipelineTemporaryFile::deleteDirectory(PipelineTemporaryFile::createDirectory('cp6-root-'));
    $beforeXlsx = cp6SnapshotTempRoots();
    $xlsxExit = Artisan::call('estimate:parse', [
        'source' => $xlsxPath,
        '--profile' => 'openai',
        '--dry-run' => true,
        '--json' => true,
    ]);
    $xlsxOutput = Artisan::output();
    expect($xlsxExit)->toBe(0, $xlsxOutput);
    $xlsxDecoded = json_decode($xlsxOutput, true, flags: JSON_THROW_ON_ERROR);
    expect(cp6SnapshotTempRoots())->toBe($beforeXlsx);

    $beforePdf = cp6SnapshotTempRoots();
    $pdfExit = Artisan::call('estimate:parse', [
        'source' => $pdfPath,
        '--profile' => 'openai',
        '--dry-run' => true,
        '--json' => true,
    ]);
    $pdfOutput = Artisan::output();
    expect($pdfExit)->toBe(0, $pdfOutput);
    $pdfDecoded = json_decode($pdfOutput, true, flags: JSON_THROW_ON_ERROR);
    expect(cp6SnapshotTempRoots())->toBe($beforePdf);

    expect($xlsxDecoded['mode'])->toBe('dry-run')
        ->and($xlsxDecoded['format'])->toBe('xlsx')
        ->and($xlsxDecoded['provider'])->toBe('openai')
        ->and($xlsxDecoded['page_count'])->toBe(1)
        ->and($xlsxDecoded['char_count'])->toBeGreaterThanOrEqual(1500)
        ->and($xlsxDecoded['wire_body_sha256'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($pdfDecoded['mode'])->toBe('dry-run')
        ->and($pdfDecoded['format'])->toBe('pdf')
        ->and($pdfDecoded['provider'])->toBe('openai')
        ->and($pdfDecoded['page_count'])->toBe(10)
        ->and($pdfDecoded['char_count'])->toBeGreaterThanOrEqual(100)
        ->and($pdfDecoded['wire_body_sha256'])->toMatch('/^[a-f0-9]{64}$/');

    $beforeRender = cp6SnapshotTempRoots();
    $renderedXlsx = app(TextGridRenderer::class)->render($xlsxPath, 'xlsx');
    expect($renderedXlsx)->not->toBeFalse()
        ->and($renderedXlsx['sheets'])->toBe(1)
        ->and($renderedXlsx['rows'])->toBe(28)
        ->and($renderedXlsx['hidden_structured_sheets'])->toBe(['Source'])
        ->and($renderedXlsx['text'])->toContain('ФЕР46-04-001-01', 'ФЕР12-01-002-10', 'Всего по смете с НДС')
        ->and($renderedXlsx['text'])->not->toContain('RV_DATA', 'hidden_smeta_source')
        ->and(cp6SnapshotTempRoots())->toBe($beforeRender);

    // When gitignored corpus estimates exist on host, verify a pinned corpus XLSX digest & dry-run too.
    if (is_dir(base_path('estimates/files'))) {
        $manifest = json_decode((string) file_get_contents(base_path('estimates/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['fixtures'] ?? [] as $entry) {
            if (($entry['source_format'] ?? null) !== 'xlsx') {
                continue;
            }
            $candidate = base_path('estimates/files/'.($entry['storage_path'] ?? ''));
            if (! is_file($candidate)) {
                continue;
            }
            expect(hash_file('sha256', $candidate))->toBe($entry['sha256']);

            $beforeCorpus = cp6SnapshotTempRoots();
            $corpusExit = Artisan::call('estimate:parse', [
                'source' => $candidate,
                '--profile' => 'openai',
                '--dry-run' => true,
                '--json' => true,
            ]);
            $corpusOutput = Artisan::output();
            expect($corpusExit)->toBe(0, $corpusOutput);
            $corpusDecoded = json_decode($corpusOutput, true, flags: JSON_THROW_ON_ERROR);
            expect($corpusDecoded['mode'])->toBe('dry-run')
                ->and($corpusDecoded['format'])->toBe('xlsx')
                ->and($corpusDecoded['page_count'])->toBeGreaterThanOrEqual(1)
                ->and($corpusDecoded['char_count'])->toBeGreaterThanOrEqual(100)
                ->and(cp6SnapshotTempRoots())->toBe($beforeCorpus);
            break;
        }
    }
});

test('CP-6: ProcessProjection активна и projectionLag равен нулю после обработки переходов', function (): void {
    $platform = Platform::query()->firstOrCreate(
        ['code' => 'eis'],
        ['name' => 'ЕИС', 'base_url' => 'https://zakupki.gov.ru', 'is_active' => true, 'is_public' => true],
    );
    Registry::query()->firstOrCreate(
        ['platform_id' => $platform->id, 'code' => 'fz44'],
        ['name' => '44-ФЗ', 'settings' => []],
    );

    ExecutionFixtures::authority([StageCode::Listing]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'platform:eis');
    ['work' => $work] = ProjectionFixtures::workInRun('platform:eis');
    DB::table('prc_process_work')->where('id', $work->value->value)->update(['platform_id' => $platform->id]);

    $transitionOne = ProjectionFixtures::transition($work, 'running', null, 'admitted');
    $transitionTwo = ProjectionFixtures::transition($work, 'succeeded', null, 'running');

    $projector = app(ProjectorDaemon::class);
    $ticks = 0;
    while (DB::table('prc_process_outbox')->where('kind', 'projection')->whereNull('published_at')->exists() && $ticks < 10) {
        $tick = $projector->tick();
        expect($tick->errorCode)->toBeNull();
        $ticks++;
    }

    $appliedReceipts = DB::table('prc_process_projection_receipts')
        ->where('projector_key', 'work_transitions')
        ->whereIn('event_id', [$transitionOne->value, $transitionTwo->value])
        ->pluck('event_id')
        ->all();

    expect($appliedReceipts)->toHaveCount(2)
        ->and($appliedReceipts)->toContain($transitionOne->value, $transitionTwo->value);

    $snapshot = app(PlatformMetricsReadRepository::class)->read(new PlatformCode('eis'));

    expect(DB::table('prc_process_outbox')->where('kind', 'projection')->whereNull('published_at')->count())->toBe(0)
        ->and($snapshot->projection)->not->toBeNull()
        ->and($snapshot->projection?->mode)->toBe(ProjectionMode::Active)
        ->and($snapshot->projectionLag->state)->toBe(MeasurementState::Known)
        ->and($snapshot->projectionLag->value)->toBe(0);
});
