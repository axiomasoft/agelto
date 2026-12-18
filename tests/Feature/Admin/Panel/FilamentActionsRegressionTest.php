<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Filament\Pages\FinalPromptPage;
use App\Filament\Resources\Procurement\Ai\Fixtures\Pages\CreateFixture;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\Pages\CompareEstimateRunsPage;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\CandidateRunsRelationManager;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Resources\Procurement\Process\Work\Pages\ListWorkItems;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Process\WorkItem;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\ControLlm\AgentHub\SyncAgentHubCatalogJob;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Fixture\FixtureUploader;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Filament\Resources\ExecutionTargets\Pages\ListExecutionTargets;
use ControLlm\Filament\Resources\Providers\Pages\CreateProvider;
use ControLlm\Filament\Resources\Providers\Pages\EditProvider;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Database\Factories\Llm\ProviderFactory;
use Filament\Forms\Components\TextInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;

use function Pest\Laravel\actingAs;

/**
 * Создаёт пару опубликованных разборов сметы (основной + кандидат) через штатный pipeline.
 *
 * @return array{Estimate, Estimate, string, string}
 */
function uiAuditPublishedCandidatePair(): array
{
    [, $lease, $input, $window] = PublicationRuntimeFixtures::ready();
    app(WorkFinalizer::class)->finish($lease, app(PublicationHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $basis = $window->run;

    $period = DB::table('llm_budget_periods')->soleValue('id');
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connection = new AnalysisProviderConnection($basis->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret');
    app(AnalysisProviderConnections::class)->register($connection, name: 'local');

    $runA = $basis->id->value;
    $runB = app(LaunchCandidateAnalysisAction::class)->launch(
        new CandidateLaunchCommand(ProcessUuid::random()->value, $basis->documentVersionId, $runA, AnalysisInputMode::WindowedStructured, 'local'),
    );

    $windowId = DB::table('prc_analysis_windows')->where('run_id', $runB)->soleValue('id');
    assert(is_string($windowId));
    $analyses = app(AnalysisRepository::class);
    $candWindow = $analyses->windowsForRun($analyses->getRun(new ProcessUuid($runB)))[$windowId];
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_window_id', $windowId)->soleValue('id')));
    $candLease = FinalizeFixtures::running($work);
    $rawB = str_replace('9007199254740993.01', '112.34', AiFixtures::raw());
    ExtractionRuntimeFixtures::capture($candLease, $candWindow, $period, $rawB);
    $extInput = new ExtractionWindowInput($candWindow->run->id, $candWindow->windowKey, $candWindow->run->recipe->hash);
    app(WorkFinalizer::class)->finish($candLease, app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($candLease)));
    $candLease2 = FinalizeFixtures::running($work);
    app(WorkFinalizer::class)->finish($candLease2, app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($candLease2)));

    $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_run_id', $runB)->where('stage', StageCode::Publication->value)->soleValue('id')));
    $pubLease = FinalizeFixtures::running($pubWork);
    app(WorkFinalizer::class)->finish($pubLease, app(PublicationHandler::class)->execute(
        new PublicationInput($candWindow->run->id, $candWindow->run->recipe->hash, 1),
        app(ExecutionContextFactory::class)->open($pubLease),
    ));

    $estimateA = Estimate::query()->where('analysis_run_id', $runA)->sole();
    $estimateB = Estimate::query()->where('analysis_run_id', $runB)->sole();

    return [$estimateA, $estimateB, $runA, $runB];
}

test('ListExecutionTargets ставит SyncAgentHubCatalogJob в очередь без синхронного HTTP и ре-авторизует права', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections' => ['default' => ['base_url' => 'https://hub.example.test']],
    ]);

    Queue::fake();
    Http::preventStrayRequests();

    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    actingAs($admin);

    Livewire::test(ListExecutionTargets::class)
        ->assertSuccessful()
        ->assertSee('Синхронизировать с AgentHub')
        ->callAction('syncAgentHub', ['connection' => 'default'])
        ->assertHasNoActionErrors()
        ->assertNotified('Синхронизация каталога AgentHub (default) поставлена в очередь');

    Queue::assertPushed(SyncAgentHubCatalogJob::class, fn (SyncAgentHubCatalogJob $job): bool => $job->connectionId === 'default');
    Http::assertNothingSent();

    // Отзыв прав в середине сессии → Livewire action возвращает 403.
    $component = Livewire::test(ListExecutionTargets::class)
        ->mountAction('syncAgentHub')
        ->set('mountedActions.0.data.connection', 'default');
    $admin->removeRole(SuperAdminRole::class);

    $component->callMountedAction()->assertForbidden();
    Queue::assertPushed(SyncAgentHubCatalogJob::class, 1);
    Http::assertNothingSent();
});

test('ListExecutionTargets отклоняет незарегистрированное соединение и скрывает синхронизацию при выключенном AgentHub', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections' => ['default' => ['base_url' => 'https://hub.example.test']],
    ]);

    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    actingAs($admin);

    Livewire::test(ListExecutionTargets::class)
        ->callAction('syncAgentHub', ['connection' => 'missing'])
        ->assertHasActionErrors(['connection']);

    config(['llm.agenthub.enabled' => false]);
    Livewire::test(ListExecutionTargets::class)
        ->assertSuccessful()
        ->assertActionHidden('syncAgentHub')
        ->assertDontSee('Синхронизировать с AgentHub');

    Queue::assertNotPushed(SyncAgentHubCatalogJob::class);
    Http::assertNothingSent();
});

test('ExecutionTarget и ViewEstimate не падают на null model/allowed_efforts и ре-авторизуют launchCandidate', function (): void {
    config(['llm.agenthub.enabled' => true]);

    $provider = ProviderFactory::new()->create();

    $account = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'budget_account_id' => 'test-hub-budget',
        'label' => 'Test Hub Account',
        'execution_via' => 'agenthub',
        'remote_connection_id' => 'default',
        'remote_provider' => 'openai',
        'billing_mode' => 'subscription',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $model = LlmModel::query()->create([
        'model_key' => 'gpt-5.4-mini',
        'vendor' => 'openai',
        'complexity_tier' => 'standard',
        'display_name' => 'GPT 5.4 Mini',
        'family' => 'gpt-5',
        'allowed_efforts' => [],
        'capabilities' => [],
        'pricing' => [],
        'context_window_tokens' => 128000,
        'max_output_tokens' => 16384,
    ]);

    $target = ExecutionTarget::query()->create([
        'id' => (string) Str::uuid7(),
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gpt-5.4-mini',
        'quota_group' => 'default',
        'allowed_efforts' => [],
        'availability' => 'available',
        'priority' => 10,
        'is_available_remote' => true,
        'locally_enabled' => true,
        'synced_at' => now(),
    ]);

    // Сиротский target без загруженной model не падает с null dereference.
    $orphan = clone $target;
    $orphan->setRelation('model', null);

    expect($orphan->effectiveAllowedEfforts())->toBe([])
        ->and($orphan->effectiveContextWindow())->toBe(0)
        ->and($orphan->effectiveCapabilities())->toBe([])
        ->and($orphan->effectivePricing())->toBe([]);

    [, $run] = AiUiFixtures::accepted();
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection(new PinnedLlmContext('gemini', 'default', 'v1beta', 'gemini-2.5-flash', 'route/1', [], []), 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'local',
    );

    $operator = User::factory()->create();
    $operator->assignRole([AnalystRole::class, OperatorRole::class]);
    actingAs($operator);

    $estimate = Estimate::factory()->create([
        'analysis_id' => null,
        'document_version_id' => $run->document_version_id,
        'analysis_run_id' => $run->id,
    ]);

    $view = Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->mountAction('launchCandidate')
        ->set('mountedActions.0.data.profile', 'local');

    // Отзыв роли с правом AnalysisPermission::Create → launchCandidate блокируется/скрывается и не создаёт прогон; отзыв роли просмотра → 404 (запись скрыта FilamentGate::visible).
    $operator->removeRole(OperatorRole::class);

    $view->callMountedAction()
        ->assertOk()
        ->assertNotNotified()
        ->assertActionHidden('launchCandidate');

    expect(AnalysisRun::query()->count())->toBe(1);

    $operator->removeRole(AnalystRole::class);
    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])->assertNotFound();
});

test('CompareEstimateRunsPage и SelectPrimaryAction безопасны при null runs, экранируют XSS и редиректят на новую основную смету', function (): void {
    [$estimateA, $estimateB, $runA, $runB] = uiAuditPublishedCandidatePair();

    // Добавляем XSS в название позиции для проверки экранирования на CompareEstimateRunsPage.
    Item::query()->where('estimate_id', $estimateA->id)->limit(1)->update([
        'name' => 'Позиция <script>alert("cmp")</script>',
    ]);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    // 1. CompareEstimateRunsPage: XSS экранирован и повторный рендер при отсутствующем left/right summary не падает.
    $compare = Livewire::withQueryParams(['right_run_id' => $runB])
        ->test(CompareEstimateRunsPage::class, ['record' => $estimateA->id])
        ->assertSuccessful()
        ->assertDontSee('<script>alert("cmp")</script>', escape: false)
        ->assertSee('alert("cmp")');

    // Проверяем рендер compare-runs.blade.php при left === null и right === null (null-safety UI-2).
    $template = file_get_contents(resource_path('views/filament/resources/estimates/compare-runs.blade.php'));
    $innerBlade = str_replace(['<x-filament-panels::page>', '</x-filament-panels::page>'], '', (string) $template);
    $nullHtml = Blade::render($innerBlade, [
        'left' => null,
        'right' => null,
        'rows' => new Paginator([], 50),
        'totals' => collect(),
    ]);
    expect($nullHtml)->toContain('Сводка разборов')
        ->and($nullHtml)->toContain('В разборах нет позиций.');

    // 2. SelectPrimaryAction из CandidateRunsRelationManager редиректит на НОВУЮ смету ($estimateB), а не на старую ($estimateA).
    Livewire::test(CandidateRunsRelationManager::class, [
        'ownerRecord' => $estimateA,
        'pageClass' => ViewEstimate::class,
    ])
        ->callTableAction('selectPrimary', $runB)
        ->assertNotified('Основная смета выбрана')
        ->assertRedirect(EstimateResource::getUrl('view', ['record' => $estimateB]));

    expect($estimateA->documentVersion()->sole()->published_analysis_run_id)->toBe($runB);

    // 3. Отзыв роли перед вызовом SelectPrimaryAction → 403.
    $mounted = Livewire::test(CandidateRunsRelationManager::class, [
        'ownerRecord' => $estimateB,
        'pageClass' => ViewEstimate::class,
    ])->mountTableAction('selectPrimary', $runA);

    $operator->removeRole(OperatorRole::class);

    $mounted->callMountedTableAction()->assertForbidden();
});

test('ItemsRelationManager не падает на неизвестной причине, сохраняет validator notes, экранирует XSS и форматирует валюту сметы', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $estimate = Estimate::factory()->create(['currency' => 'USD']);

    $unknownReasonItem = Item::factory()->for($estimate)->create([
        'name' => 'Позиция с новой причиной',
        'unit_price_curr' => '12.50',
        'total_price_curr' => '25.00',
        'quality' => [
            'model' => 'broken-non-array-payload',
            'validator' => [
                'reasons' => ['future_unknown_reason', RowQualityReason::NumberingGap->value],
                'notes' => ['Проверка суммы <script>alert(1)</script>'],
            ],
        ],
    ]);

    Livewire::test(ItemsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$unknownReasonItem])
        ->assertSee('future_unknown_reason')
        ->assertSee('Проверка суммы')
        ->assertDontSee('<script>alert(1)</script>', escape: false)
        ->assertSee('$')
        ->assertDontSee('₽');
});

test('FixtureUploader загружает не-сметы без 500, инкрементирует код и закрывает файловый дескриптор в finally', function (): void {
    Storage::fake('local');
    Storage::fake('estimates');

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    Livewire::test(CreateFixture::class)
        ->fillForm([
            'source' => UploadedFile::fake()->createWithContent('techspec-1.pdf', "%PDF-1.4\n% pdf-payload-1\n%%EOF\n"),
            'title' => 'Техзадание 1',
            'document_type' => AiDocumentType::TechSpec->value,
            'owner_document_type' => AiDocumentType::TechSpec->value,
            'type_profile' => [],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateFixture::class)
        ->fillForm([
            'source' => UploadedFile::fake()->createWithContent('techspec-2.pdf', "%PDF-1.4\n% pdf-payload-2\n%%EOF\n"),
            'title' => 'Техзадание 2',
            'document_type' => AiDocumentType::TechSpec->value,
            'owner_document_type' => AiDocumentType::TechSpec->value,
            'type_profile' => [],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $codes = Fixture::query()->orderBy('id')->pluck('code')->all();
    expect($codes)->toBe(['NEG-PDF-TECHSPEC-001', 'NEG-PDF-TECHSPEC-002']);

    // Проверяем гарантированное закрытие stream в finally даже при исключении Storage::put().
    $tempPath = tempnam(sys_get_temp_dir(), 'fixture_fd_test_');
    file_put_contents($tempPath, "%PDF-1.4\n% fd-leak-check-payload\n%%EOF\n");
    $stream = fopen($tempPath, 'rb');
    expect(is_resource($stream))->toBeTrue();

    $mockFile = Mockery::mock(TemporaryUploadedFile::class);
    $mockFile->shouldReceive('getRealPath')->andReturn($tempPath);
    $mockFile->shouldReceive('getClientOriginalExtension')->andReturn('pdf');
    $mockFile->shouldReceive('readStream')->andReturn($stream);

    $estimatesDiskMock = Mockery::mock();
    $estimatesDiskMock->shouldReceive('put')->andThrow(new RuntimeException('Simulated S3 failure'));

    Storage::shouldReceive('disk')->with('estimates')->andReturn($estimatesDiskMock);

    try {
        expect(fn () => app(FixtureUploader::class)->upload(
            file: $mockFile,
            title: 'FD leak check',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        ))->toThrow(RuntimeException::class, 'Simulated S3 failure');

        // После исключения поток ОБЯЗАН быть закрыт (is_resource($stream) === false).
        expect(is_resource($stream))->toBeFalse();
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        @unlink($tempPath);
    }
});

test('ProviderForm использует TextInput, unique(ignoreRecord) и SafeUrl на base_url', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    actingAs($admin);

    $existing = ProviderFactory::new()->create([
        'code' => 'openai-main',
        'driver' => 'openai',
        'base_url' => 'https://api.openai.com/v1',
    ]);

    Livewire::test(CreateProvider::class)
        ->assertFormFieldExists('code', fn ($field): bool => $field instanceof TextInput)
        ->assertFormFieldExists('driver', fn ($field): bool => $field instanceof TextInput)
        ->fillForm([
            'code' => 'openai-main',
            'driver' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
        ])
        ->call('create')
        ->assertHasFormErrors(['code']);

    foreach (['ftp://api.example.com', 'https://user:pass@api.example.com', 'https://api.example.com/#frag'] as $unsafeUrl) {
        Livewire::test(CreateProvider::class)
            ->fillForm([
                'code' => 'unsafe-provider',
                'driver' => 'openai',
                'base_url' => $unsafeUrl,
            ])
            ->call('create')
            ->assertHasFormErrors(['base_url']);
    }

    // Редактирование существующего провайдера с тем же code проходит благодаря ignoreRecord: true.
    Livewire::test(EditProvider::class, ['record' => $existing->getKey()])
        ->fillForm([
            'code' => 'openai-main',
            'driver' => 'openai',
            'base_url' => 'https://api.openai.com/v2',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($existing->fresh()->base_url)->toBe('https://api.openai.com/v2');
});

test('FinalPromptPage не показывает пустую колонку Request, экранирует XSS и ре-авторизует select', function (): void {
    [, $run,, $call] = AiUiFixtures::accepted(tags: ['<script>alert(42)</script>']);

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $page = Livewire::test(FinalPromptPage::class, ['run' => $run->id])
        ->assertSuccessful()
        ->callTableAction('select', $call)
        ->assertDontSee('>Request<', escape: false)
        ->assertDontSee('<script>alert(42)</script>', escape: false)
        ->assertSee('alert(42)');

    // Отзыв роли → повторный вход запрещён (403) и selectedCall() fail-closed возвращает null.
    $analyst->removeRole(AnalystRole::class);

    Livewire::test(FinalPromptPage::class, ['run' => $run->id])->assertForbidden();
    expect($page->instance()->selectedCall())->toBeNull();
});

test('OperatorActionInput поддерживает кастомное поле версии, проверяет подпись и WorkItemsTable выполняет retry_failed_item', function (): void {
    // 1. OperatorActionInput: без аутентификации — AuthorizationException (не LogicException).
    Auth::logout();
    expect(fn () => OperatorActionInput::issue('retry_failed_item', 'id-1', 3))
        ->toThrow(AuthorizationException::class);

    // 2. Создаём реальную failed_item задачу через штатный финализатор процесса.
    FinalizeFixtures::authority([StageCode::Detail]);
    $workId = ExecutionFixtures::detailWork();
    $failure = new StageFailedItem(ItemFailureReason::ContractRejected, new ArtifactRef('fixture', 'reject', LedgerFixtures::hash('ui2-retry')));
    foreach ([1, 2, 3] as $attempt) {
        $lease = $attempt === 1 ? FinalizeFixtures::running($workId) : FinalizeFixtures::rerun($workId);
        app(WorkFinalizer::class)->finish($lease, $failure);
    }

    $failedWork = WorkItem::query()->findOrFail($workId->value->value);
    $readyWork = WorkItem::query()->findOrFail(ExecutionFixtures::detailWork()->value->value);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    // Проверяем подпись и верификацию.
    $validToken = OperatorActionInput::issue('pause', 'scope-1', 7);
    expect(OperatorActionInput::version('pause', 'scope-1', $validToken))->toBe(7)
        ->and(OperatorActionInput::version('pause', 'scope-1', $validToken.'tampered'))->toBeNull();

    // retry_failed_item виден только для FailedItem, скрыт для Ready.
    Livewire::test(ListWorkItems::class)
        ->assertTableActionVisible('retry_failed_item', $failedWork)
        ->assertTableActionHidden('retry_failed_item', $readyWork)
        ->callTableAction('retry_failed_item', $failedWork, data: [
            'reason' => 'Повтор после правки парсера',
            OperatorActionInput::FIELD => OperatorActionInput::issue('retry_failed_item', $failedWork->id, $failedWork->transition_seq),
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Создана новая работа');

    expect(WorkItem::query()->where('stage', StageCode::Detail->value)->where('state', 'ready')->count())->toBeGreaterThanOrEqual(2)
        ->and(DB::table('prc_process_transitions')->where('work_id', $failedWork->id)->where('reason_code', 'manual_retry')->exists())->toBeTrue();

    // Отзыв прав → Livewire action retry_failed_item возвращает 403.
    $failedWork2Id = ExecutionFixtures::detailWork();
    foreach ([1, 2, 3] as $attempt) {
        $lease = $attempt === 1 ? FinalizeFixtures::running($failedWork2Id) : FinalizeFixtures::rerun($failedWork2Id);
        app(WorkFinalizer::class)->finish($lease, $failure);
    }
    $failedWork2 = WorkItem::query()->findOrFail($failedWork2Id->value->value);

    $mounted = Livewire::test(ListWorkItems::class)
        ->mountTableAction('retry_failed_item', $failedWork2)
        ->set('mountedActions.0.data.reason', 'Неавторизованный повтор')
        ->set('mountedActions.0.data.'.OperatorActionInput::FIELD, OperatorActionInput::issue('retry_failed_item', $failedWork2->id, $failedWork2->transition_seq));
    $operator->removeRole(OperatorRole::class);

    $mounted->callMountedTableAction()->assertForbidden();
});
