<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Acquisition\Listing\ListingResult;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\CommonInfoSnapshot;
use App\Dto\Procurement\Details\FinancingRowData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Crawler\DetailFinalizer;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Crawler\ListingCoverageRepository;
use App\Repositories\Procurement\Crawler\ListingFinalizer;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Platform\Okpd2NodeReadRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Platforms\Eis\Listing\EisProfilePreparer;
use App\Services\Procurement\Acquisition\Listing\DesktopBrowserListingTransport;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Detail\CommonInfoProcessor;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Configuration\TasksOptions;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\OperationKind;
use BrowseHub\Infrastructure\Repositories\TaskRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ListingFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

beforeEach(function (): void {
    PermitFixtures::clean();
    ProxymaFixtures::clean();
    DB::table('prc_browsehub_task_links')->delete();
    DB::table(SchemaTables::table('tasks'))->delete();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    Storage::fake('local');
    config()->set('documents.disk', 'local');
    config()->set('documents.download.disk', 'local');
    app()->forgetInstance(PlatformRegistry::class);
    $this->wire = new WireFixture;
});

afterEach(function (): void {
    $this->wire->stop();
    DB::table('prc_browsehub_task_links')->delete();
    DB::table(SchemaTables::table('tasks'))->delete();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    ProxymaFixtures::clean();
    PermitFixtures::clean();
});

function provisionDesktopWorkstationForRecovery(WireFixture $wire): array
{
    ProxymaCallerFixtures::install($wire);
    $makeActor = static fn (int $rev = 0): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'recovery test',
        expectedRevision: $rev,
        idempotencyKey: 'rec-'.Str::uuid(),
    );
    $epId = Uuid::random();
    $routeId = Uuid::random();
    $listingProfileId = Uuid::random();
    $commands = app(CatalogCommands::class);
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $epId,
        TenantKey::system(),
        ProxyProtocol::Http,
        '10.40.0.10',
        8080,
        null,
        $makeActor(),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $routeId,
        TenantKey::system(),
        'rec-route',
        RouteKind::Proxy,
        $epId,
        true,
        new EgressIdentity('proxy-rec-1'),
        null,
        false,
        $makeActor(),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $listingProfileId,
        TenantKey::system(),
        'eis-listing',
        [$routeId],
        'uniform_random',
        $makeActor(),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        Uuid::random(),
        TenantKey::system(),
        'eis.audit',
        [$routeId],
        'uniform_random',
        $makeActor(),
    ));
    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-rec-1', 'eis.audit');
    $binding = $sync->bindProfile($ws['workstation_id'], 'eis-1', $routeId->value, 'eis');
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => 'eis-1',
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    return [
        'workstation_id' => $ws['workstation_id'],
        'token' => $ws['token'],
        'profile_name' => 'eis-1',
        'route_id' => $routeId->value,
        'listing_profile_id' => $listingProfileId->value,
    ];
}

test('S1: частичный XML не стирает items/financing/documents в PostgreSQL, а явно пустой <attachmentsInfo/> удаляет только документы', function (): void {
    $run = ListingFixtures::run(from: '2025-01-15');
    $registry = Registry::query()->where('code', 'fz44')->firstOrFail();
    $procurement = Procurement::factory()->create([
        'platform_id' => $registry->platform_id,
        'registry_id' => $registry->id,
        'source_identity_type' => 'registry:44fz',
        'source_identity_value' => '0338200009125000001',
        'title' => 'Исходное название',
        'source_stage' => 'Подача заявок',
        'source_updated_has_day_precision' => false,
        'revision_count' => 0,
    ]);
    $identity = new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue('0338200009125000001'));

    // Наполняем существующие items, financing, parties и 2 документа.
    app(CommonInfoProcessor::class)->process($procurement, new CommonInfoSnapshot(
        status: DetailSnapshotStatus::Complete,
        commonInfo: new CommonInfoData(
            financingRows: [new FinancingRowData(fiscalYear: 2025, amount: '500000.00', kind: 'budget')],
            items: [new PurchaseItemRowData(
                positionNumber: 1,
                name: 'Кровельные работы',
                characteristics: null,
                classifierScheme: 'okpd2',
                classifierCodeOkpd2: '43.91.19',
                classifierCodeKtru: null,
                unit: 'УСЛ ЕД',
                quantity: '1.00',
                unitPrice: '500000.00',
                totalCost: '500000.00',
            )],
            initialPrice: '500000.00',
        ),
        parties: [new PartyData(ProcurementPartyRole::Customer, new OrganizationData(fullName: 'МБОУ СОШ № 12', inn: '3808654321'))],
        partiesComplete: true,
    ));
    $customer = $procurement->refresh()->customer_org_id;
    expect($customer)->not->toBeNull();
    $catalog = app(DocumentCatalogRepository::class);
    $accessHash = ContentHash::of('access');
    DB::transaction(function () use ($catalog, $procurement, $identity, $accessHash): void {
        $catalog->upsertReference($procurement, new DocumentReference($identity, 'DOC1', 'Смета 1.xlsx', new SafeUrl('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=DOC1'), new SourceDocumentKey('doc1', 1)), $accessHash);
        $catalog->upsertReference($procurement, new DocumentReference($identity, 'DOC2', 'Смета 2.xlsx', new SafeUrl('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=DOC2'), new SourceDocumentKey('doc2', 1)), $accessHash);
    });
    expect(DB::table('prc_items')->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and(DB::table('prc_financing')->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and(DB::table('prc_documents')->where('procurement_id', $procurement->id)->whereNull('removed_at')->count())->toBe(2);

    // Запускаем EisDetailSource в режиме pure XML с XML без attachmentsInfo и без items/financing.
    config()->set('platforms.eis.detail_source_mode', 'xml');
    config()->set('platforms.eis.detail_transport', 'http');
    $xmlMissingDocs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
  <commonInfo>
    <purchaseNumber>0338200009125000001</purchaseNumber>
    <docType>epNotificationEF2020</docType>
    <purchaseObjectInfo>Обновлённое название из XML</purchaseObjectInfo>
  </commonInfo>
  <purchaseResponsibleInfo>
    <responsibleOrgInfo>
      <regNum>03382000091</regNum>
      <fullName>ГКУ Центр</fullName>
      <INN>3808123456</INN>
    </responsibleOrgInfo>
  </purchaseResponsibleInfo>
  <notificationInfo>
    <contractConditionsInfo><maxPriceInfo><maxPrice>750000.00</maxPrice></maxPriceInfo></contractConditionsInfo>
  </notificationInfo>
</epNotificationEF2020>
XML;
    $xmlWithStage = str_replace('</commonInfo>', '<purchaseStage>Работа комиссии</purchaseStage></commonInfo>', $xmlMissingDocs);
    $routes = new EisCardRoutes(procedures: ['ea20' => [
        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}',
        'documents' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber={regNumber}',
        'event-journal' => null,
        'supplier-results' => null,
    ]], procedureTypes: ['Электронный аукцион' => 'ea20']);
    $request = new DetailRequest('fz44', $identity, new CursorEnvelope('eis.card', 1, 'ea20'));
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    $lease = FinalizeFixtures::running($run['work']);
    $ctx = app(ExecutionContextFactory::class)->open($lease);

    $source = new EisDetailSource(
        policy: new EisPolicy(config()),
        routes: $routes,
        parser: app(EisDetailParser::class),
        outbound: new RecordingOutbound([
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/xml; charset=utf-8']], new DecodedTextBody($xmlMissingDocs, 'UTF-8', strlen($xmlMissingDocs)), strlen($xmlMissingDocs), strlen($xmlMissingDocs))),
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/xml; charset=utf-8']], new DecodedTextBody($xmlMissingDocs, 'UTF-8', strlen($xmlMissingDocs)), strlen($xmlMissingDocs), strlen($xmlMissingDocs))),
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/xml; charset=utf-8']], new DecodedTextBody($xmlMissingDocs, 'UTF-8', strlen($xmlMissingDocs)), strlen($xmlMissingDocs), strlen($xmlMissingDocs))),
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/xml; charset=utf-8']], new DecodedTextBody($xmlWithStage, 'UTF-8', strlen($xmlWithStage)), strlen($xmlWithStage), strlen($xmlWithStage))),
        ]),
        targetId: ProcessUuid::random(),
    );

    // 1. documents без контейнера => Partial (НЕ CompleteEmpty!), parties пустые.
    $docsRes = $source->fetchPart($request, 'documents', $ctx);
    expect($docsRes)->toBeInstanceOf(DetailFetched::class)
        ->and($docsRes->snapshot->complete())->toBeFalse()
        ->and($docsRes->snapshot->parts[0]->completeness)->toBe(Completeness::Partial)
        ->and($docsRes->snapshot->parties)->toBe([]);

    // 2. status_refresh без подтверждённого поля статуса => Partial (не подменяет этап на docType/'Размещение').
    $statusRes = $source->refresh($request, $ctx);
    expect($statusRes)->toBeInstanceOf(DetailFetched::class)
        ->and($statusRes->snapshot->sourceStage)->toBe('')
        ->and($statusRes->snapshot->complete())->toBeFalse();

    // 3. common-info из XML: публикуем через DetailFinalizer -> items, financing и documents СОХРАНЕНЫ!
    $commonRes = $source->fetchPart($request, 'common-info', $ctx);
    expect($commonRes)->toBeInstanceOf(DetailFetched::class)
        ->and($commonRes->snapshot->sourceStage)->toBe('')
        ->and($commonRes->snapshot->complete())->toBeTrue();
    $snapshot = $commonRes->snapshot;
    $unmarked = new ProcurementSnapshot(
        $snapshot->identity, $snapshot->title, '', $snapshot->parties, [], [], [],
        array_values(array_filter($snapshot->parts, static fn (SnapshotPart $part): bool => $part->name !== 'source_stage')),
    );
    expect(fn () => new DetailResult($unmarked, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable))
        ->toThrow(InvalidArgumentException::class, 'Unpublishable detail snapshot');
    $confirmed = $source->fetchPart($request, 'common-info', $ctx);
    expect($confirmed)->toBeInstanceOf(DetailFetched::class)
        ->and($confirmed->snapshot->sourceStage)->toBe('Работа комиссии');

    $procurement->refresh();
    $intentId = ProcessUuid::random();
    DB::insert("INSERT INTO prc_operation_intents (id, intent_key, stage, subject_kind, subject_id, semantic_policy_hash, access_policy_hash, expected_head_generation, state, requested_at)
        VALUES (?, decode(?, 'hex'), 'detail', 'prc_procurements', ?, decode(?, 'hex'), decode(?, 'hex'), ?, 'active', clock_timestamp())",
        [$intentId->value, ContentHash::of('intent-s1')->hex, (string) $procurement->id, ContentHash::of('sem')->hex, $accessHash->hex, $procurement->head_generation]);
    $detailInput = new DetailInput($procurement->id, $intentId, $procurement->head_generation, ContentHash::of('sem'), $accessHash, '1');
    DB::transaction(function () use ($procurement, $intentId, $request, $detailInput, $commonRes): void {
        app(DetailSnapshotRepository::class)->saveRequest($procurement->id, $procurement->head_generation, $intentId, $request);
        app(DetailFinalizer::class)->storeResult($detailInput, new DetailResult($commonRes->snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable));
    });

    expect($procurement->refresh()->source_stage)->toBe('Подача заявок')
        ->and($procurement->title)->toBe('Обновлённое название из XML')
        ->and($procurement->customer_org_id)->toBe($customer)
        ->and(DB::table('prc_procurement_parties')->where('procurement_id', $procurement->id)->where('organization_id', $customer)->count())->toBe(1)
        ->and(DB::table('prc_items')->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and(DB::table('prc_financing')->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and(DB::table('prc_documents')->where('procurement_id', $procurement->id)->whereNull('removed_at')->count())->toBe(2)
        ->and((string) DB::table('prc_procurements')->where('id', $procurement->id)->value('initial_price'))->toBe('750000.00');

    // 4. Явно пустой контейнер <attachmentsInfo/> => CompleteEmpty => удаляет только документы, items и financing целы!
    $xmlEmptyDocs = str_replace('</epNotificationEF2020>', '<attachmentsInfo/></epNotificationEF2020>', $xmlMissingDocs);
    $sourceEmpty = new EisDetailSource(
        policy: new EisPolicy(config()),
        routes: $routes,
        parser: app(EisDetailParser::class),
        outbound: new RecordingOutbound([
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/xml; charset=utf-8']], new DecodedTextBody($xmlEmptyDocs, 'UTF-8', strlen($xmlEmptyDocs)), strlen($xmlEmptyDocs), strlen($xmlEmptyDocs))),
        ]),
        targetId: ProcessUuid::random(),
    );
    $emptyDocsRes = $sourceEmpty->fetchPart($request, 'documents', $ctx);
    expect($emptyDocsRes)->toBeInstanceOf(DetailFetched::class)
        ->and($emptyDocsRes->snapshot->parts[0]->completeness)->toBe(Completeness::CompleteEmpty);
});

test('S2: RSS запрещён для Archive/Delta и в Fresh не продвигает verifiedThrough даже для закрытого дня', function (): void {
    config()->set('platforms.eis.listing_source_mode', 'rss');
    config()->set('platforms.eis.listing_transport', 'http');
    $run = ListingFixtures::run(from: '2025-01-15', kind: AcquisitionKind::Fresh);
    $registry = Registry::query()->where('code', 'fz44')->firstOrFail();
    $crawler = Crawler::factory()->create([
        'registry_id' => $registry->id,
        'filter' => new EisSearchFilter(okpd2Codes: ['43'], searchString: null),
    ]);

    $preparer = new EisProfilePreparer(
        policy: new EisPolicy(config()),
        nodes: app(Okpd2NodeReadRepository::class),
        coverage: app(ListingCoverageRepository::class),
        outbound: app(OutboundPolicy::class),
    );
    expect(fn () => $preparer->prepare($crawler, AcquisitionKind::Archive, new DateTimeImmutable('2025-01-15')))
        ->toThrow(InvalidArgumentException::class, 'RSS')
        ->and(fn () => $preparer->prepare($crawler, AcquisitionKind::Delta, new DateTimeImmutable('2025-01-15')))
        ->toThrow(InvalidArgumentException::class, 'RSS');

    // RSS-ответ с валидной записью на закрытый день -> canVerifyCoverage = false -> outcome='observed', verifiedThrough не сдвинут.
    $rssValid = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item>
    <title>№ 0338200009125000099</title>
    <link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000099</link>
    <pubDate>Wed, 15 Jan 2025 10:15:00 +0300</pubDate>
    <description><![CDATA[Наименование объекта закупки: Ремонт<br/>Этап размещения: Подача заявок<br/>Начальная цена контракта: 100 000,00]]></description>
  </item>
</channel></rss>
XML;
    $listingSource = new EisListingSource(
        policy: new EisPolicy(config()),
        outbound: new RecordingOutbound([
            new TransportSucceeded(new ResponseEnvelope(200, ['content-type' => ['application/rss+xml; charset=utf-8']], new DecodedTextBody($rssValid, 'UTF-8', strlen($rssValid)), strlen($rssValid), strlen($rssValid))),
        ]),
        targetId: ProcessUuid::random(),
    );
    $filter = new EisListingFilter(['43'], [], null, false, 'PUBLISH_DATE', false);
    $cursor = new EisListingCursor('2025-01-15', 'publish', 0, null, $filter->fingerprint(), 1, 0, (new EisPolicy(config()))->blockSize);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    $lease = FinalizeFixtures::running($run['work']);
    $ctx = app(ExecutionContextFactory::class)->open($lease);

    $fetched = $listingSource->fetch(new ListingRequest('fz44', $filter, $cursor->envelope(), [], AcquisitionKind::Fresh), $ctx);
    expect($fetched)->toBeInstanceOf(ListingFetched::class)
        ->and($fetched->page->canVerifyCoverage)->toBeFalse()
        ->and($fetched->page->summaries->items)->toHaveCount(1);

    // Канал с нераспознанным item -> Partial + SchemaMismatch (не CompleteEmpty).
    $rssBroken = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><item><title>Broken</title></item></channel></rss>';
    $brokenPage = $listingSource->parse(
        new ListingRequest('fz44', $filter, $cursor->envelope(), [], AcquisitionKind::Fresh),
        new ResponseEnvelope(200, ['content-type' => ['application/rss+xml; charset=utf-8']], new DecodedTextBody($rssBroken, 'UTF-8', strlen($rssBroken)), strlen($rssBroken), strlen($rssBroken)),
    );
    expect($brokenPage->assessment->usable())->toBeFalse()
        ->and($brokenPage->assessment->reason)->toBe(AssessmentReason::SchemaMismatch);

    // Финализация RSS-страницы на закрытом дне даёт outcome='observed', не 'complete'.
    $task = app(ListingStoreRepository::class)->task($run['input']);
    $result = new ListingResult($task, $fetched->page);
    $finalizer = app(ListingFinalizer::class);
    $locks = $finalizer->publicationLocks($run['input'], $result);
    DB::transaction(function () use ($finalizer, $run, $result, $locks): void {
        $locks->lockIdentities();
        $locks->lockSubjects();
        $finalizer->storeResult($run['input'], $result);
    });
    $proof = json_decode((string) DB::table('prc_crawl_blocks')->where('id', $run['input']->crawlBlockId->value)->value('terminal_proof'), true, flags: JSON_THROW_ON_ERROR);
    expect($proof['outcome'])->toBe('observed')
        ->and(DB::table('prc_procurements')->where('source_identity_value', '0338200009125000099')->exists())->toBeTrue();
});

test('BrowseHub ограничивает ожидание исполнителя и выдерживает паузу после возврата в очередь', function (bool $firstClaim): void {
    $ws = provisionDesktopWorkstationForRecovery($this->wire);
    $run = ListingFixtures::run(from: '2025-01-16');
    $workId = $run['work']->value;
    $work = DB::table('prc_process_work')->where('id', $workId->value);
    $work->update([
        'state' => 'deferred',
        'reason_code' => DeferralReason::WaitingRemoteJob->value,
        'due_at' => DB::raw("clock_timestamp() + interval '5 minutes'"),
    ]);
    $task = app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: $workId,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?test=expire',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'expire.csv',
        routeProfileKey: 'eis-listing',
        maxBytes: 1024 * 1024,
        contextPayload: ['max_attempts' => 2],
    );
    $repo = app(TaskRepository::class);
    $claim = static fn () => $repo->claimNext($ws['workstation_id'], $ws['profile_name'], ['eis.audit', 'eis-listing'], [OperationKind::FetchText->value], 'eis', 60);
    $cleanup = collect(app(RecoveryReconciler::class)->categories())
        ->sole(static fn (ReconcileCategory $category): bool => $category->name() === 'desktop_terminal_cleanup');
    $tasksTable = SchemaTables::table('tasks');
    $row = DB::table($tasksTable)->where('id', $task->id);
    if ($firstClaim) {
        expect($claim()?->attempts)->toBe(1);
        $failure = $repo->markFailed($task->id, $ws['workstation_id'], $ws['profile_name'], 1, 'http_429', null, true);
        expect($failure['outcome'])->toBe('requeued')->and($claim())->toBeNull();
        $row->update(['updated_at' => DB::raw("clock_timestamp() - interval '31 seconds'")]);
        expect($claim()?->attempts)->toBe(2);

        return;
    }
    $row->update(['updated_at' => DB::raw("clock_timestamp() - interval '16 minutes'")]);
    expect($claim())->toBeNull()
        ->and($cleanup->reconcile())->toBe(1)
        ->and($cleanup->reconcile())->toBe(0)
        ->and($row->value('error_code'))->toBe('no_executor_timeout')
        ->and($row->value('attempts'))->toBe(0)
        ->and($work->value('state'))->toBe('ready');
})->with([false, true]);

test('BrowseHub не создаёт связь по истёкшей аренде работы', function (): void {
    $run = ListingFixtures::run(from: '2025-01-16');
    FinalizeFixtures::authority([StageCode::Listing]);
    $lease = FinalizeFixtures::running($run['work']);
    $workId = $run['work']->value;
    DB::table('prc_process_work')->where('id', $workId->value)
        ->update(['lease_until' => DB::raw("clock_timestamp() - interval '1 second'")]);

    expect(fn () => app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: $workId,
        platformCode: 'eis',
        sourceUrl: 'https://example.test/expired.csv',
        refererUrl: null,
        expectedFilename: 'expired.csv',
        routeProfileKey: 'eis-listing',
        maxBytes: 1024,
        lease: $lease,
    ))->toThrow(LeaseLost::class);
    expect(DB::table('prc_browsehub_task_links')->where('work_id', $workId->value)->exists())->toBeFalse();
});

test('BrowseHub повторяет выдачу после льготного срока и однократно будит работу при исчерпании попыток', function (bool $viaReconciler): void {
    $ws = provisionDesktopWorkstationForRecovery($this->wire);
    $run = ListingFixtures::run(from: '2025-01-16');
    $workId = $run['work']->value;
    $work = DB::table('prc_process_work')->where('id', $workId->value);
    $work->update([
        'state' => 'deferred',
        'reason_code' => DeferralReason::WaitingRemoteJob->value,
        'due_at' => DB::raw("clock_timestamp() + interval '5 minutes'"),
    ]);
    $task = app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: $workId,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?test=expire',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'expire.csv',
        routeProfileKey: 'eis-listing',
        maxBytes: 1024 * 1024,
        contextPayload: ['max_attempts' => 2],
    );
    $repo = app(TaskRepository::class);
    $claim = static fn () => $repo->claimNext($ws['workstation_id'], $ws['profile_name'], ['eis.audit', 'eis-listing'], [OperationKind::FetchText->value], 'eis', 60);
    $cleanup = collect(app(RecoveryReconciler::class)->categories())
        ->sole(static fn (ReconcileCategory $category): bool => $category->name() === 'desktop_terminal_cleanup');
    $tasksTable = SchemaTables::table('tasks');
    $grace = app(TasksOptions::class)->leaseGraceSeconds;
    $expire = static fn (): int => DB::update(
        "UPDATE {$tasksTable} SET lease_until = clock_timestamp() - make_interval(secs => ?) WHERE id = ?",
        [$grace + 1, $task->id],
    );
    $row = DB::table($tasksTable)->where('id', $task->id);
    $link = DB::table('prc_browsehub_task_links')->where('task_id', $task->id);

    $first = $claim();
    expect($first?->id)->toBe($task->id)->and($first?->attempts)->toBe(1);
    // При штатном запасе 30 с прежняя просрочка 5 с ещё не даёт права на повторную выдачу.
    $row->update(['lease_until' => DB::raw("clock_timestamp() - interval '5 seconds'")]);
    expect($cleanup->reconcile())->toBe(0)
        ->and($claim())->toBeNull()
        ->and($row->value('status'))->toBe('leased')
        ->and($row->value('attempts'))->toBe(1);

    expect($expire())->toBe(1);
    if ($viaReconciler) {
        expect($cleanup->reconcile())->toBe(1)
            ->and($row->value('status'))->toBe('pending')
            ->and($work->value('state'))->toBe('deferred')
            ->and($link->value('is_active'))->toBeTrue();
    }
    $second = $claim();
    expect($second?->id)->toBe($task->id)
        ->and($second?->attempts)->toBe(2)
        ->and($repo->checkUploadOwnership($task->id, $ws['workstation_id'], $ws['profile_name'], 1)['outcome'])->toBe('lease_superseded');

    expect($expire())->toBe(1);
    if ($viaReconciler) {
        expect($cleanup->reconcile())->toBe(1)
            ->and($work->value('state'))->toBe('ready');
    }
    expect($claim())->toBeNull()
        ->and($row->value('status'))->toBe('failed')
        ->and($row->value('attempts'))->toBe(2)
        ->and($row->value('error_code'))->toBe('lease_attempts_exhausted')
        ->and($link->value('is_active'))->toBeFalse()
        ->and($work->value('state'))->toBe('ready')
        ->and($cleanup->reconcile())->toBe(0)
        ->and(DB::table('prc_process_transitions')->where('work_id', $workId->value)->where('reason_code', 'desktop_download_failed')->count())->toBe(1);
})->with(['при запросе следующей задачи' => false, 'без опроса станции' => true]);

test('S3 + T1 + T3: desktop RSS MIME, отказ upload для терминальной работы и защита GC', function (): void {
    $ws = provisionDesktopWorkstationForRecovery($this->wire);
    $run = ListingFixtures::run(from: '2025-01-15', kind: AcquisitionKind::Fresh);
    $tasks = app(AgeltoBrowseHubTasks::class);
    $taskRepo = app(TaskRepository::class);
    $tasksTable = SchemaTables::table('tasks');
    $transport = app(DesktopBrowserListingTransport::class);

    // 1. S3: desktop_browser + rss сохраняет XML/RSS MIME и проходит EisListingSource::fetch().
    config()->set('platforms.eis.listing_source_mode', 'rss');
    config()->set('platforms.eis.listing_transport', 'desktop_browser');
    config()->set('platforms.eis.listing_desktop.route_profile', 'eis-listing');
    config()->set('platforms.eis.listing_desktop.max_attempts', 2);

    $rssXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item>
    <title>№ 0338200009125000077</title>
    <link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000077</link>
    <pubDate>Wed, 15 Jan 2025 11:00:00 +0300</pubDate>
    <description><![CDATA[Наименование объекта закупки: Тест RSS Desktop<br/>Этап размещения: Подача заявок<br/>Начальная цена контракта: 250 000,00]]></description>
  </item>
</channel></rss>
XML;
    $policy = new EisPolicy(config());
    $listingSource = new EisListingSource($policy, new RecordingOutbound, new ProcessUuid($ws['route_id']), desktopTransport: $transport);
    $filter = new EisListingFilter(['43'], [], null, false, 'PUBLISH_DATE', false);
    $cursor = new EisListingCursor('2025-01-15', 'publish', 0, null, $filter->fingerprint(), 1, 0, $policy->blockSize);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    $lease = FinalizeFixtures::running($run['work']);
    $ctx = app(ExecutionContextFactory::class)->open($lease);

    $first = $listingSource->fetch(new ListingRequest('fz44', $filter, $cursor->envelope(), [], AcquisitionKind::Fresh), $ctx);
    expect($first)->toBeInstanceOf(FetchDeferred::class);

    $rssTask = DB::table($tasksTable.' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $run['work']->value->value)
        ->sole(['t.id', 't.expected_filename']);
    expect($rssTask->expected_filename)->toEndWith('.xml');

    $ref = AiFixtures::output($rssXml);
    $blobId = DB::table('prc_document_blobs')->where('object_key', $ref->key)->value('id');
    DB::table($tasksTable)->where('id', $rssTask->id)->update([
        'status' => 'uploaded',
        'artifact_ref' => $blobId,
        'artifact_mime' => 'application/rss+xml',
        'artifact_size_bytes' => strlen($rssXml),
        'artifact_sha256' => DB::raw("decode('".$ref->sha256->hex."', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $rssTask->id)->update([
        'uploaded_blob_id' => $blobId,
    ]);

    $second = $listingSource->fetch(new ListingRequest('fz44', $filter, $cursor->envelope(), [], AcquisitionKind::Fresh), $ctx);
    expect($second)->toBeInstanceOf(ListingFetched::class)
        ->and($second->desktopTaskId?->value)->toBe($rssTask->id)
        ->and($second->page->summaries->items)->toHaveCount(1);

    // T3 GC safety: помечаем задачу consumed при нетерминальном work -> blob защищён от GC.
    $tasks->markTaskConsumed($rssTask->id);
    $blobRow = LedgerRow::one("SELECT *, encode(content_hash, 'hex') AS hash FROM prc_document_blobs WHERE id = ?", [$blobId]);
    DB::table('prc_document_blobs')->where('id', $blobId)->update(['verified_at' => DB::raw("clock_timestamp() - interval '2 hours'")]);
    $blobRef = ArtifactRepository::reference($blobRow);
    expect(app(ArtifactGcRepository::class)->markDeletion($blobRef, 900))->toBeNull();

    // После перехода work в terminal ('succeeded') blob становится кандидатом на GC.
    DB::table('prc_process_work')->where('id', $run['work']->value->value)->update([
        'state' => 'succeeded',
        'owner_token' => null,
        'lease_until' => null,
    ]);
    expect(app(ArtifactGcRepository::class)->markDeletion($blobRef, 900))->not->toBeNull();

    // FetchOutcomeBridge: StorageUnavailable -> DeferralReason::StorageUnavailable
    $bridged = (new FetchOutcomeBridge)->failure(new FetchDeferred(NetworkDeferralReason::StorageUnavailable, new RetryAt(new DateTimeImmutable('+10 seconds'))));
    expect($bridged->reason)->toBe(DeferralReason::StorageUnavailable);

    // 3. T3: терминальный work (cancelled) не допускает claim, отклоняет upload и зачищается reconcileTerminalDesktopTasks().
    $run3 = ListingFixtures::run(from: '2025-01-17', registry: Registry::query()->where('code', 'fz44')->firstOrFail());
    $termTask = $tasks->enqueueTextTaskForWork(
        workId: $run3['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?test=terminal',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'terminal.csv',
        routeProfileKey: 'eis-listing',
        maxBytes: 1024 * 1024,
    );
    $claimedTerm = $taskRepo->claimNext($ws['workstation_id'], $ws['profile_name'], ['eis.audit', 'eis-listing'], [OperationKind::FetchText->value], 'eis', 60);
    expect($claimedTerm?->id)->toBe($termTask->id);

    // Работа отменена после claim.
    DB::table('prc_process_work')->where('id', $run3['work']->value->value)->update([
        'state' => 'cancelled',
        'reason_code' => 'operator_cancel',
        'owner_token' => null,
        'lease_until' => null,
    ]);
    expect($taskRepo->checkUploadOwnership($termTask->id, $ws['workstation_id'], $ws['profile_name'], 1)['outcome'])->toBe('lease_superseded');

    $cleaned = app(RecoveryReconciler::class)->reconcileTerminalDesktopTasks();
    expect($cleaned)->toBe(1)
        ->and(DB::table($tasksTable)->where('id', $termTask->id)->value('status'))->toBe('failed')
        ->and(DB::table($tasksTable)->where('id', $termTask->id)->value('error_code'))->toBe('owner_terminal');
});
