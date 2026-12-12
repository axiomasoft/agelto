<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Network\ResponseKind;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Filament\Resources\Procurement\Documents\RelationManagers\AnalysisHistoryRelationManager;
use App\Filament\Resources\Procurement\Documents\RelationManagers\EstimatesRelationManager;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

use function Pest\Laravel\actingAs;

function procurementDocumentViewer(string $role = AnalystRole::class): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    actingAs($user);

    return $user;
}

test('справочник показывает только документы закупок и позволяет найти документы со сметами', function (): void {
    procurementDocumentViewer();
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'Смета ремонта',
        'status' => DocumentStatus::Prepared,
    ]);
    $version = DocumentVersion::factory()->for($document)->create();
    Estimate::factory()->create(['document_version_id' => $version->id, 'procurement_id' => $procurement->id]);
    $empty = Document::factory()->create([
        'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Prepared,
    ]);
    $unrelated = Document::factory()->create(['procurement_id' => null]);

    Livewire::test(ListDocuments::class)
        ->assertCanSeeTableRecords([$document, $empty])
        ->assertCanNotSeeTableRecords([$unrelated])
        ->filterTable('status', [DocumentStatus::Prepared->value])
        ->filterTable('estimates', true)
        ->assertCanSeeTableRecords([$document])
        ->assertCanNotSeeTableRecords([$empty]);
});

test('смета открывается из документа в окне и по ссылке на карточку', function (): void {
    procurementDocumentViewer();
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->for($procurement)->create(['platform_id' => $procurement->platform_id]);
    $version = DocumentVersion::factory()->for($document)->create();
    $estimate = Estimate::factory()->for($procurement)->create(['document_version_id' => $version->id, 'platform_id' => $procurement->platform_id]);
    Item::factory()->for($estimate)->create(['name' => 'Монтаж обрешётки']);

    Livewire::test(EstimatesRelationManager::class, [
        'ownerRecord' => $document, 'pageClass' => ViewDocument::class,
    ])->assertCanSeeTableRecords([$estimate])
        ->assertSee(EstimateResource::getUrl('view', ['record' => $estimate]))
        ->mountTableAction('preview', $estimate)
        ->assertMountedActionModalSee('Монтаж обрешётки');
});

test('фильтр форматов объединяет расширения разного регистра и учитывает видимость документов', function (): void {
    procurementDocumentViewer();
    $procurement = Procurement::factory()->create();
    $documents = Document::factory()->state([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
    ]);
    $lowercase = $documents->create(['extension' => 'pdf']);
    $uppercase = $documents->create(['extension' => 'PDF']);
    $spreadsheet = $documents->create(['extension' => 'xlsx']);
    $empty = $documents->create(['extension' => '']);
    $documents->create(['extension' => 'private', 'platform_id' => Platform::factory()->create(['is_public' => false])->id]);

    Livewire::test(ListDocuments::class)
        ->assertTableFilterExists('extension', fn (SelectFilter $filter): bool => $filter->getOptions() === ['pdf' => 'PDF', 'xlsx' => 'XLSX'])
        ->filterTable('extension', ['pdf'])
        ->assertCanSeeTableRecords([$lowercase, $uppercase])
        ->assertCanNotSeeTableRecords([$spreadsheet, $empty])
        ->filterTable('extension', ['pdf', 'xlsx'])
        ->assertCanSeeTableRecords([$lowercase, $uppercase, $spreadsheet]);
});

test('файл скачивается через карточку и недоступен для служебной площадки или без права чтения', function (): void {
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    $bytes = 'sample content';
    $disk = Storage::fake('documents-test');
    $version = DocumentVersion::factory()->for($document)->onDisk('documents-test')->create([
        'filename' => 'Смета.pdf',
        'content_hash' => hash('sha256', $bytes),
        'size_bytes' => strlen($bytes),
    ]);
    $disk->put($version->storage_path, $bytes);

    procurementDocumentViewer();
    $response = $this->get(DocumentResource::downloadUrl($document))
        ->assertOk()->assertDownload();
    expect($response->headers->get('Content-Disposition'))->toContain(rawurlencode('Смета.pdf'))
        ->and($response->streamedContent())->toBe($bytes);

    $document->update(['platform_id' => Platform::factory()->create(['is_public' => false])->id]);
    $this->get(DocumentResource::downloadUrl($document))->assertNotFound();

    actingAs(User::factory()->create());
    $this->get(DocumentResource::downloadUrl($document))->assertForbidden();
});

test('оператор запускает подготовленный документ выбранной моделью и видит запуск в истории', function (): void {
    [$candidate, , $period] = PageRuntimeFixtures::prepared();
    $version = DocumentVersion::query()->findOrFail($candidate->documentVersionId);
    $document = Document::query()->findOrFail($version->document_id);
    $procurement = Procurement::factory()->create();
    $document->update(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($candidate->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'),
        name: 'operator-selected',
    );

    procurementDocumentViewer();
    Livewire::test(ViewDocument::class, ['record' => $document->id])->assertActionHidden('launchAnalysis');

    $operator = procurementDocumentViewer(OperatorRole::class);
    Livewire::test(ViewDocument::class, ['record' => $document->id])
        ->assertSee('История анализа')
        ->callAction('launchAnalysis', ['model' => 'profile:operator-selected'])
        ->assertHasNoErrors();

    expect(AnalysisRun::query()->count())->toBe(0)
        ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1)
        ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(0);

    $run = AnalysisRun::query()->where('document_version_id', $version->id)->sole();
    expect(data_get($run->recipe_json, 'llm.model'))->toBe($candidate->recipe->llm->model)
        ->and(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('requested_by'))->toBe($operator->id)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();

    Livewire::test(AnalysisHistoryRelationManager::class, [
        'ownerRecord' => $document,
        'pageClass' => ViewDocument::class,
    ])->assertCanSeeTableRecords([$run]);
});

test('повторный разбор из карточки результата проходит через очередь документов', function (): void {
    [, $initialRun, $accepted] = AiUiFixtures::accepted();
    $procurement = Procurement::factory()->create();
    $accepted->documentVersion->document->update(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    $context = new PinnedLlmContext('gemini', 'default-account', 'v1beta', 'default-model', 'route/1', [], []);
    $profile = new RequestProfile('fixture.default', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        preferred: true,
    );

    $this->app->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    procurementDocumentViewer(OperatorRole::class);
    Livewire::test(ViewAnalysis::class, ['record' => $accepted->id])
        ->callAction('rerun')
        ->assertNotified('Повторный разбор поставлен в очередь');

    expect(AnalysisRun::query()->count())->toBe(1)
        ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);
    $new = AnalysisRun::query()->where('supersedes_run_id', $initialRun->id)->sole();
    expect(data_get($new->recipe_json, 'llm.model'))->toBe('default-model');
});

test('«Перезапустить разбор» выбирает модель через маршрутизацию, а не через профиль из окружения', function (): void {
    [, $initialRun, $accepted] = AiUiFixtures::accepted();
    $procurement = Procurement::factory()->create();
    $accepted->documentVersion->document->update(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    $routed = new PinnedLlmContext('gemini', 'routed-account', 'v1beta', 'routed-model', 'route/1', [], []);
    $profile = new RequestProfile('fixture.routed', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($routed, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'routed',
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

    procurementDocumentViewer(OperatorRole::class);
    Livewire::test(ViewAnalysis::class, ['record' => $accepted->id])
        ->callAction('rerun')
        ->assertNotified('Повторный разбор поставлен в очередь');

    expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);
    $new = AnalysisRun::query()->where('supersedes_run_id', $initialRun->id)->sole();
    expect(data_get($new->recipe_json, 'llm.model'))->toBe('routed-model');
});

test('повторный анализ документа сохраняет старый результат и закрепляет новую модель', function (): void {
    [, $initialRun, $accepted] = AiUiFixtures::accepted();
    $version = DocumentVersion::query()->findOrFail($initialRun->document_version_id);
    $document = Document::query()->findOrFail($version->document_id);
    $procurement = Procurement::factory()->create();
    $document->update(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    $context = new PinnedLlmContext('gemini', 'second-account', 'v1beta', 'second-model', 'route/1', [], []);
    $profile = new RequestProfile('fixture.second', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'another-model',
    );

    procurementDocumentViewer(OperatorRole::class);
    Livewire::test(ViewDocument::class, ['record' => $document->id])
        ->callAction('launchAnalysis', ['model' => 'profile:another-model'])
        ->assertHasNoErrors();

    expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);
    $new = AnalysisRun::query()->where('supersedes_run_id', $initialRun->id)->sole();
    expect(data_get($new->recipe_json, 'llm.model'))->toBe('second-model')
        ->and(Analysis::query()->findOrFail($accepted->id)->analysis_run_id)->toBe($initialRun->id);
    Livewire::test(AnalysisHistoryRelationManager::class, [
        'ownerRecord' => $document,
        'pageClass' => ViewDocument::class,
    ])->assertCanSeeTableRecords([$initialRun, $new])->assertTableActionVisible('openResult', $initialRun);

    Livewire::test(ListAnalyses::class)
        ->filterTable('document', $document->id)
        ->assertCanSeeTableRecords([$accepted]);
    Http::assertNothingSent();
});

test('прямое скачивание с площадки доступно до сохранения копии в Agelto', function (): void {
    procurementDocumentViewer();
    $procurement = Procurement::factory()->create();
    $url = 'https://procurement.example.test/filestore/public/attachment?id=42';
    $reference = [
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'source_url' => null,
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
    ];
    $document = Document::factory()->create($reference + [
        'source_document_key' => 'public-attachment-42',
        'access_descriptor' => json_encode(['url' => $url, 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);
    Document::factory()->create($reference + [
        'source_document_key' => 'temporary-attachment-43',
        'access_descriptor' => json_encode(['url' => $url.'&token=temporary', 'expires_at' => now()->addHour()->toAtomString()], JSON_THROW_ON_ERROR),
    ]);

    $link = 'href="'.$url.'"';

    Livewire::test(ListDocuments::class)
        ->assertSeeHtml($link)
        ->assertSee('Скачать')
        ->assertDontSee('token=temporary')
        ->assertDontSee('Последнее скачивание');

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->assertSeeHtml($link)
        ->assertSee('Скачать')
        ->assertDontSee('Обработка документа')
        ->assertDontSee('Удалён на площадке');

    Livewire::test(ViewDocument::class, ['record' => $document->id])
        ->assertSeeHtml($link)->assertSee('Скачать');
});

test('анализ можно поставить в очередь до скачивания файла', function (): void {
    $actor = procurementDocumentViewer(OperatorRole::class);
    $procurement = Procurement::factory()->create();
    $reference = new DocumentReference(
        new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType($procurement->source_identity_type),
            new SourceIdentifierValue($procurement->source_identity_value)),
        'manual-test', 'Смета.xlsx', new SafeUrl('https://zakupki.gov.ru/estimate.xlsx'), new SourceDocumentKey('manual-test', 1),
    );
    $result = app(ProcessTransaction::class)->run(fn () => app(DocumentCatalogRepository::class)->upsertReference($procurement, $reference, ContentHash::of('access')));
    $document = Document::query()->findOrFail($result->reference->value);
    $context = new PinnedLlmContext('gemini', 'fake-account', 'v1beta', 'selected-model', 'route/1', [], []);
    $profile = new RequestProfile('fixture.document', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'selected',
    );

    Livewire::test(ViewDocument::class, ['record' => $document->id])
        ->assertActionEnabled('launchAnalysis')
        ->callAction('launchAnalysis', ['model' => 'profile:selected'])
        ->assertHasNoErrors();

    expect(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('requested_by'))->toBe($actor->id)
        ->and(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_outcome'))->toBe('collecting')
        ->and(app(DocumentFeeder::class)->reconcile())->toBe(1)
        ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'download')->where('document_id', $document->id)->count())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0);
    Http::assertNothingSent();
});

test('повторный прогон эталона через RerunAnalysisAction выбирает модель маршрутизацией, а не профилем окружения', function (): void {
    [, $initialRun, $accepted] = AiUiFixtures::accepted();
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

    app(RerunAnalysisAction::class)->run($accepted);

    $new = AnalysisRun::query()->where('supersedes_run_id', $initialRun->id)->sole();
    expect(data_get($new->recipe_json, 'llm.model'))->toBe('routed-model');
});

test('дочерний документ из архива наследует прямую ссылку с площадки и карточка не показывает статус скачивания', function (): void {
    procurementDocumentViewer();
    $procurement = Procurement::factory()->create();
    $archiveUrl = 'https://procurement.example.test/filestore/public/archive.zip';

    $archive = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Проектная документация.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
        'source_url' => null,
        'source_document_key' => 'archive-doc-1',
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => $archiveUrl, 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);

    $child = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archive->id,
        'archive_depth' => 1,
        'title' => 'Смета.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Downloaded,
        'source_url' => null,
        'access_descriptor' => null,
    ]);

    expect(DocumentResource::sourceDownloadUrl($child))->toBe($archiveUrl)
        ->and(DocumentResource::isInheritedSourceDownload($child))->toBeTrue();

    $link = 'href="'.$archiveUrl.'"';

    Livewire::test(ListDocuments::class)
        ->assertSeeHtml($link);

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->assertSeeHtml($link);

    Livewire::test(ViewDocument::class, ['record' => $child->id])
        ->assertActionVisible('downloadDocument')
        ->assertSee('Скачать архив с площадки')
        ->assertSeeHtml($link)
        ->assertDontSee('Скачан');
});
