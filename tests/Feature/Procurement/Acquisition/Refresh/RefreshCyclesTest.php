<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Details\ProtocolData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Inputs\StatusRefreshInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Crawler\RefreshRepository;
use App\Repositories\Procurement\ProcurementReadRepository;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Procurement\Acquisition\Status\StatusRefreshHandler;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\ProcessCore\DetailFixtures as F;
use Tests\Support\ProcessCore\DetailFixtureSource;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\Procurement\SnapshotFactory;

pest()->group('acquisition-operations', 'document-storage-and-references');

test('unchanged status allocates two distinct cycles and fetches twice with closed required runs', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    $this->actingAs($admin);
    F::bind();
    $f = F::work();
    $snapshot = F::snapshot($f['request'], 'attributes');
    expect(ProcurementResource::getEloquentQuery()->findOrFail($f['p']->id)->detail_fetched_at)->toBeNull();
    $lease = FinalizeFixtures::running($f['work']);
    app(WorkFinalizer::class)->finish($lease, new StageSucceeded(new DetailResult($snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
    $publishedAt = DB::table('prc_detail_snapshots')->where('part_key', 'like', '%:published')->value('created_at');
    expect(ProcurementResource::getEloquentQuery()->findOrFail($f['p']->id)->detail_fetched_at?->toDateTimeString())
        ->toBe(Carbon::parse($publishedAt)->toDateTimeString());
    $source = new DetailFixtureSource([new DetailFetched($snapshot), new DetailFetched($snapshot)], ['attributes']);
    $handler = new StatusRefreshHandler(app(RefreshRepository::class), app(DetailSnapshotRepository::class), $source, new FetchOutcomeBridge);
    $ids = [];
    for ($i = 1; $i <= 2; $i++) {
        DB::update('UPDATE prc_procurements SET next_status_due_at=clock_timestamp() WHERE id=?', [$f['p']->id]);
        $work = app(RefreshRepository::class)->scheduleStatus($f['p']->id) ?? throw new LogicException('Cycle not allocated');
        $ids[] = $work->value->value;
        expect(app(RefreshRepository::class)->scheduleStatus($f['p']->id))->toBeNull();
        $input = F::input($work);
        expect($input)->toBeInstanceOf(StatusRefreshInput::class);
        $lease = FinalizeFixtures::running($work);
        $out = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
        app(WorkFinalizer::class)->finish($lease, $out);
    }
    expect(array_unique($ids))->toHaveCount(2)->and($source->calls)->toBe(['attributes', 'attributes'])
        ->and(DB::table('prc_status_refreshes')->count())->toBe(2)
        ->and(DB::table('prc_procurements')->value('status_cycle_seq'))->toBe(2)
        ->and(DB::table('prc_process_runs')->where('discovery_outcome', 'complete')->count())->toBe(2)
        ->and(DB::table('prc_process_run_work')->where('accounting_role', 'required')->count())->toBe(2)
        ->and(DB::table('prc_process_work')->where('stage', 'status_refresh')->where('state', 'succeeded')->count())->toBe(2);
    expect(ProcurementResource::getEloquentQuery()->findOrFail($f['p']->id)->detail_fetched_at?->toDateTimeString())
        ->toBe(Carbon::parse($publishedAt)->toDateTimeString());
});

test('status received before a newer head is history only and requests reconciliation', function (): void {
    F::bind();
    $f = F::work();
    $snapshot = F::snapshot($f['request'], 'attributes');
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($f['work']), new StageSucceeded(new DetailResult($snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
    $work = app(RefreshRepository::class)->scheduleStatus($f['p']->id) ?? throw new LogicException('Missing cycle');
    $input = F::input($work);
    $lease = FinalizeFixtures::running($work);
    $handler = new StatusRefreshHandler(app(RefreshRepository::class), app(DetailSnapshotRepository::class), new DetailFixtureSource([new DetailFetched($snapshot)], ['attributes']), new FetchOutcomeBridge);
    $out = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
    F::ingest(SnapshotFactory::make($f['p']->registry ?? throw new LogicException('Missing registry'), ['registryNumber' => $f['p']->source_identity_value, 'title' => 'New head', 'sourceStage' => 'Работа комиссии']));
    app(WorkFinalizer::class)->finish($lease, $out);
    expect($f['p']->refresh()->title)->toBe('New head')->and($f['p']->source_stage)->toBe('Работа комиссии')
        ->and(DB::table('prc_detail_snapshots')->where('part_key', 'like', '%:status')->count())->toBe(1)
        ->and(DB::table('prc_procurements')->whereRaw('next_status_due_at<=clock_timestamp()')->count())->toBe(1);
});

test('due detail with unchanged control retains supplier results and creates a new intent', function (): void {
    F::bind();
    $f = F::work();
    $s = F::snapshot($f['request'], 'attributes');
    $results = new SupplierResultsData(new ProtocolData('failed', 'protocol-1', null, null), [], null);
    $full = new ProcurementSnapshot($s->identity, $s->title, $s->sourceStage, [], [], [], [], [...$s->parts, ...F::snapshot($f['request'], 'results')->parts], results: $results);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($f['work']), new StageSucceeded(new DetailResult($full, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
    DB::update('UPDATE prc_operation_intents SET next_due_at=clock_timestamp() WHERE id=?', [$f['input']->intentId->value]);
    $work = app(RefreshRepository::class)->scheduleDetail($f['p']->id) ?? throw new LogicException('Missing detail cycle');
    expect($work->value->value)->not->toBe($f['work']->value->value)->and(app(RefreshRepository::class)->scheduleDetail($f['p']->id))->toBeNull();
    $input = F::input($work);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($work), new StageSucceeded(new DetailResult($full, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
    expect(DB::table('prc_protocols')->where('procurement_id', $f['p']->id)->count())->toBe(1)
        ->and(DB::table('prc_procurements')->value('detail_cycle_seq'))->toBe(1)
        ->and(DB::table('prc_process_work')->where('state', 'succeeded')->count())->toBe(2);
});

test('частичная XML-карточка и статус публикуют только подтверждённые поля своего поколения', function (bool $statusFirst): void {
    F::bind();
    $f = F::work(value: '0338200009125000001');
    $p = $f['p'];
    $base = F::snapshot($f['request'], 'attributes');
    $head = new ProcurementSnapshot(
        $base->identity, $base->title, $base->sourceStage, [], [], [], [], $base->parts,
        new EisDetailExtension(etpName: 'Old ETP', contactPersonName: 'Current contact', etpNumber: 'ETP-42', hasCommonInfo: true),
    );
    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish(FinalizeFixtures::running($f['work']), new StageSucceeded(new DetailResult(
        $head, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable,
    )));
    DB::update('UPDATE prc_operation_intents SET next_due_at=clock_timestamp() WHERE id=?', [$f['input']->intentId->value]);
    $refreshes = app(RefreshRepository::class);
    $detailWork = $refreshes->scheduleDetail($p->id) ?? throw new LogicException('Missing detail cycle');
    $detailLease = FinalizeFixtures::running($detailWork);
    $statusWork = $refreshes->scheduleStatus($p->id) ?? throw new LogicException('Missing status cycle');
    $statusLease = FinalizeFixtures::running($statusWork);

    $routes = new EisCardRoutes(procedures: ['ea20' => [
        'common-info' => 'https://zakupki.gov.ru/common-info?regNumber={regNumber}',
        'documents' => 'https://zakupki.gov.ru/documents?regNumber={regNumber}',
        'event-journal' => null,
        'supplier-results' => null,
    ]], procedureTypes: ['Электронный аукцион' => 'ea20']);
    $xml = static fn (string $content): TransportSucceeded => new TransportSucceeded(ContractRuntime::response(
        '<epNotificationEF2020><commonInfo><purchaseNumber>0338200009125000001</purchaseNumber>'
        .'<purchaseObjectInfo>XML title</purchaseObjectInfo>'.$content.'</epNotificationEF2020>', 'application/xml',
    ));
    $detailXml = static fn (string $identity): TransportSucceeded => $xml(
        '<docType>epNotificationEF2020</docType></commonInfo><maxPrice>750000.00</maxPrice>'
        .'<ETP><name>New ETP</name></ETP><purchaseResponsibleInfo><responsibleOrgInfo>'
        .'<fullName>Placer</fullName>'.$identity.'</responsibleOrgInfo></purchaseResponsibleInfo>',
    );
    $outbound = new RecordingOutbound([
        $detailXml('<regNum>03382000091</regNum>'),
        $xml('<purchaseStage>Работа комиссии</purchaseStage></commonInfo>'),
    ]);
    config()->set('platforms.eis.detail_transport', 'http');
    config()->set('platforms.eis.detail_source_mode', 'xml');
    $details = new EisDetailSource(new EisPolicy(config()), $routes, app(EisDetailParser::class), $outbound, ProcessUuid::random());
    $contexts = app(ExecutionContextFactory::class);
    // A name alone is not a usable party identity, even on a partial refresh.
    $unidentified = new EisDetailSource(new EisPolicy(config()), $routes, app(EisDetailParser::class),
        new RecordingOutbound([$detailXml('')]), ProcessUuid::random());
    $incomplete = $unidentified->fetchPart($f['request'], 'common-info', $contexts->open($detailLease));
    expect($incomplete)->toBeInstanceOf(DetailFetched::class)
        ->and($incomplete->snapshot->complete())->toBeFalse()
        ->and(fn () => new DetailResult($incomplete->snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable))
        ->toThrow(InvalidArgumentException::class, 'Unpublishable detail snapshot.');
    $partial = $details->fetchPart($f['request'], 'common-info', $contexts->open($detailLease));
    expect($partial)->toBeInstanceOf(DetailFetched::class);
    $detail = new StageSucceeded(new DetailResult($partial->snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable));

    config()->set('platforms.eis.detail_source_mode', 'xml_with_html_fallback');
    $statuses = new EisDetailSource(new EisPolicy(config()), $routes, app(EisDetailParser::class), $outbound, ProcessUuid::random());
    $handler = new StatusRefreshHandler($refreshes, app(DetailSnapshotRepository::class), $statuses, new FetchOutcomeBridge);
    $status = $handler->execute(F::input($statusWork), $contexts->open($statusLease));
    expect($status)->toBeInstanceOf(StageSucceeded::class)->and($outbound->plans)->toHaveCount(2);

    if ($statusFirst) {
        expect($finalizer->finish($statusLease, $status)->state)->toBe(WorkState::Succeeded)
            ->and($finalizer->finish($detailLease, $detail)->state)->toBe(WorkState::Superseded);
    } else {
        expect($finalizer->finish($detailLease, $detail)->state)->toBe(WorkState::Succeeded)
            ->and($finalizer->finish($statusLease, $status)->state)->toBe(WorkState::Succeeded);
        expect(DB::table('prc_procurements')->where('id', $p->id)->whereRaw('next_status_due_at <= clock_timestamp()')->exists())->toBeTrue();
    }

    $revision = app(ProcurementReadRepository::class)->findLatestRevision($p->id) ?? throw new LogicException('Missing revision');
    expect($p->refresh()->source_stage)->toBe($statusFirst ? 'Работа комиссии' : $base->sourceStage)
        ->and($revision->snapshot['extension']['etpName'])->toBe($statusFirst ? 'Old ETP' : 'New ETP')
        ->and($revision->snapshot['extension']['contactPersonName'])->toBe('Current contact')
        ->and($revision->snapshot['extension']['etpNumber'])->toBe('ETP-42')
        ->and(DB::table('prc_eis_details')->where('procurement_id', $p->id)->value('contact_person->name'))->toBe('Current contact')
        ->and(DB::table('prc_detail_snapshots')->where('part_key', 'like', '%:status')->count())->toBe(1);
})->with([false, true]);
