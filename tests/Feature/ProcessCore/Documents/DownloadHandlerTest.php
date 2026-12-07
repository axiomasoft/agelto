<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Jobs\Procurement\Process\ExecuteWorkJob;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Document\DownloadStageCodec;
use App\Services\Procurement\Document\RuntimeDownloadHandler;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Execution\WorkRunner;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog as C;
use Proxyma\Domain\Execution\Uuid as PxmUuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\CallerFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;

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

    // Retry 4 -> escalates to prc_desktop_download_tasks
    $lease4 = FinalizeFixtures::rerun($work);
    $ctx4 = new ExecutionContext($lease4, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $outcome4 = $f->handler()->execute($input, $ctx4);
    expect($outcome4)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome4->reason)->toBe(DeferralReason::WaitingRemoteJob);
    $task = DB::table('prc_desktop_download_tasks')->where('work_id', $work->value->value)->sole();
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
    $task = DB::table('prc_desktop_download_tasks')->where('work_id', $work->value->value)->sole();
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
    expect(app(DocumentFeeder::class)->reconcile())->toBe(1);
    $work = DB::table('prc_process_work')->where('stage', 'download')->sole();
    expect(app(WorkFeeder::class)->tick('download'))->toBe(1);

    (new ExecuteWorkJob($work->id, 1, LedgerFixtures::uuid()->value))
        ->handle(app(WorkRunner::class));

    expect(DB::table('prc_process_work')->where('id', $work->id)->value('state'))->toBe('succeeded')
        ->and(DB::table('pxm_operations')->orderByDesc('created_at')->value('profile_id'))->toBe($profileId->value);
});
