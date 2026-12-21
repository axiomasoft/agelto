<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\BrowseHub\AgeltoPayloadValidator;
use App\Services\Procurement\Document\Download\FilestoreJsonErrorDetector;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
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
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

const FILESTORE_ERROR_141B = '{"message":"Ошибка доступа. Файл с uri priz/0123456789ABCDEF0123456789ABCDEF не опубликован","status":"ERROR"}';
const FILESTORE_ERROR_121B = '{"message":"Ошибка доступа. Файл с uri priz/0123456789AB не опубликован","status":"ERROR"}';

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

function filestoreMakeArtifact(string $bytes): BinaryBodyArtifact
{
    $key = 'outbound/staged/'.LedgerFixtures::uuid()->value;
    Storage::disk('local')->put($key, $bytes);

    return new BinaryBodyArtifact(
        new ArtifactRef('local', $key, ContentHash::of($bytes)),
        strlen($bytes),
    );
}

/**
 * @return array{workstation_id: string, token: string, profile_name: string}
 */
function filestoreProvisionWorkstation(string $namespace): array
{
    $actor = static fn (): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'filestore json error test',
        expectedRevision: 0,
        idempotencyKey: 'filestore-json-'.Str::uuid(),
    );

    $epId = Uuid::random();
    $routeId = Uuid::random();
    $commands = app(CatalogCommands::class);

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $epId,
        TenantKey::system(),
        ProxyProtocol::Http,
        '10.31.0.'.random_int(10, 200),
        8080,
        null,
        $actor(),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $routeId,
        TenantKey::system(),
        'fs-route-'.strtolower(Str::random(6)),
        RouteKind::Proxy,
        $epId,
        true,
        new EgressIdentity('fs-egress-'.strtolower(Str::random(6))),
        null,
        false,
        $actor(),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        Uuid::random(),
        TenantKey::system(),
        'eis-download',
        [$routeId],
        'uniform_random',
        $actor(),
    ));

    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-fs-'.strtolower(Str::random(6)), 'eis-download');
    $profileName = 'pxm-fs-'.strtolower(Str::random(4));
    $binding = $sync->bindProfile($ws['workstation_id'], $profileName, $routeId->value, namespace: $namespace);
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => $profileName,
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    return [
        'workstation_id' => $ws['workstation_id'],
        'token' => $ws['token'],
        'profile_name' => $profileName,
    ];
}

test('FilestoreJsonErrorDetector точно распознаёт 121-141B ошибки ЕИС и не ловит валидные файлы', function (): void {
    expect(strlen(FILESTORE_ERROR_141B))->toBe(141)
        ->and(strlen(FILESTORE_ERROR_121B))->toBe(121);

    expect(FilestoreJsonErrorDetector::detect(FILESTORE_ERROR_141B, 'application/json'))
        ->toMatchArray(['reasonCode' => 'filestore_not_published'])
        ->and(FilestoreJsonErrorDetector::detect(FILESTORE_ERROR_121B, 'application/json'))
        ->toMatchArray(['reasonCode' => 'filestore_not_published'])
        ->and(FilestoreJsonErrorDetector::detect("\xEF\xBB\xBF".FILESTORE_ERROR_141B."\n", 'text/plain; charset=utf-8'))
        ->toMatchArray(['reasonCode' => 'filestore_not_published'])
        ->and(FilestoreJsonErrorDetector::detect('{"message":"Ошибка доступа. Файл не найден","status":"ERROR"}', 'application/json'))
        ->toMatchArray(['reasonCode' => 'filestore_json_error']);

    // Негативные проверки (не ловить ложноположительно).
    $largeJson = json_encode(['status' => 'ERROR', 'message' => 'Ошибка доступа. Файл не опубликован', 'padding' => str_repeat('x', 1200)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect(FilestoreJsonErrorDetector::detect("%PDF-1.4\nbody\n%%EOF\n", 'application/pdf'))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect("PK\x03\x04\x14\x00\x06\x00docx-binary", 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect('{"items":[{"id":1,"name":"Смета"}]}', 'application/json'))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect('{"status":"ERROR","message":"Sample user JSON log"}', 'application/json'))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect('{"status":"ERROR","message":"Ошибка доступа. Файл не опубликован","data":{}}', 'application/json'))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect(FILESTORE_ERROR_141B, 'application/json', totalBytes: 2048))->toBeNull()
        ->and(FilestoreJsonErrorDetector::detect($largeJson, 'application/json'))->toBeNull();
});

test('DesktopTaskError классифицирует filestore_json_error как временный Retry', function (): void {
    expect(DesktopTaskError::FilestoreJsonError->value)->toBe('filestore_json_error')
        ->and(DesktopTaskError::recoveryOf('filestore_json_error'))->toBe(FailureRecovery::Retry)
        ->and(DesktopTaskError::shouldRequeue('filestore_json_error', true))->toBeTrue()
        ->and(DesktopTaskError::shouldRequeue('filestore_json_error', false))->toBeFalse();
});

test('DownloadResponse отклоняет 141B JSON-ошибку filestore при HTTP 200 до записи blob/DocumentVersion и не расходует handler_fault', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        200,
        ['Content-Type' => ['application/json; charset=utf-8']],
        filestoreMakeArtifact(FILESTORE_ERROR_141B),
        strlen(FILESTORE_ERROR_141B),
        strlen(FILESTORE_ERROR_141B),
    )));

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $outcome = $handler->execute($input, $context);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::TargetCooldown)
        ->and(FailurePolicy::counted(DeferralReason::TargetCooldown))->toBeFalse();

    $finalized = app(WorkFinalizer::class)->finish($context->lease(), $outcome);
    expect($finalized->state)->toBe(WorkState::Deferred)
        ->and(DB::table('prc_document_blobs')->count())->toBe(0)
        ->and(DB::table('prc_document_versions')->count())->toBe(0)
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0);

    // Повторная попытка после публикации файла успешно сохраняет валидный PDF.
    $pdf = "%PDF-1.4\npublished-now\n%%EOF\n";
    $retryOutbound = Mockery::mock(PlatformOutbound::class);
    $retryOutbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(new ResponseEnvelope(
        200,
        ['Content-Type' => ['application/pdf']],
        filestoreMakeArtifact($pdf),
        strlen($pdf),
        strlen($pdf),
    )));
    $retryHandler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $retryOutbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $retryOutcome = $retryHandler->execute($input, $ctx2);
    expect($retryOutcome)->toBeInstanceOf(StageSucceeded::class);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $retryOutcome);

    expect(DB::table('prc_document_versions')->where('document_id', $f->document->id)->count())->toBe(1)
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0);
});

test('DownloadResponse отклоняет 141B JSON-ошибку filestore при Range-докачке до записи blob/DocumentVersion', function (): void {
    $firstHalf = substr(FILESTORE_ERROR_141B, 0, 70);
    $secondHalf = substr(FILESTORE_ERROR_141B, 70);
    $total = strlen(FILESTORE_ERROR_141B);

    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $calls = 0;
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->twice()->andReturnUsing(function () use (&$calls, $firstHalf, $secondHalf, $total) {
        $calls++;
        if ($calls === 1) {
            return new TransportSucceeded(new ResponseEnvelope(
                200,
                ['Content-Length' => [(string) $total], 'ETag' => ['"fs-etag"'], 'Content-Type' => ['application/json']],
                filestoreMakeArtifact($firstHalf),
                strlen($firstHalf),
                strlen($firstHalf),
            ));
        }

        return new TransportSucceeded(new ResponseEnvelope(
            206,
            [
                'Content-Range' => ['bytes 70-'.($total - 1).'/'.$total],
                'Content-Length' => [(string) strlen($secondHalf)],
                'ETag' => ['"fs-etag"'],
                'Content-Type' => ['application/json'],
            ],
            filestoreMakeArtifact($secondHalf),
            strlen($secondHalf),
            strlen($secondHalf),
        ));
    });

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $outcome = $handler->execute($input, $context);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::TargetCooldown)
        ->and(DB::table('prc_document_blobs')->count())->toBe(0)
        ->and(DB::table('prc_document_versions')->count())->toBe(0);
});

test('DesktopDownload::consumeDesktopUploadedTask отклоняет ранее загруженный 141B JSON-блоб без создания DocumentVersion', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();

    $domain = DocumentStorageFixtures::domain(1000000, 'desktop-json-err');
    $artifact = DocumentStorageFixtures::upload(FILESTORE_ERROR_141B, $domain);
    $blob = app(ProcessTransaction::class)->run(function () use ($artifact) {
        app(StorageCapacityRepository::class)->lockDomains([$artifact->reservation->domainId]);

        return app(ArtifactRepository::class)->acquireLocked($artifact);
    });
    $task = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
        workId: $work->value,
        documentId: $f->document->id,
        sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=0123456789ABCDEF0123456789ABCDEF',
        refererUrl: null,
        expectedFilename: 'document.pdf',
        routeProfileKey: 'eis-download',
        maxBytes: 65536,
    );

    DB::table(SchemaTables::table('tasks'))
        ->where('id', $task->id)
        ->update([
            'status' => 'uploaded',
            'artifact_ref' => $blob->id->value,
            'artifact_filename' => 'document.pdf',
            'artifact_mime' => 'application/json',
            'artifact_size_bytes' => $blob->sizeBytes,
            'artifact_sha256' => DB::raw("decode('{$blob->hash->hex}', 'hex')"),
        ]);
    DB::table('prc_browsehub_task_links')
        ->where('task_id', $task->id)
        ->update(['uploaded_blob_id' => $blob->id->value]);

    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldNotReceive('execute');
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);

    $outcome = $handler->execute($input, $context);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob)
        ->and(DB::table('prc_document_versions')->count())->toBe(0)
        ->and(DB::table(SchemaTables::table('tasks'))->where('id', $task->id)->value('error_code'))->toBe('filestore_json_error')
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0);

    // После исчерпания лимита попыток переходит в StageBlocked(PolicyReview) без DocumentVersion.
    $tasksTable = SchemaTables::table('tasks');
    $retryTaskId = (string) DB::table($tasksTable.' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->where('t.status', 'pending')
        ->value('t.id');
    expect($retryTaskId)->not->toBe('')->and($retryTaskId)->not->toBe($task->id);
    DB::table($tasksTable)->where('id', $retryTaskId)->update([
        'status' => 'uploaded',
        'artifact_ref' => $blob->id->value,
        'artifact_filename' => 'document.pdf',
        'artifact_mime' => 'application/json',
        'artifact_size_bytes' => $blob->sizeBytes,
        'artifact_sha256' => DB::raw("decode('{$blob->hash->hex}', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $retryTaskId)->update([
        'is_active' => true,
        'uploaded_blob_id' => $blob->id->value,
    ]);

    app(WorkFinalizer::class)->finish($context->lease(), $outcome);
    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
        Duration::seconds(300), Duration::seconds(420), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
    $ctx2->checkpoint(new DownloadProgress(desktopUploadRetries: 2));

    $blockedOutcome = $handler->execute($input, $ctx2);
    expect($blockedOutcome)->toBeInstanceOf(StageBlocked::class)
        ->and($blockedOutcome->reason)->toBe(BlockedReason::PolicyReview)
        ->and(DB::table('prc_document_versions')->count())->toBe(0);
});

test('AgeltoPayloadValidator и BrowseHub /upload отклоняют 121-141B JSON-ошибку filestore до записи в S3/blob и пропускают валидные файлы', function (): void {
    $validator = app(AgeltoPayloadValidator::class);
    $task = new Task;
    $task->consumer_key = 'agelto:document';
    $task->namespace = 'eis';

    $res141 = $validator->validate($task, FILESTORE_ERROR_141B, 'application/json', false);
    $res121 = $validator->validate($task, FILESTORE_ERROR_121B, 'application/json', false);
    expect($res141->valid)->toBeFalse()
        ->and($res141->errorCode)->toBe('upstream_error_page')
        ->and($res141->verdict)->toBe('filestore_not_published')
        ->and($res121->valid)->toBeFalse()
        ->and($res121->errorCode)->toBe('upstream_error_page')
        ->and($res121->verdict)->toBe('filestore_not_published');

    // Обычные бинарные и крупные JSON-файлы проходят валидацию без ложных срабатываний.
    $largeJson = json_encode(['status' => 'ERROR', 'message' => 'Ошибка доступа. Файл не опубликован', 'padding' => str_repeat('z', 1500)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($validator->validate($task, "%PDF-1.4\nbody\n%%EOF\n", 'application/pdf', false)->valid)->toBeTrue()
        ->and($validator->validate($task, "PK\x03\x04\x14\x00\x06\x00xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', false)->valid)->toBeTrue()
        ->and($validator->validate($task, $largeJson, 'application/json', false)->valid)->toBeTrue();

    // Полный HTTP upload через BrowseHub возвращает 422 и НЕ создаёт blob / объект в S3 / DocumentVersion.
    $f = new DownloadFixtures($this->wire);
    $ws = filestoreProvisionWorkstation($f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $baseDisk = Storage::fake('s3');
    $mockDisk = Mockery::mock($baseDisk)->makePartial();
    $mockDisk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    $mockDisk->shouldReceive('put')->andReturnUsing(static fn (string $path, mixed $contents): bool => $baseDisk->put($path, $contents));
    Storage::set('s3', $mockDisk);
    config()->set('filesystems.disks.s3', ['driver' => 's3', 'http' => ['timeout' => 15]]);

    [$input, $work, $context] = $f->running();
    $bhTask = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
        workId: $work->value,
        documentId: $f->document->id,
        sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=0123456789ABCDEF0123456789ABCDEF',
        refererUrl: null,
        expectedFilename: 'estimate.pdf',
        routeProfileKey: 'eis-download',
        maxBytes: 65536,
    );
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds'),
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $attempt = (string) $claim->json('task.lease_attempt');

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$bhTask->id}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen(FILESTORE_ERROR_141B),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', FILESTORE_ERROR_141B),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
            'HTTP_X_HTTP_CONTENT_TYPE' => 'application/json',
        ],
        content: FILESTORE_ERROR_141B,
    )->assertStatus(422)->assertJsonPath('code', 'upstream_error_page');

    expect(Storage::disk('s3')->allFiles())->toBe([])
        ->and(DB::table('prc_document_blobs')->count())->toBe(0)
        ->and(DB::table('prc_document_versions')->count())->toBe(0);

    // Валидный PDF на ту же задачу принимается (200) и сохраняется в S3.
    $pdf = "%PDF-1.4\nvalid-estimate\n%%EOF\n";
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$bhTask->id}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($pdf),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $pdf),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
            'HTTP_X_HTTP_CONTENT_TYPE' => 'application/pdf',
        ],
        content: $pdf,
    )->assertOk();

    expect(Storage::disk('s3')->allFiles())->toHaveCount(1)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1);
});
