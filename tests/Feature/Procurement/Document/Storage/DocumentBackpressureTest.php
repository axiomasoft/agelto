<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\Admission\DocumentHolds;
use App\Repositories\Procurement\Document\Admission\ResumeBudget;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.backpressure.max_downloaded' => 1, 'documents.backpressure.max_prepared' => 1,
        'documents.backpressure.download_bytes' => 0, 'documents.backpressure.prepare_bytes' => 0]);
});

test('готовые документы останавливают обе выдачи, скачанные оставляют prepare доступным', function (): void {
    ExecutionFixtures::authority([StageCode::Download, StageCode::Prepare]);
    $document = Document::factory()->create();
    $version = DocumentStorageFixtures::observe(new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('document', DocumentStorageFixtures::domain()));
    $work = DB::transaction(function () use ($document, $version) {
        app(DocumentWorkRepository::class)->prepareLocked($version->id, $version->head->generation, $document->platform_id, LedgerFixtures::hash('prepare'));

        return LedgerFixtures::storeWork(LedgerFixtures::downloadInput(Document::factory()->create()->id, LedgerFixtures::uuid()));
    });
    $feeder = app(WorkFeeder::class);
    $pressure = app(DocumentBackpressure::class);
    expect($feeder->admitTargeted('download', [$work]))->toBe(0)
        ->and($feeder->tick('download'))->toBe(0)
        ->and($pressure->paused('prepare'))->toBeFalse();
    $head = DB::table('prc_documents')->where('id', $document->id);
    $head->update(['status' => 'prepared']);
    expect($pressure->paused('download'))->toBeTrue()
        ->and($pressure->paused('analysis'))->toBeFalse()
        ->and($pressure->paused('publication'))->toBeFalse()
        ->and($feeder->tick('prepare'))->toBe(0)
        ->and($feeder->admitTargeted('download', [$work]))->toBe(0)
        ->and(ExecutionFixtures::work($work)->state)->toBe('ready');
    $head->update(['status' => 'downloaded']);
    expect($feeder->tick('prepare'))->toBe(1);
    $head->update(['status' => 'unprocessable']);
    expect($feeder->admitTargeted('download', [$work]))->toBe(1);
});

test('порог суммирует занятые байты и активные резервы импорта, освобождение снимает паузу', function (): void {
    $domain = DocumentStorageFixtures::domain();
    $import = DocumentStorageFixtures::domain(prefix: 'documents.import');
    config(['documents.download.durable_domain' => 'blob:'.$domain->value,
        'documents.backpressure.max_downloaded' => 0,
        'documents.backpressure.download_bytes' => 10, 'documents.backpressure.prepare_bytes' => 12]);
    DocumentStorageFixtures::observe(new DocumentHead(Document::factory()->create()->id, 1, null),
        DocumentStorageFixtures::upload('12345678', $domain));
    $pressure = app(DocumentBackpressure::class);
    expect($pressure->paused('download'))->toBeFalse();
    $first = DocumentStorageFixtures::reservation($import, 2);
    expect($pressure->paused('download'))->toBeTrue()->and($pressure->paused('prepare'))->toBeFalse();
    $second = DocumentStorageFixtures::reservation($domain, 2);
    expect($pressure->paused('prepare'))->toBeTrue();
    foreach ([$first, $second] as $request) {
        DB::table('prc_storage_reservations')->where('id', $request->id->value)
            ->update(['status' => 'cleaned', 'cleanup_verified_at' => now()]);
    }
    expect($pressure->paused('download'))->toBeFalse()->and($pressure->paused('prepare'))->toBeFalse();
});

test('теневой расчёт учитывает работу по run и не меняет прежний допуск', function (): void {
    $document = Document::factory()->create();
    $version = DocumentVersion::factory()->create(['document_id' => $document->id]);
    $head = DB::table('prc_documents')->where('id', $document->id);
    $head->update(['status' => 'prepared']);
    $representation = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
    $run = AiFixtures::pinScreening($representation->id);
    $screening = DB::transaction(fn () => LedgerFixtures::storeWork(new ScreeningInput($version->id, $run->representationHash, $run->recipe->hash)));
    DB::table('prc_process_work')->where('id', $screening->value->value)->update(['state' => 'blocked', 'reason_code' => 'document_quality']);
    $pressure = new DocumentBackpressure;
    expect($pressure->paused('download'))->toBeTrue()
        ->and($pressure->snapshot(shadow: true)->operator)->toBe(1);
    $extraction = DB::transaction(fn () => LedgerFixtures::storeWork(new DocumentExtractionInput($run->id, $run->recipe->hash)));
    expect($pressure->snapshot(shadow: true)->prepared)->toBe(1);
    $work = DB::table('prc_process_work')->where('id', $extraction->value->value);
    $work->update(['state' => 'blocked', 'reason_code' => 'invalid_recipe_configuration']);
    $shadow = $pressure->snapshot(shadow: true);
    expect($shadow->legacyPrepared)->toBe(1)->and($shadow->unknownCodes)->toBe(0)
        ->and($shadow->prepared)->toBe(0)->and($shadow->operator)->toBe(0)
        ->and($shadow->awaitingResume)->toBe(1)->and($pressure->paused('prepare'))->toBeTrue()
        ->and(DocumentHolds::evidence($version->id))->toHaveCount(2);
    $work->update(['reason_code' => 'unregistered_reason']);
    $unknown = $pressure->snapshot(shadow: true);
    expect($unknown->prepared)->toBe(1)->and($unknown->unknownCodes)->toBe(1);
    $head->increment('head_generation');
    $work->update(['reason_code' => 'document_quality']);
    expect($pressure->snapshot(shadow: true)->prepared)->toBe(1);
    $head->update(['removed_at' => now()]);
    expect($pressure->snapshot(shadow: true)->prepared)->toBe(0);
});

test('новый режим учитывает временный домен и отклоняет запись сверх общего остатка', function (): void {
    $durable = DocumentStorageFixtures::domain();
    $tmp = DocumentStorageFixtures::domain();
    config([
        'documents.download.durable_domain' => 'blob:'.$durable->value, 'documents.prepare.durable_domain' => 'blob:'.$durable->value,
        'documents.download.temporary_domain' => 'blob:'.$tmp->value, 'documents.prepare.temporary_domain' => 'blob:'.$tmp->value,
        'documents.prepare.raster_batch_bytes' => 1, 'documents.backpressure.guard_disk' => true, 'documents.backpressure.download_bytes' => 10, 'documents.backpressure.prepare_bytes' => 12,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.backpressure.min_free_bytes' => 1, 'documents.backpressure.min_free_inodes' => 1,
        'documents.backpressure.min_free_percent' => 1, 'documents.backpressure.resume_bytes' => 1,
        'documents.backpressure.resume_inodes' => 1, 'documents.backpressure.reservation_inodes' => 1,
    ]);
    $pressure = new DocumentBackpressure;
    DocumentStorageFixtures::reservation($tmp, 7);
    expect($pressure->diskReady())->toBeTrue()
        ->and($pressure->snapshot()->bytes)->toBe(7)
        ->and(fn () => DocumentStorageFixtures::reservation($durable, 4))->toThrow(RuntimeException::class, 'Fixture capacity exhausted.');
    DocumentStorageFixtures::reservation($durable, 3);
    expect($pressure->paused('download'))->toBeTrue()->and($pressure->paused('prepare'))->toBeFalse();
    $capacity = app(StorageCapacityRepository::class);
    expect($pressure->collectionStop())->toBe('storage_limit')
        ->and(fn () => $capacity->reserveStoredUpload('local', 1))->toThrow(ArtifactUnavailable::class)
        ->and($capacity->reserveStoredUpload('local', 2, prepareOutput: true)->byteUpperBound)->toBe(2)
        ->and(fn () => $capacity->reserveStoredUpload('local', 1, prepareOutput: true))->toThrow(ArtifactUnavailable::class);
    config(['documents.prepare.temporary_domain' => 'missing']);
    expect($pressure->diskReady())->toBeFalse()
        ->and($pressure->snapshot()->reason('prepare'))->toBe('capacity_unknown')
        ->and($pressure->paused('publication'))->toBeFalse();
    config(['documents.download.disk' => 'offline', 'documents.prepare.disk' => 'offline']);
    expect($pressure->collectionDiskReady())->toBeTrue();
    config(['documents.backpressure.min_free_inodes' => PHP_INT_MAX]);
    expect($pressure->collectionDiskReady())->toBeFalse();
    config(['documents.backpressure.min_free_inodes' => 1, 'acquisition.raw_html_disk' => 'unmapped']);
    expect($pressure->collectionDiskReady())->toBeFalse();
});

test('общий том останавливает оба пути выдачи acquisition и автоматически открывает их после разгрузки', function (): void {
    ExecutionFixtures::authority([StageCode::Listing, StageCode::Detail]);
    $listing = ExecutionFixtures::listingWork();
    $detail = DB::transaction(fn () => ExecutionFixtures::detailWork());
    $feeder = app(WorkFeeder::class);
    $pressure = app(DocumentBackpressure::class);
    config([
        'documents.backpressure.guard_disk' => true, 'documents.backpressure.download_bytes' => 10,
        'documents.backpressure.prepare_bytes' => 12, 'documents.prepare.raster_batch_bytes' => 1,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.backpressure.min_free_bytes' => PHP_INT_MAX, 'documents.backpressure.min_free_inodes' => 1,
        'documents.backpressure.min_free_percent' => 1, 'documents.backpressure.resume_bytes' => 1,
        'documents.backpressure.resume_inodes' => 1, 'documents.backpressure.reservation_inodes' => 1,
    ]);
    expect($pressure->collectionStop())->toBe('capacity_unknown');
    AiFixtures::storageDomains();
    expect($pressure->collectionStop())->toBe('bytes')
        ->and($feeder->tick('acquisition'))->toBe(0)
        ->and($feeder->admitTargeted('acquisition', [$listing, $detail]))->toBe(0)
        ->and($pressure->paused('analysis'))->toBeFalse()
        ->and($pressure->paused('publication'))->toBeFalse();
    config(['documents.backpressure.min_free_bytes' => 1, 'documents.backpressure.min_free_inodes' => PHP_INT_MAX]);
    expect($pressure->collectionStop())->toBe('inodes')
        ->and($feeder->tick('acquisition'))->toBe(0)
        ->and(ExecutionFixtures::work($listing)->state)->toBe('ready')
        ->and(ExecutionFixtures::work($detail)->state)->toBe('ready');
    config(['documents.backpressure.min_free_inodes' => 1]);
    expect($pressure->collectionStop())->toBeNull()
        ->and($feeder->admitTargeted('acquisition', [$listing]))->toBe(1)
        ->and($feeder->tick('acquisition'))->toBe(1);
});

test('параллельные писатели разных доменов не занимают один и тот же остаток', function (): void {
    $durable = DocumentStorageFixtures::domain()->value;
    $temporary = DocumentStorageFixtures::domain()->value;
    $settings = [
        'documents.download.durable_domain' => 'blob:'.$durable, 'documents.prepare.durable_domain' => 'blob:'.$durable,
        'documents.download.temporary_domain' => 'blob:'.$temporary, 'documents.prepare.temporary_domain' => 'blob:'.$temporary,
        'documents.backpressure.guard_disk' => true, 'documents.backpressure.download_bytes' => 10,
        'documents.backpressure.prepare_bytes' => 12, 'documents.prepare.raster_batch_bytes' => 1,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.backpressure.min_free_bytes' => 1, 'documents.backpressure.min_free_inodes' => 1,
        'documents.backpressure.min_free_percent' => 1, 'documents.backpressure.resume_bytes' => 1,
        'documents.backpressure.resume_inodes' => 1, 'documents.backpressure.reservation_inodes' => 1,
    ];
    config($settings);
    $worker = 'config('.var_export($settings, true).');'.<<<'BODY'
        try {
            \Tests\Support\ProcessCore\DocumentStorageFixtures::reservation(
                new \App\Dto\Procurement\Process\Primitives\ProcessUuid('DOMAIN_ID'), 6, 'DISK_NAME');
            return ['reserved' => true];
        } catch (\RuntimeException $failure) {
            if ($failure->getMessage() !== 'Fixture capacity exhausted.') {
                throw $failure;
            }

            return ['reserved' => false];
        }
        BODY;
    $results = ConcurrentTransactions::concurrently([
        'local' => strtr($worker, ['DOMAIN_ID' => $temporary, 'DISK_NAME' => 'local']),
        's3' => strtr($worker, ['DOMAIN_ID' => $durable, 'DISK_NAME' => 's3']),
    ]);
    expect(array_column($results, 'reserved'))->toEqualCanonicalizing([true, false])
        ->and(app(DocumentBackpressure::class)->snapshot()->bytes)->toBe(6);
});

test('запас для одного максимального архива включает вложения, spool и итоговый артефакт', function (): void {
    config(['documents.prepare.raster_batch_bytes' => 1073741824, 'documents.download.max_bytes' => 268435456,
        'ai.prepare.archive.max_total_mb' => 500]);
    expect(ResumeBudget::largestArchiveBytes())->toBe((1024 + 1024 + 600 + 500 + 16) * 1048576 + 1024);
});
