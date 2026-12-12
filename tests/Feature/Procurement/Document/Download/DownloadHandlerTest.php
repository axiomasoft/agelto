<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\FinalHttpResponseEvidence;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Capabilities\UnsupportedCapability;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\EndpointCatalog;
use App\Dto\Procurement\Platform\Definition\EndpointDefinition;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinitions;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Platform\Diagnostics\DiagnosticChecks;
use App\Dto\Procurement\Platform\Identity\AdapterVersion;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Jobs\Procurement\Process\ExecuteWorkJob;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DownloadStorageRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Procurement\Document\CatalogDocumentAccess;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Document\DownloadStageCodec;
use App\Services\Procurement\Document\RuntimeDownloadHandler;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\DocumentRefererResolver;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\ExecutorPlatformOutbound;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Execution\WorkRunner;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use BrowseHub\Database\SchemaTables;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog as C;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\BinaryBodyArtifact as PxmBinaryBodyArtifact;
use Proxyma\Domain\Execution\ContentHash as PxmContentHash;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\Uuid as PxmUuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\CallerFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;

// Slow cases here (Varnish 0-byte retries, egress rotation) run the real CallerOutbound against WireFixture;
// the 1s/2s/4s backoff is asserted through checkpoints, so the remaining time is real transport work.
beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $this->wire = new WireFixture;
});

afterEach(function (): void {
    $this->wire->stop();
    PermitFixtures::clean();
});

function makeBinaryArtifact(string $bytes): BinaryBodyArtifact
{
    $key = 'outbound/staged/'.LedgerFixtures::uuid()->value;
    Storage::disk('local')->put($key, $bytes);

    return new BinaryBodyArtifact(
        new ArtifactRef('local', $key, ContentHash::of($bytes)),
        strlen($bytes),
    );
}

test('Varnish 0-byte 200 OK ретраится 1s 2s 4s через checkpoint и затем эскалируется в desktop-worker', function (): void {
    $this->wire->respond('/document', '');
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    // Retry 1 -> +1s
    $outcome1 = $f->handler()->execute($input, $context);
    expect($outcome1)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome1->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($context->lease(), $outcome1);
    $cp1 = $context->lease()->checkpoint?->stageProgress;
    expect($cp1)->toBeInstanceOf(DownloadProgress::class)
        ->and($cp1->varnishEmptyRetries)->toBe(1);

    // Retry 2 -> +2s
    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $outcome2 = $f->handler()->execute($input, $ctx2);
    expect($outcome2)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome2->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome2);
    expect($ctx2->lease()->checkpoint?->stageProgress?->varnishEmptyRetries)->toBe(2);

    // Retry 3 -> +4s
    $lease3 = FinalizeFixtures::rerun($work);
    $ctx3 = new ExecutionContext($lease3, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $outcome3 = $f->handler()->execute($input, $ctx3);
    expect($outcome3)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome3->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($ctx3->lease(), $outcome3);
    expect($ctx3->lease()->checkpoint?->stageProgress?->varnishEmptyRetries)->toBe(3);

    // Retry 4 -> escalates to BrowseHub tasks
    $lease4 = FinalizeFixtures::rerun($work);
    $ctx4 = new ExecutionContext($lease4, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $outcome4 = $f->handler()->execute($input, $ctx4);
    expect($outcome4)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome4->reason)->toBe(DeferralReason::WaitingRemoteJob);
    $task = DB::table(SchemaTables::table('tasks').' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->sole(['t.status', 'l.document_id']);
    expect($task->status)->toBe('pending')
        ->and($task->document_id)->toBe($f->document->id);
});

test('Anubis PoW HTML или Set-Cookie techaro.lol-anubis-* немедленно эскалируются без 3 попыток', function (bool $viaCookie): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturnUsing(function () use ($viaCookie) {
        if ($viaCookie) {
            return new TransportSucceeded(new ResponseEnvelope(
                403,
                ['Set-Cookie' => ['techaro.lol-anubis-auth=abc; Path=/']],
                makeBinaryArtifact('forbidden'),
                9,
                9,
            ));
        }

        $html = '<html><body><script id="anubis_challenge" src="/.within.website/x/cmd/anubis/static/main.js"></script></body></html>';

        return new TransportSucceeded(new ResponseEnvelope(
            200,
            ['Content-Type' => ['text/html; charset=utf-8']],
            makeBinaryArtifact($html),
            strlen($html),
            strlen($html),
        ));
    });

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob);
    $task = DB::table(SchemaTables::table('tasks').' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->sole(['t.status']);
    expect($task->status)->toBe('pending');
})->with(['html' => false, 'set-cookie' => true]);

test('Probe-and-Adapt Range и If-Range докачивают оборванный поток через 206 Partial Content', function (): void {
    $fullPayload = "%PDF-1.4\n".str_repeat('A', 90)."\n%%EOF\n";
    $firstHalf = substr($fullPayload, 0, 40);
    $secondHalf = substr($fullPayload, 40);
    $total = strlen($fullPayload);

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $calls = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(
        function ($plan, $ctx, HttpRequestPayload $payload) use (&$calls, $firstHalf, $secondHalf, $total) {
            $calls[] = $payload->headers;
            if (count($calls) === 1) {
                return new TransportSucceeded(new ResponseEnvelope(
                    200,
                    ['Content-Length' => [(string) $total], 'ETag' => ['"eis-etag-1"'], 'Content-Type' => ['application/pdf']],
                    makeBinaryArtifact($firstHalf),
                    strlen($firstHalf),
                    strlen($firstHalf),
                ));
            }

            return new TransportSucceeded(new ResponseEnvelope(
                206,
                [
                    'Content-Range' => ['bytes 40-'.($total - 1).'/'.$total],
                    'Content-Length' => [(string) strlen($secondHalf)],
                    'ETag' => ['"eis-etag-1"'],
                    'Content-Type' => ['application/pdf'],
                ],
                makeBinaryArtifact($secondHalf),
                strlen($secondHalf),
                strlen($secondHalf),
            ));
        },
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($calls)->toHaveCount(2)
        ->and($calls[1])->toHaveKey('range', 'bytes=40-')
        ->and($calls[1])->toHaveKey('if-range', '"eis-etag-1"')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe($total)
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $fullPayload));
});

test('Content-Disposition корректно парсит RFC 5987, 223-ФЗ percent-encoding, plain % и санитизирует путь', function (string $disposition, string $expectedFilename): void {
    $pdf = "%PDF-1.4\ncontent\n%%EOF\n";
    $this->wire->respond('/document', $pdf, headers: [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => $disposition,
    ]);
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $outcome = $f->handler()->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->metadata->filename)->toBe($expectedFilename);
})->with([
    'RFC 5987 UTF-8 with language tag' => ["attachment; filename*=UTF-8'ru'%D0%A1%D0%BC%D0%B5%D1%82%D0%B0.pdf", 'Смета.pdf'],
    '223-FZ percent-encoded UTF-8' => ['attachment; filename="%D0%9F%D1%80%D0%BE%D0%B5%D0%BA%D1%82.pdf"', 'Проект.pdf'],
    'plain percent without invalid decode' => ['attachment; filename="100% pass.pdf"', '100% pass.pdf'],
    'path traversal sanitized' => ['attachment; filename="../../evil.pdf"', 'evil.pdf'],
]);

test('Content-Disposition декодирует не-UTF-8 Windows-1251 имя файла в UTF-8', function (): void {
    $pdf = "%PDF-1.4\ncontent\n%%EOF\n";
    $win1251Disposition = 'attachment; filename="'.mb_convert_encoding('Договор.pdf', 'Windows-1251', 'UTF-8').'"';
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        200,
        ['Content-Type' => ['application/pdf'], 'Content-Disposition' => [$win1251Disposition]],
        makeBinaryArtifact($pdf),
        strlen($pdf),
        strlen($pdf),
    )));

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->metadata->filename)->toBe('Договор.pdf');
});

test('DownloadStageCodec сохраняет detectedExtension, DownloadProgress поля и preCataloguedBlob', function (): void {
    $codec = new DownloadStageCodec;
    $legacyCheckpoint = $codec->decodeCheckpoint(new VersionedPayload('{}', 1));
    expect($legacyCheckpoint)->toEqual(new DownloadProgress);

    $progress = new DownloadProgress(httpWafFailures: 2, varnishEmptyRetries: 1, desktopTaskId: '01900000-0000-7000-8000-000000000001');
    expect($codec->decodeCheckpoint($codec->encodeCheckpoint($progress)))->toEqual($progress);

    $retryProgress = new DownloadProgress(
        httpWafFailures: 1,
        varnishEmptyRetries: 2,
        desktopTaskId: '01900000-0000-7000-8000-000000000002',
        desktopUploadRetries: 2,
        ignoredFailedDesktopTaskId: '01900000-0000-7000-8000-000000000001',
    );
    expect($codec->decodeCheckpoint($codec->encodeCheckpoint($retryProgress)))->toEqual($retryProgress);

    $blob = new BlobReference(
        LedgerFixtures::uuid(),
        LedgerFixtures::uuid(),
        ContentHash::of('abc'),
        'local',
        'blobs/test',
        3,
    );
    $result = new DownloadResult(
        new DocumentHead(10, 2, 1),
        new VerifiedArtifact(
            new StorageReservationRequest(
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
                1,
                1024,
                StoragePhase::Download,
                'local',
            ),
            ContentHash::of('abc'),
            3,
        ),
        new SourceDocumentMetadata('doc.bin', 'application/download', '"e1"', detectedExtension: 'xlsx'),
        preCataloguedBlob: $blob,
    );

    $decoded = $codec->decodeResult($codec->encodeResult($result));
    expect($decoded)->toEqual($result)
        ->and($decoded->metadata->detectedExtension)->toBe('xlsx')
        ->and($decoded->preCataloguedBlob)->toEqual($blob);
});

test('ProfileResolver::profileByKey и RuntimeDownloadHandler используют eis-download профиль когда он задан', function (): void {
    $registry = CallerFixtures::platform($this->wire);
    CallerFixtures::healthReady();
    $this->wire->respond('/document', "%PDF-1.4\nok\n%%EOF", headers: ['Content-Type' => 'application/pdf']);

    $profileId = new PxmUuid(LedgerFixtures::uuid()->value);
    $directId = new PxmUuid(ProxymaCallerFixtures::DIRECT_ROUTE_ID);
    $actor = new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'register eis-download', 0, PxmUuid::random()->value);
    app(CatalogCommands::class)->upsertProfile(
        new C\UpsertRouteProfileCommand($profileId, TenantKey::system(), 'eis-download', [$directId], 'uniform_random', $actor)
    );
    $bind = app(BindingCommands::class);
    foreach ([['platform', (string) $registry->platform_id], ['system', 'network']] as [$subjectType, $subjectId]) {
        $bind->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef(TenantKey::system(), $subjectType, $subjectId),
            null,
            'fixture-caller',
            new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'clear fixture profile pin', 1, PxmUuid::random()->value),
            panelKey: 'default',
            slotKey: 'download',
        ));
        $bind->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef(TenantKey::system(), $subjectType, $subjectId),
            null,
            'fixture-caller',
            new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'clear fixture profile pin', 1, PxmUuid::random()->value),
            panelKey: 'agelto.document',
            slotKey: 'download',
        ));
    }
    CallerFixtures::healthReady();

    $resolved = app(ProfileResolver::class)->profileByKey('eis-download');
    expect($resolved->profileId->value)->toBe($profileId->value);

    $procurement = Procurement::factory()->create(['platform_id' => $registry->platform_id, 'registry_id' => $registry->id]);
    $ref = new DocumentReference(
        new SourceIdentity(
            new PlatformCode('eis'),
            new SourceIdentifierType($procurement->source_identity_type),
            new SourceIdentifierValue($procurement->source_identity_value),
        ),
        'fixture',
        'eis-download.pdf',
        $this->wire->url('/document'),
        new SourceDocumentKey('fixture:eis-download', 1),
    );
    DB::transaction(fn () => app(DocumentCatalogRepository::class)->upsertReference($procurement, $ref, ContentHash::of('access')));
    app()->instance(RuntimeDownloadHandler::class, app()->makeWith(RuntimeDownloadHandler::class, ['urls' => $this->wire->policy()]));
    app()->forgetInstance(StageRegistry::class);
    $this->artisan('process:sync-documents')->assertSuccessful();
    expect(app(DocumentFeeder::class)->reconcile())->toBe(0)
        ->and(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1);
    $work = DB::table('prc_process_work')->where('stage', 'download')->sole();
    expect(app(WorkFeeder::class)->tick('download'))->toBe(1);

    (new ExecuteWorkJob($work->id, 1, LedgerFixtures::uuid()->value))
        ->handle(app(WorkRunner::class));

    expect(DB::table('prc_process_work')->where('id', $work->id)->value('state'))->toBe('succeeded')
        ->and(DB::table('pxm_operations')->orderByDesc('created_at')->value('profile_id'))->toBe($profileId->value);
});

test('TransportDeferred с сохранёнными частичными байтами докачивается через Range и If-Range и собирает верный SHA-256', function (): void {
    $fullPayload = "%PDF-1.4\n".str_repeat('R', 96)."\n%%EOF\n";
    $firstHalf = substr($fullPayload, 0, 48);
    $secondHalf = substr($fullPayload, 48);
    $total = strlen($fullPayload);

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $calls = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$calls, $firstHalf, $secondHalf, $total) {
            $calls[] = $payload->headers;
            if (count($calls) === 1) {
                return new TransportDeferred(
                    NetworkDeferralReason::AttemptsExhausted,
                    new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()),
                    null,
                    LedgerFixtures::uuid(),
                    new ResponseEnvelope(
                        200,
                        ['Content-Length' => [(string) $total], 'ETag' => ['"eis-trunc-1"'], 'Content-Type' => ['application/pdf']],
                        makeBinaryArtifact($firstHalf),
                        strlen($firstHalf),
                        strlen($firstHalf),
                    ),
                );
            }

            return new TransportSucceeded(new ResponseEnvelope(
                206,
                [
                    'Content-Range' => ['bytes 48-'.($total - 1).'/'.$total],
                    'Content-Length' => [(string) strlen($secondHalf)],
                    'ETag' => ['"eis-trunc-1"'],
                    'Content-Type' => ['application/pdf'],
                ],
                makeBinaryArtifact($secondHalf),
                strlen($secondHalf),
                strlen($secondHalf),
            ));
        },
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($calls)->toHaveCount(2)
        ->and($calls[1])->toHaveKey('range', 'bytes=48-')
        ->and($calls[1])->toHaveKey('if-range', '"eis-trunc-1"')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe($total)
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $fullPayload));
});

test('Varnish 0-byte 200 OK исключает отказавший RU egress на повторе и ротирует к другому маршруту', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $seenExclusions = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(
        function (OutboundRequestPlan $plan) use (&$seenExclusions) {
            $seenExclusions[] = $plan->excludedEgressIds;
            if (count($seenExclusions) === 1) {
                return new TransportSucceeded(
                    new ResponseEnvelope(200, ['Content-Type' => ['application/pdf']], makeBinaryArtifact(''), 0, 0),
                    LedgerFixtures::uuid(),
                    'ru-egress-1',
                );
            }

            $pdf = "%PDF-1.4\nrotated-ok\n%%EOF\n";

            return new TransportSucceeded(
                new ResponseEnvelope(200, ['Content-Type' => ['application/pdf']], makeBinaryArtifact($pdf), strlen($pdf), strlen($pdf)),
                LedgerFixtures::uuid(),
                'ru-egress-2',
            );
        },
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $outcome1 = $handler->execute($input, $context);
    expect($outcome1)->toBeInstanceOf(StageDeferred::class);
    app(WorkFinalizer::class)->finish($context->lease(), $outcome1);
    expect($context->lease()->checkpoint?->stageProgress?->excludedEgressIds)->toBe(['ru-egress-1']);

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $outcome2 = $handler->execute($input, $ctx2);

    expect($outcome2)->toBeInstanceOf(StageSucceeded::class)
        ->and($seenExclusions)->toBe([[], ['ru-egress-1']]);
});

test('обычные 403 и 429 (включая RateLimit TransportDeferred) инкрементируют httpWafFailures до эскалации', function (string $scenario): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $nonRefreshAccess = new class($f) implements DocumentAccessResolver
    {
        public function __construct(private DownloadFixtures $fixture) {}

        public function resolve(DownloadInput $input, ExecutionContext $execution, bool $refresh = false): DocumentFetchPlan|FetchBlocked
        {
            if ($refresh) {
                return new FetchBlocked(NetworkBlockedReason::PolicyReview);
            }

            return $this->fixture->plan($this->fixture->path);
        }
    };

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->times(3)->andReturnUsing(function () use ($scenario) {
        return match ($scenario) {
            'http_403' => new TransportSucceeded(new ResponseEnvelope(403, ['Content-Type' => ['text/plain']], makeBinaryArtifact('forbidden'), 9, 9)),
            'http_429' => new TransportSucceeded(new ResponseEnvelope(429, ['Content-Type' => ['text/plain']], makeBinaryArtifact('rate limit'), 10, 10)),
            'rate_limit_deferred' => new TransportDeferred(
                NetworkDeferralReason::RateLimit,
                new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()),
                new FinalHttpResponseEvidence(LedgerFixtures::uuid(), 429, new DecodedTextBody('too many requests', 'UTF-8')),
                LedgerFixtures::uuid(),
            ),
        };
    });

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $nonRefreshAccess,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $o1 = $handler->execute($input, $context);
    expect($o1)->toBeInstanceOf(StageDeferred::class)->and($o1->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($context->lease(), $o1);
    expect($context->lease()->checkpoint?->stageProgress?->httpWafFailures)->toBe(1);

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $o2 = $handler->execute($input, $ctx2);
    expect($o2)->toBeInstanceOf(StageDeferred::class)->and($o2->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $o2);
    expect($ctx2->lease()->checkpoint?->stageProgress?->httpWafFailures)->toBe(2);

    $lease3 = FinalizeFixtures::rerun($work);
    $ctx3 = new ExecutionContext($lease3, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $o3 = $handler->execute($input, $ctx3);
    expect($o3)->toBeInstanceOf(StageDeferred::class)->and($o3->reason)->toBe(DeferralReason::WaitingRemoteJob);
    expect(DB::table(SchemaTables::table('tasks').' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->value('t.status'))->toBe('pending');
})->with(['403' => 'http_403', '429' => 'http_429', 'rate_limit_deferred' => 'rate_limit_deferred']);

test('крупный 403 (> 65 KiB) с Anubis HTML в префиксе немедленно эскалируется без refresh', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $largeAnubis = '<html><body><script id="anubis_challenge" src="/.within.website/x/cmd/anubis/static/main.js"></script>'
        .str_repeat('X', 70_000).'</body></html>';

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        403,
        ['Content-Type' => ['text/html; charset=utf-8']],
        makeBinaryArtifact($largeAnubis),
        strlen($largeAnubis),
        strlen($largeAnubis),
    )));

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob)
        ->and($f->access->refreshes)->toBe(0);
});

test('повтор при активной desktopTaskId в checkpoint ожидает desktop-задачу без повторного HTTP', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $anubisHtml = '<html><body><script id="anubis_challenge" src="/.within.website/x/cmd/anubis/static/main.js"></script></body></html>';
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        200,
        ['Content-Type' => ['text/html; charset=utf-8']],
        makeBinaryArtifact($anubisHtml),
        strlen($anubisHtml),
        strlen($anubisHtml),
    )));

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $first = $handler->execute($input, $context);
    expect($first)->toBeInstanceOf(StageDeferred::class)->and($first->reason)->toBe(DeferralReason::WaitingRemoteJob);
    app(WorkFinalizer::class)->finish($context->lease(), $first);

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));

    $noHttpOutbound = Mockery::mock(PlatformOutbound::class);
    $noHttpOutbound->shouldNotReceive('execute');
    $retryHandler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $noHttpOutbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $second = $retryHandler->execute($input, $ctx2);

    expect($second)->toBeInstanceOf(StageDeferred::class)
        ->and($second->reason)->toBe(DeferralReason::WaitingRemoteJob);
});

test('GSFX ZIP с Properties.txt и Data.xml после 8 KiB и ошибочным именем .pdf определяется как gsfx', function (): void {
    $zipPath = tempnam(sys_get_temp_dir(), 'gsfx-over-8k-');
    assert(is_string($zipPath));
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('00-padding.bin', random_bytes(12_288));
    $zip->addFromString('Properties.txt', "Version=1\n");
    $zip->addFromString('Data.xml', '<Estimate/>');
    $zip->close();
    $bytes = file_get_contents($zipPath);
    @unlink($zipPath);
    assert(is_string($bytes));

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        200,
        ['Content-Type' => ['application/pdf'], 'Content-Disposition' => ['attachment; filename="estimate.pdf"']],
        makeBinaryArtifact($bytes),
        strlen($bytes),
        strlen($bytes),
    )));

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->metadata->detectedExtension)->toBe('gsfx');
});

test('DownloadStageCodec декодирует исторические v1 результаты без detected_extension как null', function (): void {
    $codec = new DownloadStageCodec;
    $legacyPayload = json_encode([
        'document' => 10,
        'generation' => 2,
        'version' => 1,
        'reservation' => LedgerFixtures::uuid()->value,
        'domain' => LedgerFixtures::uuid()->value,
        'token' => LedgerFixtures::uuid()->value,
        'owner_generation' => 1,
        'ceiling' => 1024,
        'phase' => StoragePhase::Download->value,
        'disk' => 'local',
        'work' => null,
        'attempt' => null,
        'operation' => null,
        'hash' => ContentHash::of('abc')->hex,
        'bytes' => 3,
        'filename' => 'legacy.pdf',
        'mime' => 'application/pdf',
        'etag' => '"v1"',
        'last_modified' => null,
    ], JSON_THROW_ON_ERROR);

    $decoded = $codec->decodeResult(new VersionedPayload($legacyPayload, 1));
    expect($decoded)->toBeInstanceOf(DownloadResult::class)
        ->and($decoded->metadata->detectedExtension)->toBeNull()
        ->and($decoded->metadata->filename)->toBe('legacy.pdf');
});

test('DocumentFetchPlan допускает таймаут 300s и отклоняет 301s, а CatalogDocumentAccess передаёт refererUrl закупки', function (): void {
    $f = new DownloadFixtures($this->wire);
    $profile300 = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null, 'total_seconds' => 300]);
    $profile301 = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null, 'total_seconds' => 301]);
    $outbound300 = new OutboundRequestPlan(LedgerFixtures::uuid(), $f->network->target, 'GET', $this->wire->url('/doc'), $profile300, TrafficClass::Download, IdempotencyClass::ReadOnly);
    $outbound301 = new OutboundRequestPlan(LedgerFixtures::uuid(), $f->network->target, 'GET', $this->wire->url('/doc'), $profile301, TrafficClass::Download, IdempotencyClass::ReadOnly);

    expect(new DocumentFetchPlan($outbound300, 'big.pdf'))->toBeInstanceOf(DocumentFetchPlan::class)
        ->and(fn () => new DocumentFetchPlan($outbound301, 'big.pdf'))->toThrow(InvalidArgumentException::class);

    $procurement = Procurement::query()->findOrFail($f->document->procurement_id);
    $referer = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=01234567890';
    $procurement->update(['detail_url' => $referer]);

    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions($f->network->code, [
        new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl($this->wire->url('/document')->reveal()), [$profile300]),
    ]));
    $docUrl = $this->wire->url('/document')->reveal();
    $doc = Document::query()->findOrFail($f->document->id);
    $doc->update(['access_descriptor' => json_encode(['url' => $docUrl, 'expires_at' => null], JSON_THROW_ON_ERROR)]);

    [$input, $work, $context] = $f->running();
    $plan = app(CatalogDocumentAccess::class)->resolve($input, $context);
    expect($plan)->toBeInstanceOf(DocumentFetchPlan::class)
        ->and($plan->refererUrl)->toBe($referer);
});

test('CallerOutbound и EgressExcludingSnapshots реально ротируют к другому RU egress при повторе 0-byte 200 OK', function (): void {
    $registry = CallerFixtures::platform($this->wire);
    CallerFixtures::healthReady();
    $this->wire->respond('/document', '');
    $this->wire->respond('/document', "%PDF-1.4\nrotated-real\n%%EOF", headers: ['Content-Type' => 'application/pdf']);

    $tenant = TenantKey::system();
    $actor = fn () => new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'two ru egresses', 0, PxmUuid::random()->value);
    $route1Id = new PxmUuid(LedgerFixtures::uuid()->value);
    $route2Id = new PxmUuid(LedgerFixtures::uuid()->value);
    $catalog = app(CatalogCommands::class);
    $catalog->upsertRoute(new C\UpsertRouteCommand($route1Id, $tenant, 'ru-route-1', C\RouteKind::Direct, null, true,
        C\EgressIdentity::explicit('ru-ip-1'), null, false, $actor()));
    $catalog->upsertRoute(new C\UpsertRouteCommand($route2Id, $tenant, 'ru-route-2', C\RouteKind::Direct, null, true,
        C\EgressIdentity::explicit('ru-ip-2'), null, false, $actor()));

    $profileId = new PxmUuid(LedgerFixtures::uuid()->value);
    $catalog->upsertProfile(new C\UpsertRouteProfileCommand($profileId, $tenant, 'eis-download', [$route1Id, $route2Id], 'uniform_random', $actor()));

    $origin = C\CanonicalOrigin::fromUrl($this->wire->url('/')->reveal());
    $budgets = [];
    foreach ([[$route1Id, 'ru-ip-1'], [$route2Id, 'ru-ip-2']] as [$rId, $egressKey]) {
        $budgets[] = new BudgetConstraint($origin->routeScopeKey($rId), 10_000, 3, 2, true);
        $budgets[] = new BudgetConstraint($origin->egressScopeKey(new C\EgressIdentity($egressKey)), 10_000, 3, 2, true);
    }
    $targetId = new PxmUuid(DB::table('prc_proxyma_target_links')->where('tenant_key', TenantKey::SYSTEM)->value('target_id'));
    $targetRevision = (int) DB::table('pxm_targets')->where('tenant_key', TenantKey::SYSTEM)->where('id', $targetId->value)->value('revision');
    $catalog->upsertTarget(new C\UpsertTargetCommand(
        $targetId,
        $tenant,
        'source:'.$targetId->value,
        $origin,
        'default',
        new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'two ru egresses target budgets', $targetRevision, PxmUuid::random()->value),
        $budgets,
    ));

    $bind = app(BindingCommands::class);
    foreach ([['platform', (string) $registry->platform_id], ['system', 'network']] as [$subjectType, $subjectId]) {
        $bind->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef($tenant, $subjectType, $subjectId),
            null,
            'fixture-caller',
            new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'clear fixture pin', 1, PxmUuid::random()->value),
            panelKey: 'agelto.document',
            slotKey: 'download',
        ));
    }
    CallerFixtures::healthReady();

    $procurement = Procurement::factory()->create(['platform_id' => $registry->platform_id, 'registry_id' => $registry->id]);
    $ref = new DocumentReference(
        new SourceIdentity(
            new PlatformCode('eis'),
            new SourceIdentifierType($procurement->source_identity_type),
            new SourceIdentifierValue($procurement->source_identity_value),
        ),
        'fixture',
        'rotate.pdf',
        $this->wire->url('/document'),
        new SourceDocumentKey('fixture:rotate', 1),
    );
    DB::transaction(fn () => app(DocumentCatalogRepository::class)->upsertReference($procurement, $ref, ContentHash::of('access')));
    app()->instance(RuntimeDownloadHandler::class, app()->makeWith(RuntimeDownloadHandler::class, ['urls' => $this->wire->policy()]));
    app()->forgetInstance(StageRegistry::class);
    $this->artisan('process:sync-documents')->assertSuccessful();
    expect(app(DocumentFeeder::class)->reconcile())->toBe(0)
        ->and(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1);
    $workId = DB::table('prc_process_work')->where('stage', 'download')->value('id');
    expect(app(WorkFeeder::class)->tick('download'))->toBe(1);

    (new ExecuteWorkJob($workId, 1, LedgerFixtures::uuid()->value))
        ->handle(app(WorkRunner::class));

    expect(DB::table('prc_process_work')->where('id', $workId)->value('state'))->toBe('deferred');
    $workRow = DB::table('prc_process_work')->where('id', $workId)->sole(['checkpoint']);
    $envelope = json_decode($workRow->checkpoint, true, flags: JSON_THROW_ON_ERROR);
    $cp = (new DownloadStageCodec)->decodeCheckpoint(new VersionedPayload(
        json_encode($envelope['stage_progress']['payload'], JSON_THROW_ON_ERROR),
        $envelope['stage_progress']['schema_version'],
    ));
    expect($cp)->toBeInstanceOf(DownloadProgress::class)
        ->and($cp->varnishEmptyRetries)->toBe(1)
        ->and($cp->excludedEgressIds)->toHaveCount(1);
    $firstEgress = $cp->excludedEgressIds[0];
    expect($firstEgress)->toBeIn(['ru-ip-1', 'ru-ip-2']);

    DB::table('prc_process_work')->where('id', $workId)->update([
        'state' => 'ready',
        'reason_code' => null,
        'due_at' => null,
    ]);
    expect(app(WorkFeeder::class)->tick('download'))->toBe(1);

    (new ExecuteWorkJob($workId, 2, LedgerFixtures::uuid()->value))
        ->handle(app(WorkRunner::class));

    expect(DB::table('prc_process_work')->where('id', $workId)->value('state'))->toBe('succeeded');
    $attempts = DB::table('pxm_attempts')->orderBy('created_at')->pluck('snapshot')->map(fn (string $s): string => json_decode($s, true)['egress_key'])->all();
    expect($attempts)->toHaveCount(2)
        ->and($attempts[0])->toBe($firstEgress)
        ->and($attempts[1])->not->toBe($firstEgress)
        ->and($attempts[1])->toBeIn(['ru-ip-1', 'ru-ip-2']);
});

test('Range-возобновление получает неизвестную длину из Content-Range, обновляет physicalRequestId и сохраняет send ceiling', function (): void {
    $fullPayload = "%PDF-1.4\n".str_repeat('N', 96)."\n%%EOF\n";
    $firstHalf = substr($fullPayload, 0, 48);
    $secondHalf = substr($fullPayload, 48);
    $total = strlen($fullPayload);

    $f = new DownloadFixtures($this->wire);
    $f->sendLimit = 2;
    [$input, $work, $context] = $f->running();

    $seenPlans = [];
    $seenHeaders = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$seenPlans, &$seenHeaders, $firstHalf, $secondHalf, $total) {
            $seenPlans[] = $plan;
            $seenHeaders[] = $payload->headers;
            if (count($seenPlans) === 1) {
                // Initial truncated 200 without Content-Length -> rangeTotal === null
                return new TransportDeferred(
                    NetworkDeferralReason::AttemptsExhausted,
                    new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()),
                    null,
                    LedgerFixtures::uuid(),
                    new ResponseEnvelope(
                        200,
                        ['ETag' => ['"null-total-etag"'], 'Content-Type' => ['application/pdf']],
                        makeBinaryArtifact($firstHalf),
                        strlen($firstHalf),
                        strlen($firstHalf),
                    ),
                );
            }

            return new TransportSucceeded(new ResponseEnvelope(
                206,
                [
                    'Content-Range' => ['bytes 48-'.($total - 1).'/'.$total],
                    'Content-Length' => [(string) strlen($secondHalf)],
                    'ETag' => ['"null-total-etag"'],
                    'Content-Type' => ['application/pdf'],
                ],
                makeBinaryArtifact($secondHalf),
                strlen($secondHalf),
                strlen($secondHalf),
            ));
        },
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($seenPlans)->toHaveCount(2)
        ->and($seenPlans[1]->physicalRequestId->value)->not->toBe($seenPlans[0]->physicalRequestId->value)
        ->and($seenPlans[1]->sendLimit)->toBe(2)
        ->and($seenHeaders[1])->toHaveKey('range', 'bytes=48-')
        ->and($seenHeaders[1])->toHaveKey('if-range', '"null-total-etag"')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe($total)
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $fullPayload));
});

test('206 с промежуточной частью не завершает загрузку по одной длине этой части', function (bool $initialLength, ?string $range, bool $interrupted, bool $restart): void {
    $pdf = "%PDF-1.4\n".str_repeat('N', 96)."\n%%EOF\n";
    // A known digest permits legacy servers that omit Content-Range on 206.
    $f = new DownloadFixtures($this->wire, expectedHash: $initialLength ? ContentHash::of($pdf) : null);
    $f->sendLimit = 3;
    [$input, , $context] = $f->running();

    $headers = ['ETag' => ['"fixture-etag"'], 'Content-Type' => ['application/pdf']];
    $first = new ResponseEnvelope(200, $headers + ($initialLength ? ['Content-Length' => ['112']] : []), makeBinaryArtifact(substr($pdf, 0, 48)), 48, 48);
    $middle = new ResponseEnvelope(206, $headers + ['Content-Length' => [$interrupted ? '64' : '32']] + ($range === null ? [] : ['Content-Range' => [$range]]), makeBinaryArtifact(substr($pdf, 48, 32)), 32, 32);
    $last = $restart
        ? new ResponseEnvelope(200, $headers + ['Content-Length' => ['112']], makeBinaryArtifact($pdf), 112, 112)
        : new ResponseEnvelope(206, $headers + ['Content-Length' => ['32'], 'Content-Range' => ['bytes 80-111/112']], makeBinaryArtifact(substr($pdf, 80)), 32, 32);
    $partial = static fn (ResponseEnvelope $response) => new TransportDeferred(
        NetworkDeferralReason::AttemptsExhausted,
        new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()),
        null,
        LedgerFixtures::uuid(),
        $response,
    );
    $responses = [$partial($first), $interrupted ? $partial($middle) : new TransportSucceeded($middle), new TransportSucceeded($last)];
    $calls = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->times(3)->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$calls, $responses) {
            $calls[] = ['headers' => $payload->headers, 'id' => $plan->physicalRequestId->value];

            return $responses[count($calls) - 1];
        },
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect(array_unique(array_column($calls, 'id')))->toHaveCount(3)
        ->and($calls[1]['headers'])->toHaveKey('range', 'bytes=48-')->toHaveKey('if-range', '"fixture-etag"')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe(strlen($pdf))
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $pdf));
    if ($restart) {
        expect($calls[2]['headers'])->not->toHaveKey('range')->not->toHaveKey('if-range');
    } else {
        expect($calls[2]['headers'])->toHaveKey('range', 'bytes=80-')->toHaveKey('if-range', '"fixture-etag"');
    }
})->with([
    'неизвестный размер требует полного GET' => [false, null, false, true],
    'оборванная часть без полной длины требует полного GET' => [false, null, true, true],
    'длина известна по исходному ответу' => [true, null, false, false],
    'длина известна из диапазона' => [false, 'bytes 48-79/112', false, false],
    'повторный обрыв с известным диапазоном' => [false, 'bytes 48-111/112', true, false],
]);

test('неподтверждённая докачка отбрасывается и повторяет полный GET без подмены версии', function (int $status, ?string $range, bool $interrupted): void {
    $pdf = "%PDF-1.4\n".str_repeat('A', 48).str_repeat('B', 48)."\n%%EOF\n";
    $f = new DownloadFixtures($this->wire);
    $f->sendLimit = 3;
    [$input, , $context] = $f->running();
    $headers = ['ETag' => ['"same-version"'], 'Content-Type' => ['application/pdf']];
    $first = makeBinaryArtifact(substr($pdf, 0, 56));
    // Same ETag and length as the missing half, but this is the first half again.
    $wrong = makeBinaryArtifact($status === 416 ? '' : substr($pdf, 0, 56));
    $part = new ResponseEnvelope($status, $headers + ['Content-Length' => [(string) $wrong->bytes]]
        + ($range === null ? [] : ['Content-Range' => [$range]]), $wrong, $wrong->bytes, $wrong->bytes);
    $responses = [
        new TransportSucceeded(new ResponseEnvelope(200, $headers + ['Content-Length' => ['112']], $first, 56, 56)),
        $interrupted
            ? new TransportDeferred(NetworkDeferralReason::AttemptsExhausted, new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()), partialResponse: $part)
            : new TransportSucceeded($part),
        new TransportSucceeded(new ResponseEnvelope(200, $headers + ['Content-Length' => ['112']], makeBinaryArtifact($pdf), 112, 112)),
    ];
    $calls = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->times(3)->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$calls, $responses) {
            $calls[] = ['headers' => $payload->headers, 'id' => $plan->physicalRequestId->value];

            return $responses[count($calls) - 1];
        },
    );
    $handler = app()->makeWith(DownloadHandler::class, ['access' => $f->access, 'outbound' => $outbound]);
    $outcome = $handler->execute($input, $context);

    expect(array_unique(array_column($calls, 'id')))->toHaveCount(3)
        ->and($calls[1]['headers'])->toHaveKey('range', 'bytes=56-')->toHaveKey('if-range', '"same-version"')
        ->and($calls[2]['headers'])->not->toHaveKey('range')->not->toHaveKey('if-range')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe(strlen($pdf))
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $pdf));
    Storage::disk('local')->assertMissing([$first->artifact->key, $wrong->artifact->key]);
})->with([
    '206 без смещения при известном размере' => [206, null, false],
    'оборванный 206 без смещения при известном размере' => [206, null, true],
    '416 с длиной префикса не подтверждает полноту' => [416, 'bytes */56', false],
    '200 с диапазоном вместо целого объекта' => [200, 'bytes 0-55/112', false],
]);

test('повторяющийся 200 с фрагментом откладывает работу и не публикует версию', function (): void {
    $f = new DownloadFixtures($this->wire);
    $f->sendLimit = 4;
    [$input, , $context] = $f->running();
    $keys = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->times(4)->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$keys) {
            expect($payload->headers)->not->toHaveKey('range');
            $fragment = makeBinaryArtifact('%PDF-fragment');
            $keys[] = $fragment->artifact->key;

            return new TransportSucceeded(new ResponseEnvelope(200, [
                'Content-Length' => ['13'], 'Content-Range' => ['bytes 0-12/26'],
            ], $fragment, 13, 13));
        },
    );
    $handler = app()->makeWith(DownloadHandler::class, ['access' => $f->access, 'outbound' => $outbound]);

    expect($handler->execute($input, $context))->toBeInstanceOf(StageDeferred::class)
        ->and(DB::table('prc_document_versions')->where('document_id', $input->documentId)->count())->toBe(0);
    Storage::disk('local')->assertMissing($keys);
});

test('докачка отклоняет противоречивые границы завершённого 206 и удаляет временные части', function (string $range, string $length): void {
    $pdf = "%PDF-1.4\n".str_repeat('N', 96)."\n%%EOF\n";
    $f = new DownloadFixtures($this->wire);
    [$input, , $context] = $f->running();
    $headers = ['ETag' => ['"fixture-etag"'], 'Content-Type' => ['application/pdf']];
    $first = makeBinaryArtifact(substr($pdf, 0, 48));
    $middle = makeBinaryArtifact(substr($pdf, 48, 32));
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturn(
        new TransportSucceeded(new ResponseEnvelope(200, $headers + ['Content-Length' => ['112']], $first, 48, 48)),
        new TransportSucceeded(new ResponseEnvelope(206, $headers + ['Content-Range' => [$range], 'Content-Length' => [$length]], $middle, 32, 32)),
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::TargetCooldown);
    Storage::disk('local')->assertMissing([$first->artifact->key, $middle->artifact->key]);
})->with([
    'повтор байта' => ['bytes 47-78/112', '32'],
    'изменение полного размера' => ['bytes 48-79/113', '32'],
    'интервал не совпадает с Content-Length' => ['bytes 48-79/112', '31'],
    'получено меньше объявленного' => ['bytes 48-111/112', '64'],
    'некорректная длина' => ['bytes 48-79/112', 'abc'],
    'выход за предел файла' => ['bytes 48-112/112', '65'],
]);

test('усечённый 200 без сильного ETag и без expectedHash сбрасывает частичные байты и перезапускает чистый GET без Range', function (string $scenario): void {
    $fullPayload = "%PDF-1.4\n".str_repeat('M', 80)."\n%%EOF\n";
    $firstHalf = substr($fullPayload, 0, 40);
    $total = strlen($fullPayload);

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $calls = [];
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(
        function (OutboundRequestPlan $plan, $ctx, HttpRequestPayload $payload) use (&$calls, $firstHalf, $fullPayload, $total, $scenario) {
            $calls[] = ['plan' => $plan, 'headers' => $payload->headers];
            if (count($calls) === 1) {
                $headers = ['Content-Length' => [(string) $total], 'Content-Type' => ['application/pdf']];
                if ($scenario === 'weak_etag') {
                    $headers['ETag'] = ['W/"weak-etag"'];
                }

                return new TransportSucceeded(new ResponseEnvelope(
                    200,
                    $headers,
                    makeBinaryArtifact($firstHalf),
                    strlen($firstHalf),
                    strlen($firstHalf),
                ));
            }

            return new TransportSucceeded(new ResponseEnvelope(
                200,
                ['Content-Length' => [(string) $total], 'Content-Type' => ['application/pdf']],
                makeBinaryArtifact($fullPayload),
                $total,
                $total,
            ));
        },
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);

    expect($calls)->toHaveCount(2)
        ->and($calls[1]['plan']->physicalRequestId->value)->not->toBe($calls[0]['plan']->physicalRequestId->value)
        ->and($calls[1]['headers'])->not->toHaveKey('range')
        ->and($calls[1]['headers'])->not->toHaveKey('if-range')
        ->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe($total)
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $fullPayload));
})->with(['missing_etag' => 'missing_etag', 'weak_etag' => 'weak_etag']);

test('реальный CallerOutbound + WireFixture 206 (без Content-Range) с новым physicalRequestId собирает точный SHA-256', function (): void {
    $fullPayload = "%PDF-1.4\n".str_repeat('Z', 120)."\n%%EOF\n";
    $firstHalf = substr($fullPayload, 0, 50);
    $secondHalf = substr($fullPayload, 50);
    $total = strlen($fullPayload);

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $this->wire->respond('/document', $secondHalf, status: 206, headers: [
        'Content-Range' => 'bytes 50-'.($total - 1).'/'.$total,
        'ETag' => '"real-etag-1"',
        'Content-Type' => 'application/pdf',
    ]);

    $transportCall = 0;
    app()->bind(PhysicalTransport::class, function ($app, array $params) use (&$transportCall, $firstHalf, $total) {
        $transportCall++;
        if ($transportCall === 1) {
            return new class($firstHalf, $total, $app->make(ConnectionScope::class)) implements PhysicalTransport
            {
                public function __construct(
                    private string $chunk,
                    private int $total,
                    private ConnectionScope $scope,
                ) {}

                public function sendOnce(AuthorizedWireRequest $request): AttemptResult
                {
                    $request->consume();
                    $stream = fopen('php://temp', 'r+b');
                    assert(is_resource($stream));
                    fwrite($stream, $this->chunk);
                    rewind($stream);

                    return AttemptResult::delivered(new ResponseDescriptor(
                        200,
                        [
                            'content-length' => [(string) $this->total],
                            'etag' => ['"real-etag-1"'],
                            'content-type' => ['application/pdf'],
                        ],
                        new PxmBinaryBodyArtifact(
                            $stream,
                            strlen($this->chunk),
                            new PxmContentHash(hash('sha256', $this->chunk)),
                            $this->scope,
                        ),
                        strlen($this->chunk),
                        strlen($this->chunk),
                    ));
                }
            };
        }

        return new PhysicalHttpTransport(
            $app->make(ConnectionScope::class),
            $app->make(WireSealer::class),
            $params['maxResponseBytes'] ?? 67_108_864,
            $params['cancelled'] ?? null,
            $params['directOnly'] ?? false,
        );
    });

    $outcome = $f->handler()->execute($input, $context);
    $receipts = $this->wire->receipts();
    $demandOperationIds = DB::table(PackageSchema::tables()['demands'])->orderBy('sequence')->pluck('operation_id')->all();

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->artifact->sizeBytes)->toBe($total)
        ->and($outcome->result->artifact->hash->hex)->toBe(hash('sha256', $fullPayload))
        ->and($receipts)->toHaveCount(1)
        ->and(array_change_key_case($receipts[0]['headers'], CASE_LOWER))->toHaveKey('range', 'bytes=50-')
        ->and(array_change_key_case($receipts[0]['headers'], CASE_LOWER))->toHaveKey('if-range', '"real-etag-1"')
        ->and($demandOperationIds)->toHaveCount(2)
        ->and($demandOperationIds[0])->not->toBe($demandOperationIds[1])
        ->and(app(DownloadStorageRepository::class)->sends($context->lease()))->toBe(2);
});

test('TargetCooldown с binary 403 partialResponse (при finalResponse = null) инкрементирует httpWafFailures и эскалирует в browser fallback', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->times(3)->andReturnUsing(function () {
        return new TransportDeferred(
            NetworkDeferralReason::TargetCooldown,
            new RetryAt(now()->addSeconds(5)->toDateTimeImmutable()),
            null,
            LedgerFixtures::uuid(),
            new ResponseEnvelope(
                403,
                ['Content-Type' => ['text/plain']],
                makeBinaryArtifact('waf blocked'),
                11,
                11,
            ),
        );
    });

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $o1 = $handler->execute($input, $context);
    expect($o1)->toBeInstanceOf(StageDeferred::class)->and($o1->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($context->lease(), $o1);
    expect($context->lease()->checkpoint?->stageProgress?->httpWafFailures)->toBe(1);

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $o2 = $handler->execute($input, $ctx2);
    expect($o2)->toBeInstanceOf(StageDeferred::class)->and($o2->reason)->toBe(DeferralReason::TargetCooldown);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $o2);
    expect($ctx2->lease()->checkpoint?->stageProgress?->httpWafFailures)->toBe(2);

    $lease3 = FinalizeFixtures::rerun($work);
    $ctx3 = new ExecutionContext($lease3, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(480), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $o3 = $handler->execute($input, $ctx3);
    expect($o3)->toBeInstanceOf(StageDeferred::class)->and($o3->reason)->toBe(DeferralReason::WaitingRemoteJob);
    expect(DB::table(SchemaTables::table('tasks').' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->value('t.status'))->toBe('pending');
});

test('ExecutorPlatformOutbound с production 300s EIS профилем и маршрутом требующим health probe не откладывает до первой отправки', function (): void {
    $this->wire->respond('/document', "%PDF-1.4\nprobe-300s-ok\n%%EOF\n", headers: ['Content-Type' => 'application/pdf']);
    $registry = CallerFixtures::platform($this->wire);
    CallerFixtures::healthReady();

    $eisDef = app(EisDefinition::class)->definition();
    $prod300Profile = $eisDef->endpoints->get('document')->profile;
    expect($prod300Profile->totalSeconds)->toBe(300);

    $sourceTargetId = DB::table('prc_source_targets')
        ->where('platform_id', $registry->platform_id)
        ->where('capability', 'download')
        ->where('canonical_origin', $this->wire->url('/')->origin->value())
        ->whereNull('retired_at')
        ->value('id');
    assert(is_string($sourceTargetId));
    $pxmTargetId = DB::table('prc_proxyma_target_links')
        ->where('tenant_key', TenantKey::SYSTEM)
        ->where('source_target_id', $sourceTargetId)
        ->value('target_id');
    assert(is_string($pxmTargetId));

    // Open target_health with expired open_until so CallerSendFacts::needsProbe() is true
    DB::table(PackageSchema::tables()['target_health'])->where('target_id', $pxmTargetId)
        ->update(['state' => 'open', 'open_until' => DB::raw("clock_timestamp() - interval '1 second'"), 'availability' => 'unavailable']);

    ExecutionFixtures::authority([StageCode::Download]);
    $procurement = Procurement::factory()->create(['platform_id' => $registry->platform_id, 'registry_id' => $registry->id]);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $registry->platform_id,
        'source_url' => null,
        'source_document_key' => 'document:probe-300s-'.bin2hex(random_bytes(4)),
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => $this->wire->url('/document')->reveal(), 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);
    $intent = LedgerFixtures::uuid();
    $accessHash = LedgerFixtures::hash('access-probe-300s');
    $work = new WorkId(LedgerFixtures::uuid());
    DB::transaction(function () use ($doc, $registry, $intent, $accessHash, $work): void {
        app(WorkStoreRepository::class)->storeIntent(
            $intent,
            ContentHash::of('document-acquisition:'.$doc->id.':1'),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $doc->id),
            LedgerFixtures::hash('semantic'),
            $accessHash,
            1,
            1,
            IntentState::Active,
        );
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $work,
            input: new DownloadInput($doc->id, $intent, 1, $accessHash),
            inputRevision: 1,
            intentId: $intent,
            cohortKey: 'platform:eis',
            platformId: $registry->platform_id,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'platform:eis');
    $context = app(ExecutionContextFactory::class)->open(FinalizeFixtures::running($work));

    $resolver = app(ProfileResolver::class);
    $routes = $resolver->profile();

    $plan300 = new OutboundRequestPlan(
        ProcessUuid::random(),
        new ProcessUuid($sourceTargetId),
        'GET',
        $this->wire->url('/document'),
        $prod300Profile,
        TrafficClass::Download,
        IdempotencyClass::ReadOnly,
    );

    $outbound = new ExecutorPlatformOutbound(
        app(CallerOutbound::class),
        ProxymaCallerFixtures::gate(ProxymaCallerFixtures::DIRECT_ROUTE_ID),
        $this->wire->policy(),
        new TransferBudget(262144, 262144),
        $routes,
        $registry->platform_id,
    );

    $result = $outbound->execute($plan300, $context);
    expect($result)->toBeInstanceOf(TransportSucceeded::class)
        ->and($result->response->status)->toBe(200)
        ->and($this->wire->receipts())->toHaveCount(1)
        ->and(DB::table('pxm_operations')->orderByDesc('created_at')->value('purpose'))->toBe('probe');
});

test('CatalogDocumentAccess выводит канонический URL карточки ЕИС для refererUrl при detail_url = null', function (): void {
    $f = new DownloadFixtures($this->wire);
    $profile300 = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null, 'total_seconds' => 300]);

    $eisPlatform = Platform::query()->firstOrCreate(['code' => 'eis'], ['name' => 'ЕИС', 'status' => 'active']);
    $eisRegistry = Registry::query()->firstOrCreate(['platform_id' => $eisPlatform->id, 'code' => 'fz44'], ['name' => '44-ФЗ', 'settings' => []]);
    $eisDocUrl = $this->wire->url('/document', host: 'second.test')->reveal();
    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
        new SourceTargetDefinition('document', 'download', CanonicalOrigin::fromUrl($eisDocUrl), [$profile300]),
    ]));

    $procurement = Procurement::factory()->create([
        'platform_id' => $eisPlatform->id,
        'registry_id' => $eisRegistry->id,
        'source_identity_type' => 'registry:44fz',
        'source_identity_value' => '0123456789012345678',
        'procedure_type' => 'electronic_auction',
        'procedure_type_raw' => 'Электронный аукцион',
        'detail_url' => null,
    ]);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $eisPlatform->id,
        'source_url' => null,
        'source_document_key' => 'document:eis-referer-'.bin2hex(random_bytes(4)),
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => $eisDocUrl, 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);
    $intent = LedgerFixtures::uuid();
    $accessHash = LedgerFixtures::hash('access-eis-referer');
    $work = new WorkId(LedgerFixtures::uuid());
    DB::transaction(function () use ($doc, $eisPlatform, $intent, $accessHash, $work): void {
        app(WorkStoreRepository::class)->storeIntent(
            $intent,
            ContentHash::of('document-acquisition:'.$doc->id.':1'),
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $doc->id),
            LedgerFixtures::hash('semantic'),
            $accessHash,
            1,
            1,
            IntentState::Active,
        );
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $work,
            input: new DownloadInput($doc->id, $intent, 1, $accessHash),
            inputRevision: 1,
            intentId: $intent,
            cohortKey: 'platform:eis',
            platformId: $eisPlatform->id,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'platform:eis');
    $lease = FinalizeFixtures::running($work);
    $context = app(ExecutionContextFactory::class)->open($lease);
    $input = new DownloadInput($doc->id, $intent, 1, $accessHash);

    $plan = app(CatalogDocumentAccess::class)->resolve($input, $context);

    expect($plan)->toBeInstanceOf(DocumentFetchPlan::class)
        ->and($plan->refererUrl)->toBe('https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0123456789012345678');

    $procurement->update(['procedure_type' => null, 'procedure_type_raw' => null]);
    $fallbackPlan = app(CatalogDocumentAccess::class)->resolve($input, $context);
    expect($fallbackPlan)->toBeInstanceOf(DocumentFetchPlan::class)
        ->and($fallbackPlan->refererUrl)->toBe('https://zakupki.gov.ru/epz/order/extendedsearch/results.html?searchString=0123456789012345678');
});

test('DownloadHandler отправляет Referer от EIS-резолвера и полностью опускает Referer для не-EIS площадки при null от резолвера', function (): void {
    $f = new DownloadFixtures($this->wire);
    $profile300 = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null, 'total_seconds' => 300]);

    $nullRefererResolverClass = new class implements DocumentRefererResolver
    {
        public function canonicalCardUrl(string $regNumber, ?string $procedureType = null, ?string $procedureTypeRaw = null, string $tab = 'common-info'): ?string
        {
            return null;
        }

        public function defaultRefererUrl(): ?string
        {
            return null;
        }
    };
    app()->instance($nullRefererResolverClass::class, $nullRefererResolverClass);

    $otherDocUrl = $this->wire->url('/other-doc', host: 'second.test')->reveal();
    $otherDefinition = new class(new Repository(['test' => ['other_doc_url' => $otherDocUrl, 'other_referer_resolver' => $nullRefererResolverClass::class, 'other_profile' => $profile300]])) implements PlatformDefinitionProvider
    {
        public function __construct(private Illuminate\Contracts\Config\Repository $config) {}

        public function definition(): PlatformDefinition
        {
            $pending = new UnsupportedCapability('Other platform test.');
            /** @var RequestProfile $profile */
            $profile = $this->config->get('test.other_profile');
            $docUrl = (string) $this->config->get('test.other_doc_url');
            $resolverClass = (string) $this->config->get('test.other_referer_resolver');
            $endpoint = new EndpointDefinition('document', 'other.document', $docUrl, $profile);

            return new PlatformDefinition(
                code: new PlatformCode('other'),
                version: new AdapterVersion('1'),
                registries: new RegistryDefinitions([new RegistryDefinition('main', new SourceIdentifierType('opaque:other'))]),
                endpoints: new EndpointCatalog([$endpoint]),
                listing: $pending,
                detail: $pending,
                status: $pending,
                documents: $pending,
                checks: new DiagnosticChecks([]),
                sourceTargets: new SourceTargetDefinitions('other', [
                    new SourceTargetDefinition('other.document', 'download', CanonicalOrigin::fromUrl($docUrl), [$profile]),
                ]),
                partitioning: $pending,
                documentRefererResolver: $resolverClass,
            );
        }
    };

    $config = new Repository([
        ...config()->all(),
        'test' => [
            'other_doc_url' => $otherDocUrl,
            'other_referer_resolver' => $nullRefererResolverClass::class,
            'other_profile' => $profile300,
        ],
    ]);
    $config->set('platforms.definitions', [
        'eis' => EisDefinition::class,
        'other' => $otherDefinition::class,
    ]);
    $registry = new PlatformRegistry($config);
    app()->instance(PlatformRegistry::class, $registry);

    $eisPlatform = Platform::query()->firstOrCreate(['code' => 'eis'], ['name' => 'ЕИС', 'status' => 'active']);
    $eisRegistry = Registry::query()->firstOrCreate(['platform_id' => $eisPlatform->id, 'code' => 'fz44'], ['name' => '44-ФЗ', 'settings' => []]);
    $eisDocUrl = $this->wire->url('/eis-doc', host: 'second.test')->reveal();
    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
        new SourceTargetDefinition('document', 'download', CanonicalOrigin::fromUrl($eisDocUrl), [$profile300]),
    ]));

    $otherPlatform = Platform::query()->firstOrCreate(['code' => 'other'], ['name' => 'Other', 'status' => 'active']);
    $otherRegistry = Registry::query()->firstOrCreate(['platform_id' => $otherPlatform->id, 'code' => 'main'], ['name' => 'Main', 'settings' => []]);
    $otherDocUrl = $this->wire->url('/other-doc', host: 'second.test')->reveal();
    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('other', [
        new SourceTargetDefinition('other.document', 'download', CanonicalOrigin::fromUrl($otherDocUrl), [$profile300]),
    ]));

    $runOutgoingHeaders = function (Platform $platform, Registry $registry, string $docUrl, ?string $identityValue, string $tag): array {
        $procurementId = null;
        if ($identityValue !== null) {
            $procurement = Procurement::factory()->create([
                'platform_id' => $platform->id,
                'registry_id' => $registry->id,
                'source_identity_type' => $platform->code === 'eis' ? 'registry:44fz' : 'opaque:other',
                'source_identity_value' => $identityValue,
                'detail_url' => null,
            ]);
            $procurementId = $procurement->id;
        }
        $doc = Document::factory()->create([
            'procurement_id' => $procurementId,
            'platform_id' => $platform->id,
            'source_url' => null,
            'source_document_key' => 'document:referer-headers-'.$tag.'-'.bin2hex(random_bytes(4)),
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'access_descriptor' => json_encode(['url' => $docUrl, 'expires_at' => null], JSON_THROW_ON_ERROR),
        ]);
        $intent = LedgerFixtures::uuid();
        $accessHash = LedgerFixtures::hash('access-headers-'.$tag);
        $work = new WorkId(LedgerFixtures::uuid());
        DB::transaction(function () use ($doc, $platform, $intent, $accessHash, $work): void {
            app(WorkStoreRepository::class)->storeIntent(
                $intent,
                ContentHash::of('document-acquisition:'.$doc->id.':1'),
                StageCode::Download,
                new SubjectKey(SubjectKind::Document, $doc->id),
                LedgerFixtures::hash('semantic'),
                $accessHash,
                1,
                1,
                IntentState::Active,
            );
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $work,
                input: new DownloadInput($doc->id, $intent, 1, $accessHash),
                inputRevision: 1,
                intentId: $intent,
                cohortKey: 'platform:'.$platform->code,
                platformId: $platform->id,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });
        ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'platform:'.$platform->code);
        $lease = FinalizeFixtures::running($work);
        $context = app(ExecutionContextFactory::class)->open($lease);
        $input = new DownloadInput($doc->id, $intent, 1, $accessHash);

        $capturedPayload = null;
        $pdf = "%PDF-1.4\n%%EOF\n";
        $transfer = Storage::fake('transfer');
        $transfer->put('body-'.$tag, $pdf);
        $body = new BinaryBodyArtifact(new ArtifactRef('transfer', 'body-'.$tag, ContentHash::of($pdf)), strlen($pdf));
        $outbound = Mockery::mock(PlatformOutbound::class);
        $outbound->shouldReceive('execute')->once()->andReturnUsing(
            function (OutboundRequestPlan $req, ExecutionContext $ctx, HttpRequestPayload $payload) use (&$capturedPayload, $body, $pdf): TransportSucceeded {
                $capturedPayload = $payload;

                return new TransportSucceeded(new ResponseEnvelope(
                    status: 200,
                    headers: ['content-type' => ['application/pdf']],
                    body: $body,
                    wireBytes: strlen($pdf),
                    decodedBytes: strlen($pdf),
                ));
            },
        );

        $handler = app()->makeWith(DownloadHandler::class, [
            'access' => app(CatalogDocumentAccess::class),
            'outbound' => $outbound,
        ]);
        $outcome = $handler->execute($input, $context);
        expect($outcome)->toBeInstanceOf(StageSucceeded::class);

        return $capturedPayload->headers;
    };

    $eisDefaultHeaders = $runOutgoingHeaders($eisPlatform, $eisRegistry, $eisDocUrl, null, 'eis-default');
    expect($eisDefaultHeaders['referer'] ?? null)->toBe('https://zakupki.gov.ru/');

    $otherHeaders = $runOutgoingHeaders($otherPlatform, $otherRegistry, $otherDocUrl, 'OTHER-42', 'other-null');
    expect(array_key_exists('referer', $otherHeaders))->toBeFalse();
});
