<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Filament\Pages\EstimatePipelineControlPage;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Ai\Fixtures\Pages\ViewFixture;
use App\Filament\Resources\Procurement\Ai\Fixtures\RelationManagers\RunsRelationManager;
use App\Filament\Resources\Procurement\Ai\PromptSuggestions\PromptSuggestionResource;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Pages\CreateCrawler;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Pages\ListCrawlers;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Filament\Resources\Procurement\Documents\RelationManagers\AnalysisHistoryRelationManager;
use App\Filament\Resources\Procurement\Documents\RelationManagers\ChildDocumentsRelationManager;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\OperationLogs\OperationLogResource;
use App\Filament\Resources\Procurement\Platform\ParsingRuleSets\ParsingRuleSetResource;
use App\Filament\Resources\Procurement\Platform\StatusMappings\StatusMappingResource;
use App\Filament\Resources\Procurement\Process\ControlScopes\Pages\ListControlScopes;
use App\Filament\Resources\Procurement\Process\Incidents\IncidentResource;
use App\Filament\Resources\Procurement\Process\Incidents\Pages\ListIncidents;
use App\Filament\Resources\Procurement\Process\Runs\Pages\ListProcessRuns;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager as ProcurementDocumentsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\RevisionsRelationManager;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\FixturePermission;
use App\Guards\Admin\Permissions\Procurement\OperationLogPermission;
use App\Guards\Admin\Permissions\Procurement\ParsingRuleSetPermission;
use App\Guards\Admin\Permissions\Procurement\PromptSuggestionPermission;
use App\Guards\Admin\Permissions\Procurement\StatusMappingPermission;
use App\Guards\Admin\Policies\Procurement\AnalysisPolicy;
use App\Guards\Admin\Policies\Procurement\EstimatePolicy;
use App\Guards\Admin\Policies\Procurement\FixturePolicy;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Process\ControlScope;
use App\Models\Procurement\Process\Incident;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use Carbon\CarbonImmutable;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use Database\Factories\Platforms\Eis\EisCrawlerFactory;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProviderReportFixtures;

use function Pest\Laravel\actingAs;

function insertCanonicalRunRow(int $documentVersionId, int $representationId, int $generation): AnalysisRun
{
    $id = (string) Str::uuid7();
    $recipeHashHex = hash('sha256', "run-{$documentVersionId}-{$generation}-{$id}");

    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), '{}'::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipeHashHex],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs
            (id, document_version_id, representation_id, representation_hash, recipe_schema_version,
             recipe_hash, generation, expected_document_head_generation, expected_analysis_generation,
             requested_reason, publication_status)
         SELECT ?, r.document_version_id, r.id, r.content_hash, 1, decode(?, 'hex'), ?, 1, ?, 'ui-audit-test', 'pending'
         FROM prc_document_representations r
         WHERE r.id = ?",
        [$id, $recipeHashHex, $generation, $generation, $representationId],
    );

    return AnalysisRun::query()->findOrFail($id);
}

test('AnalysisPolicy, EstimatePolicy и FixturePolicy реализуют view(?Model) и FiltersAccessQueries', function (): void {
    $allowed = User::factory()->create();
    $allowed->grantPermission(AnalysisPermission::View);
    $allowed->grantPermission(EstimatePermission::View);
    $allowed->grantPermission(FixturePermission::View);

    $denied = User::factory()->create();

    $analysis = Analysis::factory()->create();
    $estimate = Estimate::factory()->create();
    $fixture = Fixture::factory()->create();
    $item = Item::factory()->for($estimate)->create();
    $correction = Correction::factory()->for($analysis)->create();
    $version = DocumentVersion::factory()->create();
    $representation = DocumentRepresentation::factory()->for($version, 'version')->create();
    $run = insertCanonicalRunRow($version->id, $representation->id, 1);

    $analysisPolicy = new AnalysisPolicy;
    $estimatePolicy = new EstimatePolicy;
    $fixturePolicy = new FixturePolicy;

    expect($analysisPolicy)->toBeInstanceOf(FiltersAccessQueries::class)
        ->and($estimatePolicy)->toBeInstanceOf(FiltersAccessQueries::class)
        ->and($fixturePolicy)->toBeInstanceOf(FiltersAccessQueries::class)
        ->and($analysisPolicy->view($allowed, $analysis))->toBeTrue()
        ->and($analysisPolicy->view($allowed, $correction))->toBeTrue()
        ->and($analysisPolicy->view($denied, $analysis))->toBeFalse()
        ->and($estimatePolicy->view($allowed, $estimate))->toBeTrue()
        ->and($estimatePolicy->view($allowed, $item))->toBeTrue()
        ->and($estimatePolicy->view($allowed, $run))->toBeTrue()
        ->and($estimatePolicy->view($denied, $estimate))->toBeFalse()
        ->and($fixturePolicy->view($allowed, $fixture))->toBeTrue()
        ->and($fixturePolicy->view($allowed, $run))->toBeTrue()
        ->and($fixturePolicy->view($denied, $fixture))->toBeFalse();
});

test('ресурсы без ручных can* overrides управляются строго через AzGuard', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $guest = User::factory()->create();
    actingAs($guest);

    expect(OperationLogResource::canViewAny())->toBeFalse()
        ->and(PromptSuggestionResource::canViewAny())->toBeFalse()
        ->and(ParsingRuleSetResource::canViewAny())->toBeFalse()
        ->and(StatusMappingResource::canCreate())->toBeFalse();

    $granted = User::factory()->create();
    $granted->grantPermission(OperationLogPermission::ViewAny);
    $granted->grantPermission(PromptSuggestionPermission::ViewAny);
    $granted->grantPermission(ParsingRuleSetPermission::ViewAny);
    $granted->grantPermission(StatusMappingPermission::Create);
    actingAs($granted);

    expect(OperationLogResource::canViewAny())->toBeTrue()
        ->and(OperationLogResource::canCreate())->toBeFalse()
        ->and(PromptSuggestionResource::canViewAny())->toBeTrue()
        ->and(ParsingRuleSetResource::canViewAny())->toBeTrue()
        ->and(StatusMappingResource::canCreate())->toBeTrue();
});

test('IncidentResource::getNavigationBadge() не шлёт SQL-запросов без прав и возвращает счётчик при наличии прав', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $id = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(fn () => app(IncidentRepository::class)->open(
        LedgerFixtures::hash('badge-check'),
        'acquisition',
        'operator_test',
        [],
        $id,
        LedgerFixtures::uuid(),
        LedgerFixtures::uuid(),
    ));

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    // Прогреваем кэш прав до замера.
    IncidentResource::canViewAny();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $badgeForAnalyst = IncidentResource::getNavigationBadge();
    $queriesForAnalyst = DB::getQueryLog();
    DB::disableQueryLog();

    expect($badgeForAnalyst)->toBeNull()
        ->and($queriesForAnalyst)->toBeEmpty();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    expect(IncidentResource::getNavigationBadge())->toBe('1');
});

test('AnalysesTable не обходит AzGuard через authorize(true) при отсутствии analysis.view', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $viewAnyOnly = User::factory()->create();
    $viewAnyOnly->grantPermission(AnalysisPermission::ViewAny);
    actingAs($viewAnyOnly);

    $analysis = Analysis::factory()->create();

    expect(AnalysisResource::canViewAny())->toBeTrue()
        ->and(AnalysisResource::canView($analysis))->toBeFalse();

    // Без analysis.view видимость AzGuard скрывает записи и view action недоступен.
    Livewire::test(ListAnalyses::class)
        ->assertSuccessful()
        ->assertCanNotSeeTableRecords([$analysis]);
});

test('cross-links на закупки в EstimatesTable и EstimateInfolist скрыты без права procurement.view_any', function (): void {
    $estimateOnly = User::factory()->create();
    $estimateOnly->grantPermission(EstimatePermission::ViewAny);
    $estimateOnly->grantPermission(EstimatePermission::View);
    actingAs($estimateOnly);

    $estimate = Estimate::factory()->create();
    $procurementUrlSegment = '/admin/procurement/procurements/'.$estimate->procurement_id;

    Livewire::test(ListEstimates::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$estimate])
        ->assertDontSee($procurementUrlSegment, escape: false);

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->assertDontSee($procurementUrlSegment, escape: false);
});

test('Livewire-мутации на ViewAnalysis, CrawlersTable, IncidentsTable, ControlScopesTable и страницах ре-авторизуют права (403)', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $analysis = Analysis::factory()->create(['step' => AnalysisStep::Screening->value]);
    $viewAnalysis = Livewire::test(ViewAnalysis::class, ['record' => $analysis->getKey()])
        ->assertSuccessful()
        ->mountAction('approve');

    $crawler = EisCrawlerFactory::new()->create(['is_active' => true]);
    $crawlersList = Livewire::test(ListCrawlers::class)
        ->assertSuccessful()
        ->mountTableAction('start', $crawler);

    $incidentId = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(fn () => app(IncidentRepository::class)->open(
        LedgerFixtures::hash('livewire-reauth-inc'),
        'acquisition',
        'operator_test',
        [],
        $incidentId,
        LedgerFixtures::uuid(),
        LedgerFixtures::uuid(),
    ));
    $incident = Incident::query()->findOrFail($incidentId->value);
    $incidentsList = Livewire::test(ListIncidents::class)
        ->assertSuccessful()
        ->mountTableAction('acknowledge', $incident)
        ->set('mountedActions.0.data.reason', 'после отзыва');

    app(ProcessTransaction::class)->run(fn () => app(ControlRepository::class)->ensureScopes(
        SourceCatalogSync::platformScopes($crawler->registry->platform->code),
    ));
    $scope = ControlScope::query()->where('scope_key', 'acquisition')->sole();
    $scopesList = Livewire::test(ListControlScopes::class)
        ->assertSuccessful()
        ->mountTableAction('pause', $scope)
        ->set('mountedActions.0.data.reason', 'после отзыва')
        ->set('mountedActions.0.data.'.OperatorActionInput::FIELD, OperatorActionInput::issue('pause', $scope->id, $scope->control_version));

    $pipelinePage = Livewire::test(EstimatePipelineControlPage::class)->assertSuccessful();

    // Отзываем роль оператора (ViewAnalysis теряет право update, но сохраняет view/view_any для теста in-action 403).
    $operator->removeRole(OperatorRole::class);

    // 1. Все страницы/таблицы без прав немедленно отказывают.
    $crawlersList->callMountedTableAction()->assertForbidden();
    $incidentsList->callMountedTableAction()->assertForbidden();
    $scopesList->callMountedTableAction()->assertForbidden();
    $pipelinePage->call('setAutoAnalysis', false)->assertForbidden();

    // 2. Возвращаем только права чтения на Analysis (без Update) — approve не выполняется и не меняет review_status.
    $operator->grantPermission(AnalysisPermission::ViewAny);
    $operator->grantPermission(AnalysisPermission::View);
    $viewAnalysis->callMountedAction();
    expect($analysis->fresh()->review_status)->not->toBe(ReviewStatus::Approved);

    // 3. PromptCompositionPage закрыт без прав.
    Livewire::test(PromptCompositionPage::class)->assertForbidden();
});

test('N+1: DocumentsTable не делает per-row SELECT через canView($record)', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    Document::factory()->count(2)->create();

    // Прогрев кэшей.
    Livewire::test(ListDocuments::class)->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListDocuments::class)->assertSuccessful();
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    Document::factory()->count(10)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListDocuments::class)->assertSuccessful();
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeCount)->toBe($smallCount);
});

test('N+1: AnalysisHistoryRelationManager и ChildDocumentsRelationManager выполняют константное число запросов', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $parent = Document::factory()->create();
    $version = DocumentVersion::factory()->for($parent)->create();
    $representation = DocumentRepresentation::factory()->for($version, 'version')->create();

    insertCanonicalRunRow($version->id, $representation->id, 1);
    insertCanonicalRunRow($version->id, $representation->id, 2);

    Document::factory()->count(2)->create([
        'procurement_id' => $parent->procurement_id,
        'parent_document_id' => $parent->id,
    ]);

    // Прогрев.
    Livewire::test(AnalysisHistoryRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();
    Livewire::test(ChildDocumentsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(AnalysisHistoryRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();
    $historySmall = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(ChildDocumentsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();
    $childrenSmall = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($gen = 3; $gen <= 10; $gen++) {
        insertCanonicalRunRow($version->id, $representation->id, $gen);
    }
    Document::factory()->count(8)->create([
        'procurement_id' => $parent->procurement_id,
        'parent_document_id' => $parent->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(AnalysisHistoryRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();
    $historyLarge = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(ChildDocumentsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => ViewDocument::class])->assertSuccessful();
    $childrenLarge = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($historyLarge)->toBe($historySmall)
        ->and($childrenLarge)->toBe($childrenSmall);
});

test('N+1 и XSS: AuthorizesReadOnlyRelation не гоняет LATERAL join, скрывает непубличные площадки, а RevisionsRelationManager не имеет N+1 и экранирует XSS', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $publicPlatform = Platform::factory()->create(['is_public' => true]);
    $publicRegistry = Registry::factory()->for($publicPlatform)->create();
    $publicProcurement = Procurement::factory()->for($publicRegistry)->create(['platform_id' => $publicPlatform->id]);

    $privatePlatform = Platform::factory()->create(['is_public' => false]);
    $privateRegistry = Registry::factory()->for($privatePlatform)->create();
    $privateProcurement = Procurement::factory()->for($privateRegistry)->create(['platform_id' => $privatePlatform->id]);

    Document::factory()->count(2)->create(['procurement_id' => $publicProcurement->id]);
    ProcurementRevision::factory()->create([
        'procurement_id' => $publicProcurement->id,
        'revision_number' => 1,
        'detected_at' => now()->subMinutes(10),
        'snapshot' => ['title' => 'Исходное название'],
    ]);
    $xssRevision = ProcurementRevision::factory()->create([
        'procurement_id' => $publicProcurement->id,
        'revision_number' => 2,
        'detected_at' => now()->subMinutes(5),
        'snapshot' => ['title' => '<script>alert("xss-rev")</script>'],
    ]);

    // Непубличная площадка по-прежнему закрыта (403) при обращении к relation manager.
    Livewire::test(ProcurementDocumentsRelationManager::class, [
        'ownerRecord' => $privateProcurement,
        'pageClass' => ViewProcurement::class,
    ])->assertForbidden();

    // Прогрев.
    Livewire::test(ProcurementDocumentsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();
    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();

    // Проверяем 0 LATERAL-запросов и константный query count.
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ProcurementDocumentsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();
    $docQueriesSmall = DB::getQueryLog();
    DB::flushQueryLog();
    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();
    $revQueriesSmall = DB::getQueryLog();
    DB::disableQueryLog();

    $lateralSql = array_filter(
        array_merge($docQueriesSmall, $revQueriesSmall),
        static fn (array $entry): bool => stripos((string) ($entry['query'] ?? ''), 'LATERAL') !== false,
    );
    expect($lateralSql)->toBeEmpty();

    Document::factory()->count(8)->create(['procurement_id' => $publicProcurement->id]);
    for ($rev = 3; $rev <= 10; $rev++) {
        ProcurementRevision::factory()->create([
            'procurement_id' => $publicProcurement->id,
            'revision_number' => $rev,
            'snapshot' => ['title' => "Редакция {$rev}"],
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ProcurementDocumentsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();
    $docQueriesLarge = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $publicProcurement, 'pageClass' => ViewProcurement::class])->assertSuccessful();
    $revQueriesLarge = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($docQueriesLarge)->toBe(count($docQueriesSmall))
        ->and($revQueriesLarge)->toBe(count($revQueriesSmall));

    // XSS в diff-модалке RevisionsRelationManager экранируется через e().
    $modalComponent = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $publicProcurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $xssRevision);

    $modalHtml = (string) $modalComponent->instance()->getMountedAction()?->getModalContent();

    expect($modalHtml)
        ->toContain('&lt;script&gt;alert(&quot;xss-rev&quot;)&lt;/script&gt;')
        ->not->toContain('<script>alert("xss-rev")</script>');
});

test('N+1: Fixtures/RunsRelationManager не делает per-row SELECT при росте числа прогонов', function (): void {
    [$fixture, $initialRun] = AiUiFixtures::accepted();
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    insertCanonicalRunRow($initialRun->document_version_id, $initialRun->representation_id, 2);

    Livewire::test(RunsRelationManager::class, ['ownerRecord' => $fixture, 'pageClass' => ViewFixture::class])->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(RunsRelationManager::class, ['ownerRecord' => $fixture, 'pageClass' => ViewFixture::class])->assertSuccessful();
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($gen = 3; $gen <= 10; $gen++) {
        insertCanonicalRunRow($initialRun->document_version_id, $initialRun->representation_id, $gen);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(RunsRelationManager::class, ['ownerRecord' => $fixture, 'pageClass' => ViewFixture::class])->assertSuccessful();
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeCount)->toBe($smallCount);
});

test('Analysis::storedScreeningResult() мемоизируется и инвалидируется при изменении результата', function (): void {
    $analysis = Analysis::factory()->create();
    $analysis->refresh();

    $first = $analysis->storedScreeningResult();
    $second = $analysis->storedScreeningResult();

    expect($first)->not->toBeNull()
        ->and($second)->toBe($first);

    // Изменение result инвалидирует мемоизацию.
    $analysis->result = collect((new StoredScreeningResult(
        confidence: 0.5,
        summary: 'Обновлённое описание',
        estimateCardinality: EstimateCardinality::None,
        tags: [],
        classificationNote: null,
        pageCountEstimate: null,
        decision: new ScreeningDecision(
            disposition: ScreeningDisposition::Retain,
            reason: ScreeningDecisionReason::UnknownType,
            extractionDispatched: false,
        ),
    ))->toArray());

    $updated = $analysis->storedScreeningResult();
    expect($updated)->not->toBeNull()
        ->and($updated)->not->toBe($first)
        ->and($updated->summary)->toBe('Обновлённое описание');
});

test('OKPD2 Select в EisCrawlerPlatformForm не грузит всю таблицу, ищет с лимитом <= 50 и валидирует узел за пределами первых 50', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $registry = Registry::factory()->eis()->create(['code' => 'fz44']);
    $root = Okpd2Node::factory()->create([
        'platform_id' => $registry->platform_id,
        'code' => '43',
        'name' => 'Работы строительные специализированные',
        'parent_code' => null,
    ]);

    for ($i = 1; $i <= 70; $i++) {
        $suffix = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        Okpd2Node::factory()->create([
            'platform_id' => $registry->platform_id,
            'code' => "43.{$suffix}",
            'name' => $i === 68 ? 'Уникальные кровельные работы 68' : "Строительные работы №{$suffix}",
            'parent_code' => $root->code,
        ]);
    }

    Livewire::test(CreateCrawler::class)
        ->fillForm(['registry_id' => $registry->getKey()])
        ->assertFormFieldExists('filter.okpd2Codes', function (Select $field): bool {
            expect($field->isSearchable())->toBeTrue();

            $initialCount = array_sum(array_map(
                static fn (mixed $v): int => is_array($v) ? count($v) : 1,
                $field->getOptions(),
            ));
            expect($initialCount)->toBeLessThanOrEqual(50);

            $searchResults = $field->getSearchResults('кровельные работы 68');
            $flatCodes = [];
            foreach ($searchResults as $k => $v) {
                if (is_array($v)) {
                    foreach (array_keys($v) as $code) {
                        $flatCodes[] = $code;
                    }
                } else {
                    $flatCodes[] = $k;
                }
            }
            expect($flatCodes)->toContain('43.68')
                ->and(count($flatCodes))->toBeLessThanOrEqual(50);

            return true;
        })
        ->fillForm([
            'registry_id' => $registry->getKey(),
            'name' => 'Профиль с 68-м ОКПД2',
            'listing_kind' => AcquisitionKind::Archive->value,
            'filter' => ['okpd2Codes' => ['43.68']],
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Crawler::query()->where('name', 'Профиль с 68-м ОКПД2')->exists())->toBeTrue();
});

test('N+1: IncidentsTable, ProcessRunsTable и AdminPresentation не делают N+1 запросов к users и platforms', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $users = User::factory()->count(6)->create();
    $configPayload = new VersionedPayload('{"source":"n1-test"}', 1);

    for ($i = 0; $i < 2; $i++) {
        $incId = LedgerFixtures::uuid();
        app(ProcessTransaction::class)->run(function () use ($incId, $i, $users, $configPayload): void {
            app(IncidentRepository::class)->open(
                LedgerFixtures::hash("inc-n1-{$i}"),
                'acquisition',
                'operator_test',
                [],
                $incId,
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
            );
            app(RunStoreRepository::class)->storeRun(
                id: LedgerFixtures::uuid(),
                kind: RunKind::Manual,
                triggerKey: "run-n1-{$i}",
                profileId: null,
                configuration: $configPayload,
                requestedBy: $users[$i]->id,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            );
        });
        DB::table('prc_process_incidents')->where('id', $incId->value)->update(['acknowledged_by' => $users[$i]->id]);
    }

    // Прогрев.
    Livewire::test(ListIncidents::class)->assertSuccessful();
    Livewire::test(ListProcessRuns::class)->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListIncidents::class)->assertSuccessful();
    $incSmall = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(ListProcessRuns::class)->assertSuccessful();
    $runSmall = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($i = 2; $i < 6; $i++) {
        $incId = LedgerFixtures::uuid();
        app(ProcessTransaction::class)->run(function () use ($incId, $i, $users, $configPayload): void {
            app(IncidentRepository::class)->open(
                LedgerFixtures::hash("inc-n1-{$i}"),
                'acquisition',
                'operator_test',
                [],
                $incId,
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
            );
            app(RunStoreRepository::class)->storeRun(
                id: LedgerFixtures::uuid(),
                kind: RunKind::Manual,
                triggerKey: "run-n1-{$i}",
                profileId: null,
                configuration: $configPayload,
                requestedBy: $users[$i]->id,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            );
        });
        DB::table('prc_process_incidents')->where('id', $incId->value)->update(['acknowledged_by' => $users[$i]->id]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListIncidents::class)->assertSuccessful();
    $incLarge = count(DB::getQueryLog());
    DB::flushQueryLog();
    Livewire::test(ListProcessRuns::class)->assertSuccessful();
    $runLarge = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($incLarge)->toBe($incSmall)
        ->and($runLarge)->toBe($runSmall);

    // AdminPresentation: кэширование miss в userName() и батч-префетч только указанных площадок без загрузки всего каталога.
    AdminPresentation::clearCaches();
    $platforms = Platform::factory()->count(4)->create();
    $unrelated = Platform::factory()->create(['code' => 'unrelated-catalog-platform', 'name' => 'Посторонняя площадка']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(AdminPresentation::userName(999_999_999))->toBe('#999999999');
    $firstMissQueries = count(DB::getQueryLog());
    DB::flushQueryLog();
    expect(AdminPresentation::userName(999_999_999))->toBe('#999999999');
    $secondMissQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    AdminPresentation::preloadPlatformScopeKeys(
        $platforms->map(static fn (Platform $p): string => 'acquisition:platform:'.$p->code)->all(),
    );
    foreach ($platforms as $platform) {
        expect(AdminPresentation::scopeKeyLabel('acquisition:platform:'.$platform->code))->toContain($platform->name);
    }
    $platformQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($firstMissQueries)->toBe(1)
        ->and($secondMissQueries)->toBe(0)
        ->and($platformQueries)->toHaveCount(1)
        ->and($platformQueries[0]['bindings'])->not->toContain($unrelated->code);
});

test('BCMath: LlmSpendChartWidget точно округляет микродоллары через BCMath без float-деления', function (): void {
    $moment = CarbonImmutable::now('UTC')->startOfDay()->addHours(12);
    $this->travelTo($moment);

    try {
        ProviderReportFixtures::reset();
        ProviderReportFixtures::store([
            'provider' => 'openai',
            'model' => 'gpt-5.4-mini',
            'cost_micros' => 123_450, // 0.12345 -> 0.1235
            'called_at' => $moment->subHour(),
        ]);

        $widget = new LlmSpendChartWidget;
        $widget->filter = '7';
        $data = (new ReflectionMethod($widget, 'getData'))->invoke($widget);

        expect($data['datasets'][0]['data'])->toBe([0.1235]);
    } finally {
        $this->travelBack();
    }
});
