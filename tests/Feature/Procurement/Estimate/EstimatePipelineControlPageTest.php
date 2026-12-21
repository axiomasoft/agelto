<?php

declare(strict_types=1);

use App\Actions\Llm\RecordLlmAccountTopUpAction;
use App\Actions\Procurement\Estimate\RetryPipelineFailuresAction;
use App\Actions\Procurement\Estimate\TogglePipelineAutomationAction;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Filament\Pages\EstimatePipelineControlPage;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\SyncAgentHubCatalogJob;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Document\DocumentRevalidator;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Estimate\EstimatePipelineTelemetryService;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use BrowseHub\Database\SchemaTables;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Factories\Llm\ProviderFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\FixtureProviderRecoveryResolver;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

test('EstimatePipelineControlPage запрещён для гостя, неавторизованного пользователя и аналитика (HTTP + Livewire)', function (): void {
    get(EstimatePipelineControlPage::getUrl())->assertRedirect('/admin/login');

    $guest = User::factory()->create();
    actingAs($guest);
    get(EstimatePipelineControlPage::getUrl())->assertForbidden();
    Livewire::test(EstimatePipelineControlPage::class)->assertForbidden();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    get(EstimatePipelineControlPage::getUrl())->assertForbidden();
    Livewire::test(EstimatePipelineControlPage::class)->assertForbidden();

    // Direct Livewire action calls must fail-closed even if invoked directly without mount gate.
    $page = new EstimatePipelineControlPage;
    expect(fn () => $page->setAutoAnalysis(false))->toThrow(HttpException::class);
    expect(fn () => $page->syncAgentHubCatalog())->toThrow(HttpException::class);
    expect(fn () => $page->recordAccountTopUp((string) Str::uuid7(), '10.00', 'test'))->toThrow(HttpException::class);
    expect(fn () => $page->retryFlaggedAndFailed())->toThrow(HttpException::class);
});

test('EstimatePipelineControlPage отображает живую телеметрию пулов, очередей, статусов, треков, дедупа, аккаунтов и desktop-воркеров', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    ExecutionFixtures::authority([StageCode::Download, StageCode::Prepare]);

    $provider = ProviderFactory::new()->create(['code' => 'openai-main', 'driver' => 'openai']);
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'OpenAI Main Account',
        'budget_account_id' => 'openai-main-1',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'max_concurrency' => 4,
        'active_inflight' => 1,
        'credit_deposited_micros' => 100_000_000,
        'ledger_spent_micros' => 25_000_000,
        'ledger_reserved_micros' => 5_000_000,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'default',
        'window_5h_state' => 'ok',
        'window_5h_used_fraction' => 0.42,
        'window_5h_resets_at' => now()->addHours(2),
        'window_7d_state' => 'ok',
        'window_7d_used_fraction' => 0.15,
        'window_7d_resets_at' => now()->addDays(4),
        'extra_windows' => [],
        'synced_at' => now(),
    ]);

    $wsId = (string) Str::uuid7();
    DB::table(SchemaTables::table('workstations'))->insert([
        'id' => $wsId,
        'name' => 'win-worker-01',
        'route_pool_key' => 'eis-desktop',
        'token_hash' => hash('sha256', 'ws-token-1'),
        'enabled' => true,
        'last_seen_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $version = DocumentVersion::factory()->for($doc)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'document_version_id' => $version->id,
        'estimate_number' => 'ЛСР-777',
        'total_amount' => '150000.00',
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);

    $dupDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::DeduplicatedSibling,
        'deduplicated_by_document_id' => $doc->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
    ]);

    Livewire::test(EstimatePipelineControlPage::class)
        ->assertOk()
        ->assertSee('Управление парсингом смет')
        ->assertSee('OpenAI Main Account')
        ->assertSee('$70.00')
        ->assertSee('42.0%')
        ->assertSee('win-worker-01')
        ->assertSee('Онлайн')
        ->assertSee('ЛСР-777')
        ->assertSee('Track 1 · Нативный XML/GSFX ($0)')
        ->assertSee($dupDoc->deduplication_reason === 'higher_fidelity_format_sibling' ? 'Дедуп документов (Barrier 1)' : '');
});

test('EstimatePipelineControlPage переключает настройки автоматизации, ставит SyncAgentHubCatalogJob в очередь, фиксирует пополнение и повторяет сбои', function (): void {
    Queue::fake();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $settings = app(PipelineConcurrencySettings::class);
    $initialAnalysis = $settings->auto_analysis_enabled;

    $provider = ProviderFactory::new()->create(['code' => 'gemini-topup', 'driver' => 'gemini']);
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'Gemini Prepay',
        'budget_account_id' => 'gemini-prepay-1',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'balance_exhausted',
        'max_concurrency' => 4,
        'active_inflight' => 0,
        'credit_deposited_micros' => 10_000_000,
        'ledger_spent_micros' => 10_000_000,
        'ledger_reserved_micros' => 0,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    FinalizeFixtures::authority([StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');
    $failedPrepDoc = Document::factory()->create([
        'procurement_id' => $provider->id ? Procurement::factory()->create()->id : null,
    ]);
    $failedPrepVer = DocumentVersion::factory()->for($failedPrepDoc)->create();
    $failedWorkId = ExecutionFixtures::store(
        input: new PrepareInput($failedPrepVer->id, app(PreparePolicy::class)->hash),
        cohort: 'manual',
        priority: 100,
    );
    $failureOutcome = new StageFailedItem(
        ItemFailureReason::ContractRejected,
        new ArtifactRef('fixture', 'results/failed-page', LedgerFixtures::hash('result:failed-page')),
    );
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($failedWorkId), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedWorkId), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedWorkId), $failureOutcome);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $version = DocumentVersion::factory()->for($doc)->create();
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'document_version_id' => $version->id,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);

    // Routing needs a complete prepared representation of the current version.
    $domainId = ProcessUuid::random()->value;
    $blobId = ProcessUuid::random()->value;
    $repHash = ContentHash::of('pipeline-retry-toggle-rep');
    DB::statement(
        'INSERT INTO prc_storage_domains (id, domain_key, capacity_bytes, high_watermark_bytes, accounted_durable_bytes, policy_version)
         VALUES (?::uuid, ?, 1048576, 900000, 128, 1)',
        [$domainId, 'pipeline-retry-toggle-domain'],
    );
    DB::statement(
        "INSERT INTO prc_document_blobs (id, storage_domain_id, content_hash, disk, object_key, size_bytes, verified_at)
         VALUES (?::uuid, ?::uuid, decode(?, 'hex'), 'local', 'pipeline-retry-toggle.txt', 128, clock_timestamp())",
        [$blobId, $domainId, $repHash->hex],
    );
    DB::statement(
        "INSERT INTO prc_document_representations
            (document_version_id, kind, blob_id, preparation_recipe_hash, content_hash, range_key, tool_version,
             coverage_manifest, coverage_manifest_schema_version, storage_path, disk, size_bytes, mime, generated_at, created_at, updated_at)
         VALUES (?, 'text', ?::uuid, decode(?, 'hex'), decode(?, 'hex'), 'complete', 'fixture/1', '{\"complete\": true}'::jsonb, 1,
                 'pipeline-retry-toggle.txt', 'local', 128, 'text/plain', clock_timestamp(), clock_timestamp(), clock_timestamp())",
        [$version->id, $blobId, AiFixtures::recipe()->preparationHash->hex, $repHash->hex],
    );

    $context = new PinnedLlmContext('gemini', 'default-account', 'v1beta', 'gemini-4-neon', 'route/1', [], []);
    $profile = new RequestProfile('fixture.default', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        preferred: true,
    );
    // Retry routes like the automatic pipeline; the routing double returns the registered fixture target.
    $this->app->instance(AnalysisTargetSelector::class, new readonly class($context) implements AnalysisTargetSelector
    {
        public function __construct(private PinnedLlmContext $context) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            return $this->context;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            return $this->context;
        }
    });

    $component = Livewire::test(EstimatePipelineControlPage::class)
        ->assertSee('Автоматическая загрузка и анализ документов')
        ->assertDontSee('Автоскачивание документов')
        ->call('setAutoAnalysis', ! $initialAnalysis)
        ->call('syncAgentHubCatalog', 'default')
        ->call('recordAccountTopUp', $account->id, '50.25', 'Счёт №42', (string) Str::uuid7())
        ->call('retryFlaggedAndFailed', ProcessUuid::random()->value, 'Повтор после проверки')
        ->assertHasNoErrors();

    $reloaded = app(PipelineConcurrencySettings::class);
    expect($reloaded->auto_analysis_enabled)->toBe(! $initialAnalysis);

    // Restore original settings.
    $reloaded->auto_analysis_enabled = $initialAnalysis;
    $reloaded->save();

    Queue::assertPushed(SyncAgentHubCatalogJob::class, static fn (SyncAgentHubCatalogJob $job): bool => $job->connectionId === 'default');
    Http::assertNothingSent();

    $freshAccount = $account->fresh();
    expect($freshAccount)->not->toBeNull()
        ->and($freshAccount->credit_deposited_micros)->toBe(60_250_000)
        ->and($freshAccount->status)->toBe('active');

    expect(ExecutionFixtures::work($failedWorkId)->state)->toBe(WorkState::FailedItem->value)
        ->and(
            DB::table('prc_process_work')
                ->where('state', WorkState::Ready->value)
                ->whereRaw("work_identity->'manual_retry'->>'retry_of_work_id' = ?", [(string) $failedWorkId->value->value])
                ->count()
        )->toBe(1)
        ->and(DB::table('prc_process_runs')->where('trigger_key', 'like', "document-analysis:{$doc->id}:%")->count())->toBe(1);

    // SuperAdmin also can access and render cleanly.
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(SuperAdminRole::class);
    actingAs($superAdmin);
    get(EstimatePipelineControlPage::getUrl())->assertOk();
    expect($component)->not->toBeNull();
});

test('TogglePipelineAutomation разделяет PauseScope/ResumeScope, а DocumentFeeder и AnalysisFeeder уважают паузы при наличии готовых задач', function (): void {
    // Run ScreeningRuntimeFixtures::work FIRST so PermitFixtures::clean() does not roll back test users/AzGuard grants
    [, $lease, $window] = ScreeningRuntimeFixtures::work();
    Document::query()
        ->whereKey(DocumentVersion::query()->whereKey($window->run->documentVersionId)->value('document_id'))
        ->update(['status' => DocumentStatus::Prepared->value]);

    $pauseOnly = User::factory()->create();
    $this->actingAsWithPermissions($pauseOnly, [
        ProcessControlPermission::PauseScope,
    ], panel: 'admin');
    $resumeOnly = User::factory()->create();
    $this->actingAsWithPermissions($resumeOnly, [
        ProcessControlPermission::ResumeScope,
    ], panel: 'admin');

    $settings = app(PipelineConcurrencySettings::class);
    $origAn = $settings->auto_analysis_enabled;
    $settings->auto_analysis_enabled = true;
    $settings->save();

    try {
        $toggle = app(TogglePipelineAutomationAction::class);

        // Resume-only actor CANNOT pause
        expect(fn () => $toggle->setAutoAnalysis($resumeOnly, false))->toThrow(AuthorizationException::class);

        // Pause-only actor CAN pause automation
        expect($toggle->setAutoAnalysis($pauseOnly, false))->toBeFalse();

        // Pause-only actor CANNOT resume
        expect(fn () => $toggle->setAutoAnalysis($pauseOnly, true))->toThrow(AuthorizationException::class);

        // Seed eligible download intent + prepared analysis candidate while BOTH feeders are paused
        $procurement = Procurement::factory()->create();
        $dlDoc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Discovered,
            'source_document_key' => 'src-auto-resume',
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => '{"url":"https://example.test/auto-resume.pdf","expires_at":null}',
        ]);
        DB::table('prc_procurement_documents')->insert([
            'procurement_id' => $procurement->id, 'document_id' => $dlDoc->id, 'observed_at' => now(),
        ]);
        $dlIntent = LedgerFixtures::uuid();
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            $dlIntent,
            ContentHash::of('pending-dl:'.$dlIntent->value),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $dlDoc->id),
            ContentHash::of('semantic'),
            ContentHash::of('access'),
            1,
            1,
            IntentState::Pending,
        ));
        // Reset analysis_run on a prepared version so AnalysisFeeder sees an eligible prepared candidate
        $prepDoc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Prepared,
        ]);
        $prepVer = DocumentVersion::factory()->for($prepDoc)->create();
        $sourceRepr = DB::table('prc_document_representations')->where('id', $window->run->representationId)->sole();
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $prepVer->id,
            'blob_id' => $sourceRepr->blob_id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => $sourceRepr->preparation_recipe_hash,
            'content_hash' => $sourceRepr->content_hash,
            'size_bytes' => $sourceRepr->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $sourceRepr->disk,
            'storage_path' => $sourceRepr->storage_path,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);

        // While paused, DocumentFeeder MUST NOT activate pending download and AnalysisFeeder MUST schedule 0!
        expect(app(DocumentFeeder::class)->reconcile())->toBe(0)
            ->and(DB::table('prc_operation_intents')->where('id', $dlIntent->value)->value('state'))->toBe('pending')
            ->and(app(AnalysisFeeder::class)->reconcile())->toBe(0)
            ->and(DB::table('prc_document_versions')->where('id', $prepVer->id)->value('current_analysis_run_id'))->toBeNull();

        // Resume-only actor CAN resume automation
        expect($toggle->setAutoAnalysis($resumeOnly, true))->toBeTrue();

        // A resumed pipeline still waits for analysis demand on the reference.
        expect(app(DocumentFeeder::class)->reconcile())->toBe(0)
            ->and(DB::table('prc_operation_intents')->where('id', $dlIntent->value)->value('state'))->toBe('pending')
            ->and(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1)
            ->and(DB::table('prc_operation_intents')->where('id', $dlIntent->value)->value('state'))->toBe('active');
    } finally {
        $settings->auto_analysis_enabled = $origAn;
        $settings->save();
    }
});

test('RetryPipelineFailuresAction и TelemetryService ограничиваются стадиями пайплайна, исключают повторенные сбои и не-primary расхождения, а TopUp идемпотентен по submission_id', function (): void {
    // 1. Corrected document (run AiUiFixtures::accepted BEFORE creating users/roles so PermitFixtures::clean() does not roll back grants!)
    [, $validRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);
    $corrVer = DocumentVersion::query()->findOrFail($validRun->document_version_id);
    $corrDoc = Document::query()->findOrFail($corrVer->document_id);
    $corrProcurement = Procurement::factory()->create();
    $corrDoc->update(['procurement_id' => $corrProcurement->id, 'platform_id' => $corrProcurement->platform_id]);
    DB::table('prc_document_versions')->where('id', $corrVer->id)->update(['published_analysis_run_id' => $validRun->id]);

    $oldRunId = (string) Str::uuid7();
    $validRow = DB::table('prc_analysis_runs as r')
        ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
        ->where('r.id', $validRun->id)
        ->selectRaw('r.representation_id, r.representation_hash, d.recipe_json')
        ->sole();
    $oldRecipeHash = hash('sha256', 'old-disc-'.$oldRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$oldRecipeHash}', 'hex')"),
        'recipe_json' => $validRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $oldRunId,
        'document_version_id' => $corrVer->id,
        'representation_id' => $validRow->representation_id,
        'representation_hash' => $validRow->representation_hash,
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$oldRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 99,
        'requested_reason' => 'old_run',
        'publication_status' => 'unpublished',
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
    ]);
    Estimate::factory()->create([
        'procurement_id' => $corrProcurement->id,
        'platform_id' => $corrProcurement->platform_id,
        'document_version_id' => $corrVer->id,
        'analysis_id' => null,
        'analysis_run_id' => $oldRunId,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $corrProcurement->id,
        'platform_id' => $corrProcurement->platform_id,
        'document_version_id' => $corrVer->id,
        'analysis_id' => null,
        'analysis_run_id' => $validRun->id,
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    FinalizeFixtures::authority([StageCode::Listing, StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'manual');
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $failureOutcome = new StageFailedItem(ItemFailureReason::ContractRejected, new ArtifactRef('fixture', 'results/f', LedgerFixtures::hash('result:f')));

    // 2. Listing failed_item MUST be ignored by pipeline retry and telemetry recent_failures
    $listingFail = ExecutionFixtures::listingWork();
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($listingFail), $failureOutcome);
    while (ExecutionFixtures::work($listingFail)->state === 'deferred') {
        app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($listingFail), $failureOutcome);
    }

    // 3. Prepare failed_item MUST be retried once, then excluded on subsequent retries once successor exists
    $procurement = Procurement::factory()->create();
    $docPrep = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Prepared]);
    $verPrep = DocumentVersion::factory()->for($docPrep)->create();
    $prepareFail = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(new PrepareInput($verPrep->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100));
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($prepareFail), $failureOutcome);
    while (ExecutionFixtures::work($prepareFail)->state === 'deferred') {
        app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($prepareFail), $failureOutcome);
    }
    expect(ExecutionFixtures::work($listingFail)->state)->toBe('failed_item')
        ->and(ExecutionFixtures::work($prepareFail)->state)->toBe('failed_item');

    $telemetry = app(EstimatePipelineTelemetryService::class)->snapshot();
    expect($telemetry['discrepancy_flagged_count'])->toBe(0)
        ->and($telemetry['recent_discrepancy_estimates'])->toBe([])
        ->and(collect($telemetry['recent_failures'])->pluck('id')->all())->toContain($prepareFail->value->value)
        ->and(collect($telemetry['recent_failures'])->pluck('id')->all())->not->toContain($listingFail->value->value);

    $firstRetry = app(RetryPipelineFailuresAction::class)->execute($operator, ProcessUuid::random(), 'Первый повтор');
    expect($firstRetry)->toBe(['retried_work_items' => 1, 'requeued_discrepancy_estimates' => 0, 'skipped' => 0, 'skip_reasons' => []])
        ->and(DB::table('prc_process_work')->where('work_identity->manual_retry->retry_of_work_id', $listingFail->value->value)->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('work_identity->manual_retry->retry_of_work_id', $prepareFail->value->value)->count())->toBe(1);

    // Second retry with a DIFFERENT commandId must NOT re-retry the already-retried prepare failure!
    $secondRetry = app(RetryPipelineFailuresAction::class)->execute($operator, ProcessUuid::random(), 'Повторный запуск');
    expect($secondRetry)->toBe(['retried_work_items' => 0, 'requeued_discrepancy_estimates' => 0, 'skipped' => 0, 'skip_reasons' => []]);

    // 4. Top-up idempotency via submission_id
    $provider = ProviderFactory::new()->create(['code' => 'topup-idem', 'driver' => 'openai']);
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'Idempotent Prepay',
        'budget_account_id' => 'idem-prepay-1',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'balance_exhausted',
        'max_concurrency' => 4,
        'active_inflight' => 0,
        'credit_deposited_micros' => 10_000_000,
        'ledger_spent_micros' => 10_000_000,
        'ledger_reserved_micros' => 0,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $subId = (string) Str::uuid7();
    $topUp = app(RecordLlmAccountTopUpAction::class);
    $topUp->execute($operator, $account->id, '25.00', 'Платёж #100', $subId);
    $topUp->execute($operator, $account->id, '25.00', 'Платёж #100', $subId);

    expect($account->fresh()->credit_deposited_micros)->toBe(35_000_000)
        ->and(DB::table('llm_financial_actions')->where('account_id', 'idem-prepay-1')->where('action', 'credit_top_up')->count())->toBe(1)
        ->and(fn () => $topUp->execute($operator, $account->id, '99.00', 'Конфликт', $subId))->toThrow(InvalidArgumentException::class);
});

test('EstimatePipelineControlPage рендерит wire:poll.15s, 8-значную экономию по валютам с unknown cost, и desktop consumed/uploaded', function (): void {
    // 1. Seed a source run with an unknown-cost LLM call (cost_actual = null)
    [, $lease, $window, $period] = ScreeningRuntimeFixtures::work();
    $sourceRun = $window->run;
    $plan = new ProviderOperationPlan(
        new RequestIdentity($sourceRun->recipe->hash->hex, $sourceRun->screeningInputHash()->hex, OperationPurpose::Generate, 0, $sourceRun->id->value),
        $sourceRun->recipe->llm,
        FinancialFixtures::pricing(),
        $lease->workId->value->value,
    );
    $operation = app(ProcessTransaction::class)->run(function () use ($lease, $sourceRun, $plan, $period) {
        $op = app(AnalysisCallCoordinator::class)->authorize($lease, $sourceRun->id, $plan, $period);
        FinancialFixtures::claim($op);

        return $op;
    });
    app(RequestLedger::class)->capture(
        app(RequestRepository::class)->get($operation->physicalCallId),
        200,
        json_encode([
            'fixture_receipt' => 1,
            'outcome' => 'unknown',
            'cost' => null,
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => ScreeningRuntimeFixtures::raw()]]]]],
        ], JSON_THROW_ON_ERROR),
    );

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    // 2. Desktop tasks: consumed -> completed, uploaded -> uploaded & active_total
    $proc = Procurement::factory()->create();
    $doc = Document::factory()->create(['procurement_id' => $proc->id, 'platform_id' => $proc->platform_id]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $ver2 = DocumentVersion::factory()->for($doc)->create();
    $dlWorkConsumed = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(new PrepareInput($ver->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100));
    $dlWorkUploaded = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(new PrepareInput($ver2->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100));
    $blob1 = DB::table('prc_document_blobs')->where('id', $ver->blob_id)->selectRaw("id, size_bytes, encode(content_hash, 'hex') AS content_hex")->sole();
    $blob2 = DB::table('prc_document_blobs')->where('id', $ver2->blob_id)->selectRaw("id, size_bytes, encode(content_hash, 'hex') AS content_hex")->sole();

    $taskConsumedId = (string) Str::uuid7();
    $taskUploadedId = (string) Str::uuid7();
    DB::table(SchemaTables::table('tasks'))->insert([
        [
            'id' => $taskConsumedId,
            'consumer_key' => 'agelto:document',
            'consumer_ref' => $dlWorkConsumed->value->value,
            'idempotency_key' => $dlWorkConsumed->value->value,
            'operation_kind' => 'fetch_binary',
            'target_url' => 'https://example.test/1.pdf',
            'route_pool_key' => 'eis-desktop',
            'max_bytes' => 1048576,
            'status' => 'consumed',
            'attempts' => 1,
            'artifact_ref' => $blob1->id,
            'artifact_filename' => '1.pdf',
            'artifact_mime' => 'application/pdf',
            'artifact_size_bytes' => $blob1->size_bytes,
            'artifact_sha256' => DB::raw("decode('{$blob1->content_hex}', 'hex')"),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => $taskUploadedId,
            'consumer_key' => 'agelto:document',
            'consumer_ref' => $dlWorkUploaded->value->value,
            'idempotency_key' => $dlWorkUploaded->value->value,
            'operation_kind' => 'fetch_binary',
            'target_url' => 'https://example.test/2.pdf',
            'route_pool_key' => 'eis-desktop',
            'max_bytes' => 1048576,
            'status' => 'uploaded',
            'attempts' => 1,
            'artifact_ref' => $blob2->id,
            'artifact_filename' => '2.pdf',
            'artifact_mime' => 'application/pdf',
            'artifact_size_bytes' => $blob2->size_bytes,
            'artifact_sha256' => DB::raw("decode('{$blob2->content_hex}', 'hex')"),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    DB::table('prc_browsehub_task_links')->insert([
        [
            'task_id' => $taskConsumedId,
            'work_id' => $dlWorkConsumed->value->value,
            'document_id' => $doc->id,
            'task_kind' => 'document',
            'uploaded_blob_id' => $blob1->id,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'task_id' => $taskUploadedId,
            'work_id' => $dlWorkUploaded->value->value,
            'document_id' => $doc->id,
            'task_kind' => 'document',
            'uploaded_blob_id' => $blob2->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $reusedDoc = Document::factory()->create(['procurement_id' => $proc->id, 'platform_id' => $proc->platform_id]);
    $reusedVer = DocumentVersion::factory()->for($reusedDoc)->create();
    $sourceRepr = DB::table('prc_document_representations')
        ->where('id', $sourceRun->representationId)
        ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
        ->sole();
    $reusedReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $reusedVer->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
        'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => $sourceRepr->meta,
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $sourceRunRow = DB::table('prc_analysis_runs as r')
        ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
        ->where('r.id', $sourceRun->id->value)
        ->selectRaw("d.recipe_json, encode(r.representation_hash, 'hex') AS repr_hash_hex")
        ->sole();
    $reusedRunId = (string) Str::uuid7();
    $reusedRecipeHash = hash('sha256', 'r-'.$reusedRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
        'recipe_json' => $sourceRunRow->recipe_json,
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $reusedRunId,
        'document_version_id' => $reusedVer->id,
        'representation_id' => $reusedReprId,
        'representation_hash' => DB::raw("decode('{$sourceRunRow->repr_hash_hex}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'reused_content_hash',
        'publication_status' => 'unpublished',
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
        'reused_from_run_id' => $sourceRun->id->value,
    ]);

    $telemetry = app(EstimatePipelineTelemetryService::class)->snapshot();
    expect($telemetry['desktop_queue']['completed'])->toBe(1)
        ->and($telemetry['desktop_queue']['uploaded'])->toBe(1)
        ->and($telemetry['desktop_queue']['active_total'])->toBe(1)
        ->and($telemetry['dedup_reuse']['estimated_saved_unknown_calls'])->toBe(1)
        ->and($telemetry['dedup_reuse']['estimated_saved_usd'])->toBeNull();

    Livewire::test(EstimatePipelineControlPage::class)
        ->assertOk()
        ->assertSeeHtml('wire:poll.15s')
        ->assertSee('неизвестно')
        ->assertSee('1 вызовов без cost_actual')
        ->assertSee('Загружены (awaiting consumption)');

    // 3. Also verify 8-decimal accumulation precision (0.00000050 + 0.00000050 = 0.00000100, never truncated at 4 decimals)
    app()->instance(StageRegistry::class, new StageRegistry);
    [, $lease2, $window2, $period2] = ScreeningRuntimeFixtures::work();
    $sourceRun2 = $window2->run;
    $plan2 = new ProviderOperationPlan(
        new RequestIdentity($sourceRun2->recipe->hash->hex, $sourceRun2->screeningInputHash()->hex, OperationPurpose::Generate, 0, $sourceRun2->id->value),
        $sourceRun2->recipe->llm,
        FinancialFixtures::pricing(),
        $lease2->workId->value->value,
    );
    $op2 = app(ProcessTransaction::class)->run(function () use ($lease2, $sourceRun2, $plan2, $period2) {
        $op = app(AnalysisCallCoordinator::class)->authorize($lease2, $sourceRun2->id, $plan2, $period2);
        FinancialFixtures::claim($op);

        return $op;
    });
    app(RequestLedger::class)->capture(
        app(RequestRepository::class)->get($op2->physicalCallId),
        200,
        json_encode([
            'fixture_receipt' => 1,
            'outcome' => 'success',
            'cost' => '0.00000050',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => ScreeningRuntimeFixtures::raw()]]]]],
        ], JSON_THROW_ON_ERROR),
    );

    $proc2 = Procurement::factory()->create();
    $sourceRepr2 = DB::table('prc_document_representations')
        ->where('id', $sourceRun2->representationId)
        ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
        ->sole();
    $sourceRunRow2 = DB::table('prc_analysis_runs as r')
        ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
        ->where('r.id', $sourceRun2->id->value)
        ->selectRaw("d.recipe_json, encode(r.representation_hash, 'hex') AS repr_hash_hex")
        ->sole();

    foreach (['r1', 'r2'] as $tag) {
        $verLoop = DocumentVersion::factory()->for(Document::factory()->create(['procurement_id' => $proc2->id, 'platform_id' => $proc2->platform_id]))->create();
        $reprLoopId = DB::table('prc_document_representations')->insertGetId([
            'document_version_id' => $verLoop->id,
            'blob_id' => $sourceRepr2->blob_id,
            'kind' => $sourceRepr2->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr2->prep_hex}', 'hex')"),
            'content_hash' => DB::raw("decode('{$sourceRepr2->content_hex}', 'hex')"),
            'size_bytes' => $sourceRepr2->size_bytes,
            'mime' => $sourceRepr2->mime,
            'disk' => $sourceRepr2->disk,
            'storage_path' => $sourceRepr2->storage_path,
            'tool_version' => $sourceRepr2->tool_version,
            'coverage_manifest' => $sourceRepr2->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr2->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);
        $loopRunId = (string) Str::uuid7();
        $loopRecipeHash = hash('sha256', $tag.'-'.$loopRunId);
        DB::table('prc_analysis_recipes')->insertOrIgnore([
            'recipe_hash' => DB::raw("decode('{$loopRecipeHash}', 'hex')"),
            'recipe_json' => $sourceRunRow2->recipe_json,
            'created_at' => now(),
        ]);
        DB::table('prc_analysis_runs')->insert([
            'id' => $loopRunId,
            'document_version_id' => $verLoop->id,
            'representation_id' => $reprLoopId,
            'representation_hash' => DB::raw("decode('{$sourceRunRow2->repr_hash_hex}', 'hex')"),
            'recipe_schema_version' => 1,
            'recipe_hash' => DB::raw("decode('{$loopRecipeHash}', 'hex')"),
            'generation' => 1,
            'expected_document_head_generation' => 1,
            'expected_analysis_generation' => 1,
            'requested_reason' => 'reused_content_hash',
            'publication_status' => 'unpublished',
            'run_role' => 'default',
            'input_mode' => 'windowed_structured',
            'reused_from_run_id' => $sourceRun2->id->value,
        ]);
    }

    $telemetryPrecise = app(EstimatePipelineTelemetryService::class)->snapshot();
    expect($telemetryPrecise['dedup_reuse']['estimated_saved_by_currency_exact']['USD'] ?? null)->toBe('0.00000100')
        ->and($telemetryPrecise['dedup_reuse']['estimated_saved_unknown_calls'])->toBe(0);
});

test('Пауза автоанализа блокирует AnalysisFeeder/DocumentRevalidator до мутации cycle_seq/revalidation, но разрешает ручной анализ', function (): void {
    [, $lease, $window] = ScreeningRuntimeFixtures::work();
    $sourceVer = DocumentVersion::query()->findOrFail($window->run->documentVersionId);
    $sourceDoc = Document::query()->findOrFail($sourceVer->document_id);
    $sourceDoc->update(['status' => DocumentStatus::Prepared->value]);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $settings = app(PipelineConcurrencySettings::class);
    $origAn = $settings->auto_analysis_enabled;
    $settings->auto_analysis_enabled = false;
    $settings->save();

    try {
        $procurement = Procurement::factory()->create();
        $sourceRepr = DB::table('prc_document_representations')->where('id', $window->run->representationId)->sole();

        // 1. Prepared candidate whose blob is missing from storage
        $dueAt = now()->subMinutes(10);
        $docAnalysisMissing = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Prepared,
            'source_document_key' => 'src-analysis-missing-1',
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => '{"url":"https://example.test/doc-missing-1.pdf","expires_at":null}',
            'acquisition_cycle_seq' => 3,
            'next_revalidation_due_at' => $dueAt,
        ]);
        $verAnalysisMissing = DocumentVersion::factory()->for($docAnalysisMissing)->create();
        $missingBlob = DB::table('prc_document_blobs')
            ->where('id', $verAnalysisMissing->blob_id)
            ->selectRaw("id, disk, object_key, size_bytes, encode(content_hash, 'hex') AS content_hex")
            ->sole();
        Storage::disk($missingBlob->disk)->delete($missingBlob->object_key);
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $verAnalysisMissing->id,
            'blob_id' => $missingBlob->id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => $sourceRepr->preparation_recipe_hash,
            'content_hash' => DB::raw("decode('{$missingBlob->content_hex}', 'hex')"),
            'size_bytes' => $missingBlob->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $missingBlob->disk,
            'storage_path' => $missingBlob->object_key,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            LedgerFixtures::uuid(),
            ContentHash::of('prior-dl-'.$docAnalysisMissing->id),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $docAnalysisMissing->id),
            ContentHash::of('sem'),
            ContentHash::of('acc'),
            3,
            1,
            IntentState::Terminal,
        ));

        // 2. Deferred storage_unavailable prepare work whose blob is also missing (DocumentRevalidator recovery path)
        $docPrepMissing = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Downloaded,
            'source_document_key' => 'src-prep-missing-2',
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => '{"url":"https://example.test/doc-missing-2.pdf","expires_at":null}',
            'acquisition_cycle_seq' => 4,
            'next_revalidation_due_at' => $dueAt,
        ]);
        $verPrepMissing = DocumentVersion::factory()->for($docPrepMissing)->create();
        Storage::disk($verPrepMissing->disk)->delete($verPrepMissing->storage_path);
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            LedgerFixtures::uuid(),
            ContentHash::of('prior-dl-'.$docPrepMissing->id),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $docPrepMissing->id),
            ContentHash::of('sem'),
            ContentHash::of('acc'),
            4,
            1,
            IntentState::Terminal,
        ));
        $prepWork = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(
            new PrepareInput($verPrepMissing->id, app(PreparePolicy::class)->hash),
            cohort: 'manual',
            priority: 100,
        ));
        DB::table('prc_process_work')->where('id', $prepWork->value->value)->update([
            'state' => 'deferred',
            'reason_code' => 'storage_unavailable',
            'due_at' => now()->addMinute(),
        ]);

        // BOTH automatic recovery paths MUST respect auto_analysis_enabled = false and leave cycle/revalidation untouched!
        expect(app(AnalysisFeeder::class)->reconcile())->toBe(0)
            ->and(app(DocumentRevalidator::class)->recoverPreparationSources())->toBe(0)
            ->and(app(DocumentRevalidator::class)->allocate($docPrepMissing->id))->toBeNull()
            ->and(DB::table('prc_operation_intents')->where('stage', 'download')->whereIn('state', ['pending', 'active'])->count())->toBe(0)
            ->and((int) DB::table('prc_documents')->where('id', $docAnalysisMissing->id)->value('acquisition_cycle_seq'))->toBe(3)
            ->and(DB::table('prc_documents')->where('id', $docAnalysisMissing->id)->value('next_revalidation_due_at'))->not->toBeNull()
            ->and((int) DB::table('prc_documents')->where('id', $docPrepMissing->id)->value('acquisition_cycle_seq'))->toBe(4)
            ->and(DB::table('prc_documents')->where('id', $docPrepMissing->id)->value('next_revalidation_due_at'))->not->toBeNull();

        // 3. Operator-requested manual analysis obtains missing source & activates download even while auto_analysis_enabled = false!
        $manualContext = $window->run->recipe->llm;
        app(ManualDocumentAnalysis::class)->request($docAnalysisMissing->id, ProcessUuid::random(), $manualContext, $operator->id);
        app(ManualDocumentAnalysis::class)->reconcile();
        app(DocumentFeeder::class)->reconcile();

        expect(DB::table('prc_operation_intents')
            ->where('subject_kind', 'prc_documents')
            ->where('subject_id', (string) $docAnalysisMissing->id)
            ->where('stage', 'download')
            ->where('state', 'active')
            ->count())->toBe(1)
            ->and(DB::table('prc_process_work')
                ->where('stage', 'download')
                ->where('document_id', $docAnalysisMissing->id)
                ->where('state', 'ready')
                ->count())->toBe(1);

        // 4. Pre-existing pending download for a manual analysis request is activated by DocumentFeeder,
        //    while unrelated automatic pending downloads stay paused!
        $autoPendingDoc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Discovered,
            'source_document_key' => 'src-auto-pending',
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => '{"url":"https://example.test/doc-auto.pdf","expires_at":null}',
        ]);
        DB::table('prc_procurement_documents')->insert([
            'procurement_id' => $procurement->id, 'document_id' => $autoPendingDoc->id, 'observed_at' => now(),
        ]);
        $autoPendingIntent = LedgerFixtures::uuid();
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            $autoPendingIntent,
            ContentHash::of('auto-pending:'.$autoPendingIntent->value),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $autoPendingDoc->id),
            ContentHash::of('sem'),
            ContentHash::of('acc'),
            1,
            1,
            IntentState::Pending,
        ));

        $manualPendingDoc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => DocumentStatus::Discovered,
            'source_document_key' => 'src-manual-pending',
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => '{"url":"https://example.test/doc-manual.pdf","expires_at":null}',
        ]);
        DB::table('prc_procurement_documents')->insert([
            'procurement_id' => $procurement->id, 'document_id' => $manualPendingDoc->id, 'observed_at' => now(),
        ]);
        $manualPendingIntent = LedgerFixtures::uuid();
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            $manualPendingIntent,
            ContentHash::of('manual-pending:'.$manualPendingIntent->value),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $manualPendingDoc->id),
            ContentHash::of('sem'),
            ContentHash::of('acc'),
            1,
            1,
            IntentState::Pending,
        ));
        app(ManualDocumentAnalysis::class)->request($manualPendingDoc->id, ProcessUuid::random(), $manualContext, $operator->id);

        expect(app(DocumentFeeder::class)->reconcile())->toBe(1)
            ->and(DB::table('prc_operation_intents')->where('id', $manualPendingIntent->value)->value('state'))->toBe('active')
            ->and(DB::table('prc_operation_intents')->where('id', $autoPendingIntent->value)->value('state'))->toBe('pending');
    } finally {
        $settings->auto_analysis_enabled = $origAn;
        $settings->save();
    }
});

test('RetryPipelineFailuresAction фиксирует выборку до выполнения (повтор UUID не захватывает элемент #51), TopUp требует submission_id, а TelemetryService агрегирует в SQL и рендерит 8 знаков и timestamp', function (): void {
    // 1. Multi-currency 8-decimal SQL GROUP BY aggregation & non-empty discrepancy timestamp in Livewire
    [, $leaseUsd1, $winUsd1, $periodUsd1] = ScreeningRuntimeFixtures::work();
    $srcUsd1 = $winUsd1->run;
    $planUsd1 = new ProviderOperationPlan(
        new RequestIdentity($srcUsd1->recipe->hash->hex, $srcUsd1->screeningInputHash()->hex, OperationPurpose::Generate, 0, $srcUsd1->id->value),
        $srcUsd1->recipe->llm,
        FinancialFixtures::pricing(),
        $leaseUsd1->workId->value->value,
    );
    $opUsd1 = app(ProcessTransaction::class)->run(function () use ($leaseUsd1, $srcUsd1, $planUsd1, $periodUsd1) {
        $op = app(AnalysisCallCoordinator::class)->authorize($leaseUsd1, $srcUsd1->id, $planUsd1, $periodUsd1);
        FinancialFixtures::claim($op);

        return $op;
    });
    app(RequestLedger::class)->capture(
        app(RequestRepository::class)->get($opUsd1->physicalCallId),
        200,
        json_encode([
            'fixture_receipt' => 1,
            'outcome' => 'success',
            'cost' => '0.00000050',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => ScreeningRuntimeFixtures::raw()]]]]],
        ], JSON_THROW_ON_ERROR),
    );

    // Seed an EUR source call in the same ledger without wiping USD calls
    $eurAccId = 'eur-acc-'.Str::uuid7();
    $eurPeriodId = (string) Str::uuid7();
    $eurSourceDoc = Document::factory()->create();
    $eurSourceVer = DocumentVersion::factory()->for($eurSourceDoc)->create();
    $eurBlob = DB::table('prc_document_blobs')
        ->where('id', $eurSourceVer->blob_id)
        ->selectRaw("id, disk, object_key, size_bytes, encode(content_hash, 'hex') AS content_hex")
        ->sole();
    $eurReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $eurSourceVer->id,
        'blob_id' => $eurBlob->id,
        'kind' => 'text',
        'range_key' => 'complete',
        'preparation_recipe_hash' => DB::raw("decode('".hash('sha256', 'eur-prep')."', 'hex')"),
        'content_hash' => DB::raw("decode('{$eurBlob->content_hex}', 'hex')"),
        'size_bytes' => $eurBlob->size_bytes,
        'mime' => 'text/plain',
        'disk' => $eurBlob->disk,
        'storage_path' => $eurBlob->object_key,
        'tool_version' => 'test/1',
        'coverage_manifest' => '{}',
        'coverage_manifest_schema_version' => 1,
        'meta' => '{}',
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $eurRunUuid = (string) Str::uuid7();
    $eurRecipeHash = hash('sha256', 'eur-recipe-'.$eurRunUuid);
    $eurReprHash = $eurBlob->content_hex;
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$eurRecipeHash}', 'hex')"),
        'recipe_json' => json_encode(['llm' => ['provider' => 'fixture-provider', 'account' => $eurAccId, 'model' => 'eur-model']], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $eurRunUuid,
        'document_version_id' => $eurSourceVer->id,
        'representation_id' => $eurReprId,
        'representation_hash' => DB::raw("decode('{$eurReprHash}', 'hex')"),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$eurRecipeHash}', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'requested_reason' => 'eur_source',
        'publication_status' => 'unpublished',
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
    ]);
    FinalizeFixtures::authority([StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');
    $eurWorkId = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(
        new PrepareInput($eurSourceVer->id, app(PreparePolicy::class)->hash),
        cohort: 'manual',
        priority: 100,
    ));
    $eurLease = FinalizeFixtures::running($eurWorkId);
    $eurReqId = (string) Str::uuid7();
    $eurCallId = (string) Str::uuid7();
    $eurResId = (string) Str::uuid7();
    $eurProviderId = (int) DB::table('llm_providers')->where('code', 'fixture-provider')->value('id');
    DB::transaction(function () use ($eurAccId, $eurPeriodId, $eurReqId, $eurCallId, $eurResId, $eurRunUuid, $eurRecipeHash, $eurProviderId, $eurLease): void {
        DB::table('llm_budget_accounts')->insert([
            'account_id' => $eurAccId,
            'currency' => 'EUR',
            'unknown_count_threshold' => 1,
            'policy_version' => 1,
            'policy_actor' => 'fixture',
            'policy_reason' => 'test',
        ]);
        DB::table('llm_budget_periods')->insert([
            'id' => $eurPeriodId,
            'account_id' => $eurAccId,
            'currency' => 'EUR',
            'period_start' => '2026-01-01T00:00:00Z',
            'period_end' => '2099-01-01T00:00:00Z',
            'cap' => '100.00000000',
            'spent' => '0.00000000',
            'reserved' => '0.00000000',
        ]);
        DB::table('llm_provider_requests')->insert([
            'logical_request_id' => $eurReqId,
            'logical_key' => DB::raw("decode('".hash('sha256', 'eur-log-'.$eurReqId)."', 'hex')"),
            'recipe_hash' => DB::raw("decode('{$eurRecipeHash}', 'hex')"),
            'input_hash' => DB::raw("decode('".hash('sha256', 'eur-in-'.$eurReqId)."', 'hex')"),
            'purpose' => 'generate',
            'semantic_reask_ordinal' => 0,
            'replay_intent_id' => (string) Str::uuid7(),
            'state' => 'succeeded',
            'request_epoch' => 1,
            'consumer_correlation_id' => $eurLease->workId->value->value,
            'reservation_amount' => '0.00001000',
            'context_json' => '{}',
            'context_schema_version' => 1,
            'max_physical_attempts' => 1,
        ]);
        DB::table('llm_provider_calls')->insert([
            'physical_call_id' => $eurCallId,
            'logical_request_id' => $eurReqId,
            'ordinal' => 1,
            'provider_id' => $eurProviderId,
            'account_id' => $eurAccId,
            'api_surface' => 'generate',
            'model' => 'eur-model',
            'request_epoch' => 1,
            'owner_attempt_id' => $eurLease->attemptId->value,
            'owner_work_generation' => 1,
            'send_authorization_token' => $eurLease->token->value,
            'send_claimed_at' => now(),
            'usage_status' => 'known',
            'cost_estimate' => '0.00001000',
            'cost_actual' => '0.00000250',
            'receipt_state' => 'verified',
            'receipt_upload_key' => 'receipts/eur-'.$eurCallId,
            'receipt_key' => 'receipts/eur-'.$eurCallId,
            'receipt_hash' => DB::raw("decode('".hash('sha256', 'eur-rcpt-'.$eurCallId)."', 'hex')"),
            'receipt_schema_version' => 1,
            'reservation_id' => $eurResId,
        ]);
        DB::table('llm_budget_reservations')->insert([
            'id' => $eurResId,
            'operation_id' => $eurCallId,
            'period_id' => $eurPeriodId,
            'upper_bound' => '0.00001000',
            'state' => 'settled',
            'settled_amount' => '0.00000250',
            'pricing_snapshot' => '{}',
            'pricing_snapshot_schema_version' => 1,
        ]);
        DB::table('prc_analysis_llm_requests')->insert([
            'id' => (string) Str::uuid7(),
            'analysis_run_id' => $eurRunUuid,
            'work_id' => $eurLease->workId->value->value,
            'attempt_id' => $eurLease->attemptId->value,
            'logical_request_id' => $eurReqId,
            'physical_call_id' => $eurCallId,
            'expected_input_hash' => DB::raw("decode('".hash('sha256', 'eur-in-'.$eurReqId)."', 'hex')"),
            'recipe_hash' => DB::raw("decode('{$eurRecipeHash}', 'hex')"),
            'recovery_active' => false,
        ]);
    });
    $srcEur = (object) ['id' => new ProcessUuid($eurRunUuid), 'representationId' => $eurReprId];

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $proc = Procurement::factory()->create();
    $insertReusedRun = static function (object $sourceRun) use ($proc): void {
        $ver = DocumentVersion::factory()->for(Document::factory()->create(['procurement_id' => $proc->id, 'platform_id' => $proc->platform_id]))->create();
        $sourceRepr = DB::table('prc_document_representations')
            ->where('id', $sourceRun->representationId)
            ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
            ->sole();
        $reprId = DB::table('prc_document_representations')->insertGetId([
            'document_version_id' => $ver->id,
            'blob_id' => $sourceRepr->blob_id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
            'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
            'size_bytes' => $sourceRepr->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $sourceRepr->disk,
            'storage_path' => $sourceRepr->storage_path,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);
        $sourceRunRow = DB::table('prc_analysis_runs as r')
            ->join('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'r.recipe_hash')
            ->where('r.id', $sourceRun->id->value)
            ->selectRaw("d.recipe_json, encode(r.representation_hash, 'hex') AS repr_hash_hex")
            ->sole();
        $runId = (string) Str::uuid7();
        $aggRecipeHash = hash('sha256', 'agg-'.$runId);
        DB::table('prc_analysis_recipes')->insertOrIgnore([
            'recipe_hash' => DB::raw("decode('{$aggRecipeHash}', 'hex')"),
            'recipe_json' => $sourceRunRow->recipe_json,
            'created_at' => now(),
        ]);
        DB::table('prc_analysis_runs')->insert([
            'id' => $runId,
            'document_version_id' => $ver->id,
            'representation_id' => $reprId,
            'representation_hash' => DB::raw("decode('{$sourceRunRow->repr_hash_hex}', 'hex')"),
            'recipe_schema_version' => 1,
            'recipe_hash' => DB::raw("decode('{$aggRecipeHash}', 'hex')"),
            'generation' => 1,
            'expected_document_head_generation' => 1,
            'expected_analysis_generation' => 1,
            'requested_reason' => 'reused_content_hash',
            'publication_status' => 'unpublished',
            'run_role' => 'default',
            'input_mode' => 'windowed_structured',
            'reused_from_run_id' => $sourceRun->id->value,
        ]);
    };
    // 2 USD reused runs (0.00000050 * 2 = 0.00000100) + 1 EUR reused run (0.00000250)
    $insertReusedRun($srcUsd1);
    $insertReusedRun($srcUsd1);
    $insertReusedRun($srcEur);

    // Seed a discrepancy estimate with explicit updated_at so we assert rendered timestamp!
    $discDoc = Document::factory()->create(['procurement_id' => $proc->id, 'platform_id' => $proc->platform_id, 'status' => DocumentStatus::Prepared]);
    $discVer = DocumentVersion::factory()->for($discDoc)->create();
    $discEstimate = Estimate::factory()->create([
        'procurement_id' => $proc->id,
        'platform_id' => $proc->platform_id,
        'document_version_id' => $discVer->id,
        'estimate_number' => 'ЛСР-TIME-1',
        'total_amount' => '12345.00',
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
        'updated_at' => '2026-12-08 05:12:34',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $telemetry = app(EstimatePipelineTelemetryService::class)->snapshot();
    $queries = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), DB::getQueryLog());
    DB::disableQueryLog();

    $reuseAggQuery = collect($queries)->first(static fn (string $sql): bool => str_contains($sql, 'prc_analysis_llm_requests') && str_contains($sql, 'group by'));
    expect($reuseAggQuery)->not->toBeNull()
        ->and($telemetry['dedup_reuse']['estimated_saved_by_currency_exact'])->toBe([
            'EUR' => '0.00000250',
            'USD' => '0.00000100',
        ])
        ->and($telemetry['recent_discrepancy_estimates'][0]['id'] ?? null)->toBe($discEstimate->id)
        ->and($telemetry['recent_discrepancy_estimates'][0]['updated_at'] ?? '')->toBe('2026-12-08 05:12:34');

    Livewire::test(EstimatePipelineControlPage::class)
        ->assertOk()
        ->assertSee('$0.00000100')
        ->assertSee('0.00000250 EUR')
        ->assertSee('ЛСР-TIME-1')
        ->assertSee('2026-12-08 05:12:34');

    // 2. RecordLlmAccountTopUpAction requires stable non-empty submission_id before crediting
    $provider = ProviderFactory::new()->create(['code' => 'topup-req', 'driver' => 'openai']);
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'Required Submission Account',
        'budget_account_id' => 'req-sub-1',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'balance_exhausted',
        'max_concurrency' => 4,
        'active_inflight' => 0,
        'credit_deposited_micros' => 10_000_000,
        'ledger_spent_micros' => 10_000_000,
        'ledger_reserved_micros' => 0,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $topUp = app(RecordLlmAccountTopUpAction::class);
    expect(fn () => $topUp->execute($operator, $account->id, '15.00', 'Нет ID', null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $topUp->execute($operator, $account->id, '15.00', 'Пустой ID', '   '))->toThrow(InvalidArgumentException::class)
        ->and($account->fresh()->credit_deposited_micros)->toBe(10_000_000);

    // Direct Livewire call without submissionId also rejects without crediting
    Livewire::test(EstimatePipelineControlPage::class)
        ->call('recordAccountTopUp', $account->id, '15.00', 'Без submission_id')
        ->assertNotified('Требуется стабильный идентификатор операции пополнения (submission_id).');
    expect($account->fresh()->credit_deposited_micros)->toBe(10_000_000);

    // Header action form generates submission_id on open and credits once
    Livewire::test(EstimatePipelineControlPage::class)
        ->callAction('recordTopUp', [
            'account_id' => $account->id,
            'amount_usd' => '15.00',
            'reason' => 'Оплата через форму',
        ])
        ->assertHasNoActionErrors();
    expect($account->fresh()->credit_deposited_micros)->toBe(25_000_000);

    // 3. RetryPipelineFailuresAction freezes selection under bulk command UUID (replay NEVER grabs item #51!)
    $failureOutcome = new StageFailedItem(ItemFailureReason::ContractRejected, new ArtifactRef('fixture', 'results/f51', LedgerFixtures::hash('result:f51')));

    $workIds = [];
    for ($i = 1; $i <= 51; $i++) {
        $d = Document::factory()->create(['procurement_id' => $proc->id, 'platform_id' => $proc->platform_id, 'status' => DocumentStatus::Prepared]);
        $v = DocumentVersion::factory()->for($d)->create();
        $w = app(ProcessTransaction::class)->run(fn () => ExecutionFixtures::store(new PrepareInput($v->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100));
        app(WorkFinalizer::class)->finish(FinalizeFixtures::running($w), $failureOutcome);
        while (ExecutionFixtures::work($w)->state === 'deferred') {
            app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($w), $failureOutcome);
        }
        // Make item #1 oldest so limit(50) orderByDesc(updated_at) leaves item #1 as #51
        DB::table('prc_process_work')->where('id', $w->value->value)->update(['updated_at' => now()->subMinutes(100 - $i)]);
        $workIds[$i] = $w->value->value;
    }

    $leftOutWorkId = $workIds[1];
    $bulkCmd1 = ProcessUuid::random();
    $batch1 = app(RetryPipelineFailuresAction::class)->execute($operator, $bulkCmd1, 'Batch 1');
    expect($batch1['retried_work_items'])->toBe(50)
        ->and(DB::table('prc_process_work')->where('work_identity->manual_retry->retry_of_work_id', $leftOutWorkId)->count())->toBe(0);

    // Replay exact SAME $bulkCmd1 -> MUST NOT grab #51 and MUST NOT create duplicate retries!
    $replayBatch1 = app(RetryPipelineFailuresAction::class)->execute($operator, $bulkCmd1, 'Replay Batch 1');
    expect($replayBatch1['retried_work_items'])->toBe(50)
        ->and(DB::table('prc_process_work')->where('work_identity->manual_retry->retry_of_work_id', $leftOutWorkId)->count())->toBe(0)
        ->and(DB::table('prc_process_work')->whereRaw("work_identity->'manual_retry'->>'retry_of_work_id' IS NOT NULL")->count())->toBe(50);

    // New bulk command UUID DOES pick up the remaining item #51!
    $bulkCmd2 = ProcessUuid::random();
    $batch2 = app(RetryPipelineFailuresAction::class)->execute($operator, $bulkCmd2, 'Batch 2');
    expect($batch2['retried_work_items'])->toBe(1)
        ->and(DB::table('prc_process_work')->where('work_identity->manual_retry->retry_of_work_id', $leftOutWorkId)->count())->toBe(1);
});

test('RetryPipelineFailuresAction перезапускает расхождения через маршрутизацию, а не через профиль окружения', function (): void {
    [, $publishedRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $version = DocumentVersion::query()->findOrFail($publishedRun->document_version_id);
    $document = Document::query()->findOrFail($version->document_id);
    $procurement = Procurement::factory()->create();
    $document->update([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'current_version_id' => $version->id,
    ]);
    DB::table('prc_platforms')->where('id', $procurement->platform_id)->update(['is_public' => true]);
    DB::table('prc_document_versions')->where('id', $version->id)->update(['published_analysis_run_id' => $publishedRun->id]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $version->id,
        'analysis_id' => null,
        'analysis_run_id' => $publishedRun->id,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);
    // The published run's follow-up work is still queued; retry skips versions with an active run.
    DB::table('prc_process_work')
        ->whereIn('state', ['ready', 'admitted', 'running', 'deferred', 'blocked'])
        ->update(['state' => 'succeeded']);

    $envProfile = new PinnedLlmContext('gemini', 'default-account', 'v1beta', 'env-model', 'route/1', [], []);
    $routed = new PinnedLlmContext('gemini', 'routed-account', 'v1beta', 'routed-model', 'route/1', [], []);
    $profile = new RequestProfile('fixture.default', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($envProfile, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        preferred: true,
    );
    $this->app->instance(AnalysisTargetSelector::class, new readonly class($routed) implements AnalysisTargetSelector
    {
        public function __construct(private PinnedLlmContext $context) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            return $this->context;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            return $this->context;
        }
    });

    $result = app(RetryPipelineFailuresAction::class)->execute($operator, ProcessUuid::random(), 'Повтор расхождений');

    expect($result['requeued_discrepancy_estimates'])->toBe(1);
    $models = DB::table('prc_process_runs')
        ->where('id', '!=', (string) $publishedRun->id)
        ->pluck('configuration_snapshot')
        ->map(static fn (mixed $snapshot): mixed => is_string($snapshot) ? json_decode($snapshot, true) : null)
        ->all();
    expect(json_encode($models))->toContain('routed-model')
        ->and(json_encode($models))->not->toContain('env-model');
});

test('RetryPipelineFailuresAction возвращает причины пропуска при отсутствии представления и исчерпании маршрутов', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $procurement = Procurement::factory()->create();
    DB::table('prc_platforms')->where('id', $procurement->platform_id)->update(['is_public' => true]);

    // Документ без подготовленного представления -> missing_representation
    $docNoRepr = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verNoRepr = DocumentVersion::factory()->for($docNoRepr)->create();
    $docNoRepr->update(['current_version_id' => $verNoRepr->id]);
    $analysisNoRepr = Analysis::factory()->create([
        'document_version_id' => $verNoRepr->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verNoRepr->id,
        'analysis_id' => $analysisNoRepr->id,
        'analysis_run_id' => null,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);

    // Документ с представлением, но маршруты ИИ исчерпаны -> routes_exhausted
    $docNoRoute = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verNoRoute = DocumentVersion::factory()->for($docNoRoute)->create();
    $docNoRoute->update(['current_version_id' => $verNoRoute->id]);
    DocumentRepresentation::factory()->create([
        'document_version_id' => $verNoRoute->id,
        'kind' => RepresentationKind::Text,
        'range_key' => 'complete',
        'coverage_manifest' => '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"complete":true}',
    ]);
    $analysisNoRoute = Analysis::factory()->create([
        'document_version_id' => $verNoRoute->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verNoRoute->id,
        'analysis_id' => $analysisNoRoute->id,
        'analysis_run_id' => null,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
    ]);

    $this->app->instance(AnalysisTargetSelector::class, new readonly class implements AnalysisTargetSelector
    {
        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            throw new OperationDenied('no_routes');
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            throw new OperationDenied('no_routes');
        }
    });

    $result = app(RetryPipelineFailuresAction::class)->execute($operator, ProcessUuid::random(), 'Проверка причин пропуска');

    expect($result['skipped'])->toBe(2)
        ->and($result['skip_reasons'])->toBe([
            'routes_exhausted' => 1,
            'missing_representation' => 1,
        ]);
});
