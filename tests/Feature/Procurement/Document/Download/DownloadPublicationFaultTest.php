<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\ProcurementEventType;
use App\Models\Procurement\ProcurementEvent;
use App\Repositories\Procurement\BrowseHub\BrowseHubWorkRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

pest()->group('faults', 'document-processing');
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

test('download first same replaced bytes публикует файл immutable версии и ровно соответствующие события', function (): void {
    $f = new DownloadFixtures($this->wire);
    foreach (['first', 'first', 'second'] as $bytes) {
        $bytes = "%PDF-1.4\n".$bytes;
        $this->wire->respond('/document', $bytes, headers: ['Content-Type' => 'application/pdf']);
        [$input, $work, $ctx] = $f->running(app(DocumentVersionRepository::class)->head($f->document->id));
        app(WorkFinalizer::class)->finish($ctx->lease(), $f->handler()->execute($input, $ctx));
        $version = DB::table('prc_document_versions')->where('document_id', $f->document->id)->orderByDesc('revision_no')->first();
        expect(Storage::disk($version->disk)->get($version->storage_path))->toBe($bytes);
    }
    expect(DB::table('prc_document_versions')->count())->toBe(2)
        ->and(ProcurementEvent::query()->where('procurement_id', $f->document->procurement_id)->where('event_type', ProcurementEventType::DocumentAdded)->count())->toBe(1)
        ->and(ProcurementEvent::query()->where('procurement_id', $f->document->procurement_id)->where('event_type', ProcurementEventType::DocumentReplaced)->count())->toBe(1);
});

test('download storage false write или exception не публикует версию событие и не удаляет previous canonical object', function (bool $throws): void {
    $f = new DownloadFixtures($this->wire);
    $this->wire->respond('/document', "%PDF-1.4\nfirst", headers: ['Content-Type' => 'application/pdf']);
    [$input, $work, $ctx] = $f->running();
    app(WorkFinalizer::class)->finish($ctx->lease(), $f->handler()->execute($input, $ctx));
    $old = DB::table('prc_document_versions')->sole();
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk)->makePartial();
    $failure = $mock->shouldReceive('writeStream');
    if ($throws) {
        $failure->andThrow(UnableToWriteFile::atLocation('staging', 'fixture outage'));
    } else {
        $failure->andReturnFalse();
    }
    Storage::partialMock()->shouldReceive('disk')->with('local')->andReturn($mock);
    $this->wire->respond('/document', "%PDF-1.4\nsecond", headers: ['Content-Type' => 'application/pdf']);
    [$input, $work, $ctx] = $f->running(app(DocumentVersionRepository::class)->head($f->document->id));
    $outcome = $f->handler()->execute($input, $ctx);
    expect($outcome)->toBeInstanceOf(StageDeferred::class);
    app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    expect(DB::table('prc_document_versions')->count())->toBe(1)
        ->and(ProcurementEvent::query()->where('procurement_id', $f->document->procurement_id)->count())->toBe(1)
        ->and($disk->get($old->storage_path))->toBe("%PDF-1.4\nfirst")
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('item_failures'))->toBe(0);
})->with([false, true]);

test('D1: бинарный путь desktop upload → DownloadFinalizer → prepare сохраняет A→A, A→B→A, consumed и защиту от stale head', function (): void {
    $f = new DownloadFixtures($this->wire);
    $tasks = app(AgeltoBrowseHubTasks::class);
    $tasksTable = SchemaTables::table('tasks');
    $artifacts = app(ArtifactRepository::class);
    $versions = app(DocumentVersionRepository::class);
    $domainId = new ProcessUuid(
        (string) DB::table('prc_storage_domains')->where('domain_key', config()->string('documents.download.durable_domain'))->value('id')
    );

    $deliverDesktopBytes = function (string $bytes, ?DocumentHead $overrideHead = null) use ($f, $tasks, $tasksTable, $artifacts, $versions, $domainId): array {
        $head = $overrideHead ?? $versions->head($f->document->id);
        [$input, $work, $ctx] = $f->running($head);
        $verified = DocumentStorageFixtures::upload($bytes, $domainId);
        $blob = DB::transaction(static function () use ($artifacts, $verified): BlobReference {
            $ref = $artifacts->acquireLocked($verified);
            $artifacts->referenceLocked($ref);

            return $ref;
        });
        $task = $tasks->enqueueDocumentForWork(
            workId: $work->value,
            documentId: $f->document->id,
            sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=D1-'.md5($bytes),
            refererUrl: 'https://zakupki.gov.ru/',
            expectedFilename: 'estimate.pdf',
            routeProfileKey: 'eis.audit',
            maxBytes: 65536,
        );
        DB::table($tasksTable)->where('id', $task->id)->update([
            'status' => 'uploaded',
            'artifact_ref' => $blob->id->value,
            'artifact_filename' => 'estimate.pdf',
            'artifact_mime' => 'application/pdf',
            'artifact_size_bytes' => $blob->sizeBytes,
            'artifact_sha256' => DB::raw("decode('".$blob->hash->hex."', 'hex')"),
        ]);
        DB::table('prc_browsehub_task_links')->where('task_id', $task->id)->update([
            'uploaded_blob_id' => $blob->id->value,
        ]);
        $lease = $ctx->lease();
        $artifact = new VerifiedArtifact(
            reservation: new StorageReservationRequest(
                id: $blob->id,
                domainId: $blob->domainId,
                ownerToken: $lease->token,
                generation: $lease->generation,
                byteUpperBound: max(1, $blob->sizeBytes),
                phase: StoragePhase::Download,
                disk: $blob->disk,
                workId: $lease->workId->value,
                attemptId: $lease->attemptId,
            ),
            hash: $blob->hash,
            sizeBytes: $blob->sizeBytes,
        );
        $result = new DownloadResult(
            head: $head,
            artifact: $artifact,
            metadata: new SourceDocumentMetadata('estimate.pdf', 'application/pdf'),
            preCataloguedBlob: $blob,
        );
        app(WorkFinalizer::class)->finish($lease, new StageSucceeded($result));

        return [
            'task_id' => $task->id,
            'version_id' => (int) DB::table('prc_documents')->where('id', $f->document->id)->value('current_version_id'),
            'head_generation' => (int) DB::table('prc_documents')->where('id', $f->document->id)->value('head_generation'),
            'blob_id' => $blob->id->value,
        ];
    };

    $bytesA = "%PDF-1.4\nversion-A";
    $bytesB = "%PDF-1.4\nversion-B";

    // A: первичная загрузка через desktop -> версия 1, задача consumed, ровно 1 prepare work.
    $r1 = $deliverDesktopBytes($bytesA);
    expect(DB::table($tasksTable)->where('id', $r1['task_id'])->value('status'))->toBe('consumed')
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->count())->toBe(1)
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->count())->toBe(1);

    // A -> A: та же версия, без дублирования версий и prepare-работ.
    $r2 = $deliverDesktopBytes($bytesA);
    expect($r2['version_id'])->toBe($r1['version_id'])
        ->and(DB::table($tasksTable)->where('id', $r2['task_id'])->value('status'))->toBe('consumed')
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->count())->toBe(1)
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->count())->toBe(1);

    // A -> B -> A: 3 последовательных наблюдения (revision 1, 2, 3) при 2 различных blob.
    $r3 = $deliverDesktopBytes($bytesB);
    $r4 = $deliverDesktopBytes($bytesA);
    expect($r3['version_id'])->not->toBe($r1['version_id'])
        ->and($r4['version_id'])->not->toBe($r3['version_id'])
        ->and($r4['head_generation'])->toBeGreaterThan($r3['head_generation'])
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->count())->toBe(3)
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->distinct('blob_id')->count('blob_id'))->toBe(2);

    // Смена head_generation во время активной desktop-загрузки: работа не перезаписывает актуальную версию $r4.
    $staleHead = $versions->head($f->document->id);
    [$staleInput, $staleWork, $staleCtx] = $f->running($staleHead);
    DB::table('prc_documents')->where('id', $f->document->id)->increment('head_generation');
    $staleVerified = DocumentStorageFixtures::upload("%PDF-1.4\nstale-bytes", $domainId);
    $staleBlob = DB::transaction(static function () use ($artifacts, $staleVerified): BlobReference {
        $ref = $artifacts->acquireLocked($staleVerified);
        $artifacts->referenceLocked($ref);

        return $ref;
    });
    $staleTask = $tasks->enqueueDocumentForWork(
        workId: $staleWork->value,
        documentId: $f->document->id,
        sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=D1-stale',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'stale.pdf',
        routeProfileKey: 'eis.audit',
        maxBytes: 65536,
    );
    DB::table($tasksTable)->where('id', $staleTask->id)->update([
        'status' => 'uploaded',
        'artifact_ref' => $staleBlob->id->value,
        'artifact_filename' => 'stale.pdf',
        'artifact_mime' => 'application/pdf',
        'artifact_size_bytes' => $staleBlob->sizeBytes,
        'artifact_sha256' => DB::raw("decode('".$staleBlob->hash->hex."', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $staleTask->id)->update([
        'uploaded_blob_id' => $staleBlob->id->value,
    ]);
    $staleLease = $staleCtx->lease();
    $staleArtifact = new VerifiedArtifact(
        reservation: new StorageReservationRequest(
            id: $staleBlob->id,
            domainId: $staleBlob->domainId,
            ownerToken: $staleLease->token,
            generation: $staleLease->generation,
            byteUpperBound: max(1, $staleBlob->sizeBytes),
            phase: StoragePhase::Download,
            disk: $staleBlob->disk,
            workId: $staleLease->workId->value,
            attemptId: $staleLease->attemptId,
        ),
        hash: $staleBlob->hash,
        sizeBytes: $staleBlob->sizeBytes,
    );
    $staleResult = new DownloadResult(
        head: $staleHead,
        artifact: $staleArtifact,
        metadata: new SourceDocumentMetadata('stale.pdf', 'application/pdf'),
        preCataloguedBlob: $staleBlob,
    );
    app(WorkFinalizer::class)->finish($staleLease, new StageSucceeded($staleResult));
    expect((int) DB::table('prc_documents')->where('id', $f->document->id)->value('current_version_id'))->toBe($r4['version_id']);
});

test('ответ BrowseHub до отсрочки пробуждает только текущую ссылку в ожидании результата', function (bool $active, DeferralReason $reason, bool $due): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $task = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
        $work->value, $input->documentId, 'https://fixture.test/doc.pdf', null, 'doc.pdf', 'eis-download', 65536,
    );
    $verified = DocumentStorageFixtures::upload("%PDF-1.4\nearly", DocumentStorageFixtures::domain());
    $blob = DB::transaction(static fn () => app(ArtifactRepository::class)->acquireLocked($verified));
    DB::table(SchemaTables::table('tasks'))->where('id', $task->id)->update([
        'status' => 'uploaded',
        'artifact_ref' => $blob->id->value,
        'artifact_filename' => 'doc.pdf',
        'artifact_mime' => 'application/pdf',
        'artifact_size_bytes' => $blob->sizeBytes,
        'artifact_sha256' => DB::raw("decode('".$blob->hash->hex."', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $task->id)->update([
        'uploaded_blob_id' => $blob->id->value,
        'is_active' => $active,
    ]);
    app(WorkFinalizer::class)->finish($context->lease(), new StageDeferred($reason, new RetryAt(new DateTimeImmutable('+5 minutes'))));
    $row = DB::table('prc_process_work')->where('id', $work->value->value);
    expect($row->value('reason_code'))->toBe($reason->value)
        ->and($row->whereRaw('due_at <= clock_timestamp()')->exists())->toBe($due)
        ->and(BrowseHubWorkRepository::uploadedDownloads(4))->toEqual($due ? [$work] : []);
})->with([
    [true, DeferralReason::WaitingRemoteJob, true],
    [false, DeferralReason::WaitingRemoteJob, false],
    [true, DeferralReason::RateLimit, false],
]);
