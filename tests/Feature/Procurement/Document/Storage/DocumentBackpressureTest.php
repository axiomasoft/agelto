<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use Illuminate\Support\Facades\DB;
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
