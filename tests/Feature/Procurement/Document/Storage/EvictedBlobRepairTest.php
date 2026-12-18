<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Models\User;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBlobArtifactStorage;
use App\Services\Procurement\BrowseHub\AgeltoProcessCoreTaskObserver;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use BrowseHub\Infrastructure\Eloquent\Task;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use Tests\Support\ProcessCore\DocumentStorageFixtures as Fx;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-processing', 'document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
});

function simulateConfirmedEviction(BlobReference $blob): void
{
    DB::table('prc_document_blobs')->where('id', $blob->id->value)->update([
        'deletion_generation' => 3,
        'deletion_marked_at' => now()->subMinute(),
        'evicted_at' => now(),
    ]);
    DB::table('prc_storage_domains')->where('id', $blob->domainId->value)->decrement('accounted_durable_bytes', $blob->sizeBytes);
}

function expectRestoredBlob(BlobReference $blob): void
{
    $row = DB::table('prc_document_blobs')->where('id', $blob->id->value)->sole();
    $reservation = DB::table('prc_storage_reservations')->where('id', $blob->id->value)->sole();
    expect($row->deletion_marked_at)->toBeNull()
        ->and($row->evicted_at)->toBeNull()
        ->and($row->object_key)->toBe($blob->objectKey)
        ->and($reservation->status)->toBe('transferred')
        ->and($reservation->repair_deletion_generation)->toBeNull()
        ->and(DB::table('prc_storage_domains')->where('id', $blob->domainId->value)->value('accounted_durable_bytes'))->toBe($blob->sizeBytes)
        ->and(hash('sha256', Storage::disk($blob->disk)->get($blob->objectKey)))->toBe($blob->hash->hex);
}

test('повторная запись восстанавливает прежний объект и учитывает объём один раз', function (string $mode): void {
    $domain = Fx::domain();
    $bytes = '%PDF-same';
    $revision = Fx::observe(new DocumentHead(Fx::document()->id, 1, null), Fx::upload($bytes, $domain));
    $blob = $revision->blob;
    simulateConfirmedEviction($blob);
    if ($mode === 'absent') {
        Storage::disk($blob->disk)->delete($blob->objectKey);
    } elseif ($mode === 'partial') {
        Storage::disk($blob->disk)->put($blob->objectKey, '%PDF-diff');
    } elseif ($mode === 'import') {
        DB::table('prc_storage_reservations')->where('id', $blob->id->value)->delete();
    }
    $duplicate = Fx::upload($bytes, $domain);
    app(BlobStore::class)->verifyExisting($duplicate);
    app(BlobStore::class)->verifyExisting($duplicate);
    expectRestoredBlob($blob);
    expect(Fx::observe($revision->head, $duplicate)->id)->toBe($revision->id)
        ->and(DB::table('prc_document_versions')->count())->toBe(1);
})->with(['absent', 'partial', 'already_written', 'import']);

test('пометка без подтверждения удаления не допускает ремонт даже совпадающих байтов', function (): void {
    $domain = Fx::domain();
    $blob = Fx::observe(new DocumentHead(Fx::document()->id, 1, null), Fx::upload('same', $domain))->blob;
    DB::table('prc_document_blobs')->where('id', $blob->id->value)->update(['deletion_marked_at' => now()]);
    $duplicate = Fx::upload('same', $domain);
    expect(fn () => app(BlobStore::class)->verifyExisting($duplicate))->toThrow(ArtifactUnavailable::class)
        ->and(fn () => app(ArtifactRepairRepository::class)->beginLocalRepair($blob, takeoverStopped: false))->toThrow(ArtifactUnavailable::class)
        ->and(DB::table('prc_document_blobs')->soleValue('deletion_marked_at'))->not->toBeNull();
});

test('устаревший владелец и новое поколение удаления не снимают пометку', function (): void {
    $domain = Fx::domain();
    $blob = Fx::observe(new DocumentHead(Fx::document()->id, 1, null), Fx::upload('same', $domain))->blob;
    simulateConfirmedEviction($blob);
    $repairs = app(ArtifactRepairRepository::class);
    $claim = $repairs->beginLocalRepair($blob, false);
    expect($claim)->toBeString()
        ->and($repairs->finishRemoteRepair($blob, $claim))->toBeFalse()
        ->and(fn () => $repairs->finishVerifiedRepair($blob, 'stale'))->toThrow(ArtifactUnavailable::class);
    DB::table('prc_document_blobs')->where('id', $blob->id->value)->increment('deletion_generation');
    expect(fn () => $repairs->finishVerifiedRepair($blob, $claim))->toThrow(ArtifactUnavailable::class)
        ->and(DB::table('prc_document_blobs')->soleValue('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_storage_domains')->where('id', $domain->value)->value('accounted_durable_bytes'))->toBe(0);
});

test('оборванный удалённый ремонт не открывает битые байты и допускает повтор после остановки', function (bool $partial): void {
    $name = 'eviction-s3';
    $disk = Mockery::mock(Storage::fake($name))->makePartial();
    $disk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    Storage::set($name, $disk);
    config()->set("filesystems.disks.{$name}", ['driver' => 's3', 'http' => ['timeout' => 15]]);
    $capacity = app(StorageCapacityRepository::class);
    $repairs = app(ArtifactRepairRepository::class);
    $store = app(BlobStore::class);
    $bytes = '%PDF-example';
    $stage = static function () use ($capacity, $disk, $name, $bytes): VerifiedArtifact {
        $reservation = $capacity->reserveStoredUpload($name, strlen($bytes));
        $capacity->beginWrite($reservation);
        $disk->put($reservation->objectKey(), $bytes);
        $capacity->finishStoppedWrite($reservation);

        return new VerifiedArtifact($reservation, ContentHash::of($bytes), strlen($bytes));
    };
    $original = $stage();
    $blob = app(ProcessTransaction::class)->run(function () use ($capacity, $original): BlobReference {
        $capacity->lockDomains([$original->reservation->domainId]);

        return app(ArtifactRepository::class)->acquireLocked($original);
    });
    simulateConfirmedEviction($blob);
    $source = $stage();
    $repairs->beginRemoteRepair($blob, $source->reservation, storedUpload: true);
    if ($partial) {
        $disk->put($blob->objectKey, 'bad');
    }
    expect($store->recoverStoppedRepair($blob))->toBeFalse();
    DB::table('prc_storage_reservations')->where('id', $blob->id->value)->update(['repair_claimed_at' => now()->subHour()]);
    expect($store->recoverStoppedRepair($blob))->toBe(! $partial);
    if ($partial) {
        expect(DB::table('prc_document_blobs')->soleValue('evicted_at'))->not->toBeNull()
            ->and(DB::table('prc_storage_reservations')->where('id', $blob->id->value)->value('status'))->toBe('writing');
        $store->verifyExisting($source, storedUpload: true);
    }
    expectRestoredBlob($blob);
})->with([false, true]);

test('BrowseHub восстанавливает HTTP-оригинал без второй постоянной копии в домене импорта', function (): void {
    ExecutionFixtures::authority([StageCode::Download, StageCode::Prepare]);
    config()->set('documents.disk', 'local');
    $domain = Fx::domain();
    $bytes = "%PDF-1.4\nfixture\n%%EOF";
    $id = Fx::document()->id;
    $blob = Fx::observe(new DocumentHead($id, 1, null), Fx::upload($bytes, $domain))->blob;
    DB::table('prc_documents')->where('id', $id)->update([
        'source_url' => null,
        'source_document_key' => 'fixture:reference',
        'source_key_version' => 1,
        'access_descriptor' => json_encode(['url' => 'https://fixture.example.test/file.pdf', 'expires_at' => null], JSON_THROW_ON_ERROR),
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'acquisition_cycle_seq' => 1,
    ]);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
        ProcessUuid::random(), ContentHash::of('document-acquisition:'.$id.':1'),
        StageCode::Download, new SubjectKey(SubjectKind::Document, $id),
        ContentHash::of('semantic'), ContentHash::of('access'), 1, 1, IntentState::Terminal,
    ));
    simulateConfirmedEviction($blob);
    Storage::disk($blob->disk)->delete($blob->objectKey);
    $manual = app(ManualDocumentAnalysis::class);
    $context = new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []);
    $manual->request($id, ProcessUuid::random(), $context, User::factory()->create()->id);
    $manual->reconcile();
    expect(app(DocumentWorkRepository::class)->activate($id))->toBe(1);

    $task = (new Task)->forceFill([
        'id' => ProcessUuid::random()->value,
        'consumer_key' => 'agelto:document',
        'consumer_ref' => DB::table('prc_process_work')->where('stage', 'download')->soleValue('id'),
        'max_bytes' => 1024,
        'allow_html' => false,
        'challenge_profile_key' => null,
        'namespace' => null,
    ]);
    $storage = app(AgeltoBlobArtifactStorage::class);
    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, $bytes);
        rewind($stream);
        $staged = $storage->stageStream($task, $stream, strlen($bytes), hash('sha256', $bytes), 'doc.pdf', 'application/pdf');
    } finally {
        fclose($stream);
    }
    expect($staged->metadata['restore_domain_id'])->toBe($domain->value);
    $stored = app(ProcessTransaction::class)->run(function () use ($task, $storage, $staged) {
        app(AgeltoProcessCoreTaskObserver::class)->lockBeforeTask($task, $staged);

        return $storage->commitLocked($task, $staged);
    });
    $storage->cleanupStaged($staged);
    $import = $staged->attachment->reservation->domainId->value;
    expect($stored->artifactRef)->toBe($blob->id->value)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1)
        ->and($import)->not->toBe($domain->value)
        ->and(DB::table('prc_storage_domains')->where('id', $import)->value('accounted_durable_bytes'))->toBe(0);
    expectRestoredBlob($blob);
});
