<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource;
use App\Models\Procurement\Estimate\Total;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrPublisher;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\BlobRetentionFixture;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local', 'intel.ir.enabled' => true,
        'documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
});

test('проверенная смета освобождает оба объекта сразу после сверки всех якорей', function (): void {
    $text = "[page:1]\n№ | Наименование | Ед. изм. | Количество | Цена | Сумма\n1 | Стена | м | 2 | 15,00 | 30,00\nИтого | | | | | 30,00";
    $then = now()->subMinute();
    $f = new BlobRetentionFixture('published', $text, $then, reversible: true);
    $sha = hash('sha256', $f->original);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, hash('sha256', $text), $ir))->toBeTrue();
    $estimate = Estimate::factory()->create([
        'analysis_id' => null, 'analysis_run_id' => $f->run->id->value,
        'document_version_id' => $f->version->id, 'procurement_id' => $f->document->procurement_id,
        'platform_id' => $f->document->platform_id, 'created_at' => $then,
        'total_amount' => '30.00', 'validation_status' => 'valid', 'rows_expected' => 1, 'rows_extracted' => 1,
        'verified_at' => now()->addHour(), 'verified_by' => User::factory()->create()->id,
    ]);
    DB::table('prc_analysis_runs')->where('id', $f->run->id->value)->update([
        'publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('ab', 32), 'hex')"),
    ]);
    DB::transaction(fn () => app(AnalysisPromotionRepository::class)->activateLocked(
        $f->run, new ContentHash(str_repeat('ab', 32)), LedgerFixtures::uuid(), null, 1, null, 'auto_initial_publish',
    ));
    $work = DB::transaction(fn () => LedgerFixtures::storeWork(new PublicationInput($f->run->id, $f->run->recipe->hash, 1)));
    DB::table('prc_process_work')->where('id', $work->value->value)->update(['state' => 'succeeded', 'updated_at' => $then]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    DB::table('prc_estimates')->where('id', $estimate->id)->update(['verified_at' => now()->subSecond()]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $item = Item::factory()->create(['estimate_id' => $estimate->id, 'row_index' => 1, 'name' => 'Стена',
        'quantity' => '2', 'unit' => 'м', 'unit_price_curr' => '15.00', 'total_price_curr' => '30.00', 'source_position_number' => '1']);
    $total = Total::factory()->create(['estimate_id' => $estimate->id, 'position' => 1, 'amount' => '30.00']);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    DB::table('prc_estimate_items')->where('id', $item->id)->update([
        'analysis_provenance' => json_encode(['source_anchor' => 'page:0:line:1'], JSON_THROW_ON_ERROR), 'analysis_provenance_schema_version' => 1,
    ]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    DB::transaction(fn () => EstimatePublicationReceipt::recordLocked($f->run->id->value));
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    foreach ([
        fn () => DB::table('prc_estimate_items')->where('id', $item->id)->update(['quantity' => '3']),
        fn () => DB::table('prc_estimate_totals')->where('id', $total->id)->delete(),
        fn () => Resource::factory()->create(['item_id' => $item->id]),
        fn () => DB::table('prc_ai_analyses')->where('step', 'extraction')->update(['superseded_at' => now()]),
    ] as $breakEvidence) {
        DB::beginTransaction();
        try {
            $breakEvidence();
            $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
        } finally {
            DB::rollBack();
        }
    }
    DB::table('prc_estimates')->where('id', $estimate->id)->update(['verified_at' => now()->addHour()]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    DB::table('prc_estimates')->where('id', $estimate->id)->update(['verified_at' => now()->subSecond()]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    config(['documents.retention.representations_enabled' => true]);
    $cleanup = app(CleanupPipeline::class);
    $handler = 'documents.non_estimates';
    expect($cleanup->run(only: [$handler])[$handler]->eligible)->toBe(1);
    $states = DB::table('prc_analysis_run_states')->where('analysis_run_id', $f->run->id->value)
        ->where('namespace', 'estimate_publication_v1');
    $states->update(['expires_at' => now()->addDay()]);
    expect($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(0);
    $states->update(['expires_at' => null]);
    DB::table('prc_estimates')->where('id', $estimate->id)->update(['verified_at' => null]);
    expect($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(0);
    DB::table('prc_estimates')->where('id', $estimate->id)->update(['verified_at' => now()->subSecond()]);
    expect($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(1);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    expect($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(0);
    $rep = DB::table('prc_document_representations')->where('id', $f->run->representationId)->sole();
    Storage::disk($rep->disk)->assertMissing($rep->storage_path);
    Storage::shouldReceive('disk')->never();
    expect(app(AnalysisRepresentation::class)->text($f->run))->toBe($text);
    $restored = app(DocumentIrProof::class)->verifiedEnvelope($f->version->id, $sha, $sha);
    $parser = new FlowEstimateParser;
    $parsed = $parser->parse($restored);
    expect($parsed)->toBe($parser->parse($ir))
        ->and($parsed['issues'])->toBe(0)
        ->and($parsed['items'])->toHaveCount(1)
        ->and($parsed['items'][0])->toMatchArray(['name' => 'Стена', 'quantity' => '2', 'total_price_curr' => '30.00'])
        ->and($parsed['items'][0]['raw']['unit_price_curr'])->toBe('15,00')
        ->and($parsed['items'][0]['cells']['quantity'])->toBe([[0, 1, 3]]);
    $this->assertDatabaseHas('prc_estimates', ['id' => $estimate->id]);
});

test('точный текст без доказательства сохранности оригинала не даёт разрешения на GC', function (): void {
    $text = "[page:1]\nПротокол приёмки";
    $f = new BlobRetentionFixture('ignore', $text);
    $source = hash('sha256', $f->original);
    $prepared = hash('sha256', $text);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect($source)->not->toBe($prepared)
        ->and($ir->meta['gaps'])->toBe([])
        ->and(app(DocumentIrProof::class)->publish($f->version->id, $source, $prepared, $ir))->toBeTrue()
        ->and(app(DocumentBackpressure::class)->snapshot(report: true)->quarantineBytes)->toBe(strlen($f->original));
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
});

test('отзыв после отбора блокирует удаление по сохранённой квитанции', function (): void {
    $text = "[page:1]\nПротокол";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true);
    $sha = hash('sha256', $text);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $receipt = DB::table('prc_document_version_runtime_states')->where('document_version_id', $f->version->id)
        ->where('namespace', DocumentIrProof::KEY);
    expect($receipt->sole()->expires_at)->toBeNull();
    $receipt->update(['expires_at' => now()->addDay()]);
    expect(app(DocumentIrProof::class)->recover($f->version->id, $sha, $sha))->toBeNull();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
    $receipt->update(['expires_at' => null]);
    app(DocumentIrStore::class)->redact($sha);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
});

test('точно обратимый оригинал восстанавливается по ручной заявке без обращения к площадке', function (): void {
    PermitFixtures::clean();
    $wire = new WireFixture;
    try {
        $network = new DownloadFixtures($wire);
        $text = "[page:1]\nПротокол приёмки";
        $f = new BlobRetentionFixture('ignore', $text, reversible: true);
        $sha = hash('sha256', $text);
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
        expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
        $blob = $f->version->blob;
        Storage::disk($blob->disk)->assertMissing($blob->objectKey);
        $id = $f->document->id;
        $manual = app(ManualDocumentAnalysis::class);
        $manual->request($id, LedgerFixtures::uuid(), $f->run->recipe->llm, User::factory()->create()->id);
        $manual->reconcile();
        expect(app(DocumentWorkRepository::class)->activate($id))->toBe(1);
        $row = DB::table('prc_process_work')->where('stage', 'download')->sole();
        $intent = DB::table('prc_operation_intents')->where('id', $row->intent_id)->selectRaw("encode(access_policy_hash,'hex') AS access")->sole();
        $input = new DownloadInput($id, new ProcessUuid($row->intent_id), $row->input_revision, new ContentHash($intent->access));
        ExecutionFixtures::ensureWorkScopes(StageCode::Download, $row->cohort_key);
        $lease = FinalizeFixtures::running(new WorkId(new ProcessUuid($row->id)));
        $outcome = $network->handler()->execute($input, app(ExecutionContextFactory::class)->open($lease));
        expect($outcome)->toBeInstanceOf(StageSucceeded::class);
        expect(app(WorkFinalizer::class)->finish($lease, $outcome)->state?->value)->toBe('succeeded');
        $f->assertRetained();
        expect($wire->receipts())->toHaveCount(0);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('prepare подтверждает только прочитанный артефакт с исходным SHA представления', function (): void {
    $text = "[page:1]\nПротокол приёмки";
    $f = new BlobRetentionFixture('ignore', $text);
    $version = DocumentVersion::query()->findOrFail($f->version->id);
    $artifact = DocumentStorageFixtures::upload($text, DocumentStorageFixtures::domain());
    $manifest = new PrepareOcrCheckpoint($f->version->blob->hash, LedgerFixtures::hash('prepare'), 1, 1, batches: [
        new PreparedBatch($artifact, [new PreparePage(1, PageTextStatus::NativeText)]),
    ]);
    $prepared = new PreparedDocument($f->version->head, $manifest, $artifact);
    $proof = app(DocumentIrProof::class);
    $publisher = app(DocumentIrPublisher::class);
    $disk = Storage::disk($artifact->reservation->disk);
    $disk->put($artifact->reservation->objectKey(), str_repeat('x', strlen($text)));
    $publisher->publishFromArtifactBestEffort($version->content_hash, $version, $prepared);
    expect($proof->recover($version->id, $version->content_hash, $artifact->hash->hex))->toBeNull();
    $disk->put($artifact->reservation->objectKey(), $text);
    $publisher->publishFromArtifactBestEffort($version->content_hash, $version, $prepared);
    expect($proof->recover($version->id, $version->content_hash, $artifact->hash->hex))->toBe($text)
        ->and($proof->recover($version->id, $version->content_hash, $version->content_hash))->toBeNull();
});

test('плановый повтор после потери публикации проверяет байты и не дублирует запись', function (bool $plain): void {
    $text = "[page:1]\nПротокол приёмки";
    $f = new BlobRetentionFixture('ignore', $text, reversible: $plain);
    $sha = hash('sha256', $f->original);
    $hash = hash('sha256', $text);
    $proof = app(DocumentIrProof::class);
    if ($plain) {
        // Сбой после записи слепка в intel до записи квитанции в основной БД.
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
        expect(app(DocumentIrStore::class)->put($sha, $ir))->toBeTrue();
    }
    config(['documents.backpressure.quarantine_bytes' => strlen($f->original)]);
    $pressure = app(DocumentBackpressure::class);
    expect($pressure->snapshot()->quarantineBytes)->toBe(strlen($f->original))
        ->and($pressure->snapshot()->reason('download'))->toBe('quarantine_full')
        ->and($pressure->snapshot()->initialLimit(4, true))->toBe(0)
        ->and($pressure->snapshot()->initialLimit(4, false))->toBe(0)
        ->and($pressure->transferReady())->toBeFalse()
        ->and($pressure->paused('prepare'))->toBeFalse()
        ->and($pressure->paused('publication'))->toBeFalse();
    $command = 'intel:ir:reconcile --pending --limit=5';
    $this->artisan($command)->expectsOutputToContain('"unresolved":1')->assertFailed();
    expect($proof->recover($f->version->id, $sha, $hash))->toBeNull();
    $this->artisan($command.' --apply')->expectsOutputToContain('"repaired":1')->assertSuccessful();
    // Сохранённые байты текста PDF без геометрии остаются в карантине.
    expect($pressure->snapshot()->quarantineBytes)->toBe($plain ? 0 : strlen($f->original))
        ->and($pressure->transferReady())->toBe($plain)
        ->and($pressure->paused('download'))->toBe(! $plain);
    expect($proof->recover($f->version->id, $sha, $hash))->toBe($text);
    $this->artisan($command.' --apply')->expectsOutputToContain('"checked":0')->assertSuccessful();
    $this->artisan('intel:ir:reconcile')->expectsOutputToContain('"exact":1')->assertSuccessful();
    $f->assertRetained();
})->with(['PDF без геометрии' => false, 'TXT без квитанции' => true]);

test('пропуск или пустая страница скана запрещает освобождение даже при совпадении хеша текста', function (string $text): void {
    $f = new BlobRetentionFixture('ignore', $text);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'pdf', meta: ['ocr_quality' => 'ocr_high', 'page_count' => 3]);
    expect(app(DocumentIrProof::class)->publish($f->version->id, hash('sha256', $f->original), hash('sha256', $text), $ir))->toBeFalse();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
})->with(["[page:1]\nАкт\n[page:3]\nПодписи", "[page:1]\nАкт\n[page:2]\n\n[page:3]\nПодписи"]);

test('побайтный повтор с пробелом в структуре не открывает очистку', function (): void {
    $text = "[page:1]\nЛист 1 из 2\n1 | Плитка | 12";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true);
    $sha = hash('sha256', $text);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    $proof = app(DocumentIrProof::class);
    expect($ir->meta['gaps'])->toContain('incomplete_folios')
        ->and($proof->publish($f->version->id, $sha, $sha, $ir))->toBeTrue()
        ->and($proof->recover($f->version->id, $sha, $sha))->toBe($text);
    foreach ([1, 2] as $cycle) {
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        $f->assertRetained();
    }
});

test('совместимое чтение 1.1 не подтверждает структуру 1.2 при конфликте по одному SHA', function (): void {
    $text = "[page:1]\nПротокол с прежней разметкой";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true);
    $sha = hash('sha256', $text);
    $current = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    $payload = $current->toArray();
    $payload['meta']['builder_version'] = 'ir-builder/1.1';
    unset($payload['meta']['prepared_sha256']);
    $legacy = DocumentIrEnvelope::fromDecoded($payload, $current->structuralFingerprint,
        $current->piiState, $current->redactorVersion, $current->kindFlags,
        $current->ocrQuality, 'ir-builder/1.1', $current->sourceExt);
    $proof = app(DocumentIrProof::class);
    $version = $f->version->id;
    expect($proof->publish($version, $sha, $sha, $legacy))->toBeTrue()
        ->and($proof->recover($version, $sha, $sha))->toBe($text)
        ->and(fn () => $proof->publish($version, $sha, $sha, $current))
        ->toThrow(RuntimeException::class, 'IR revoked or builder/content conflict.');
    expect($proof->verifyExisting($version, $sha, $sha))->toBeTrue()
        ->and($proof->verifiedEnvelope($version, $sha, $sha)?->builderVersion)->toBe('ir-builder/1.1');
    $this->artisan('intel:ir:reconcile --pending')->expectsOutputToContain('legacy version=')
        ->expectsOutputToContain('"unresolved":1')->assertFailed();
    foreach ([1, 2] as $attempt) {
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        $f->assertRetained();
    }
});

test('единый объект оригинала и представления списывается один раз с разрешения обеих политик', function (): void {
    $text = "[page:1]\nПротокол приёмки";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true, sameDomain: true);
    $blob = $f->version->blob;
    $sha = $blob->hash->hex;
    expect(DB::table('prc_document_representations')->where('id', $f->run->representationId)->soleValue('blob_id'))->toBe($blob->id->value);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
    $before = $f->durable();
    config(['documents.retention.representations_enabled' => true]);
    $repository = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::Combined);
    $candidate = collect($repository->scan($policy, 0))->filter()->sole();
    config(['documents.retention.representations_enabled' => false]);
    expect($repository->claim($candidate, $policy))->toBeNull();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
    config(['documents.retention.representations_enabled' => true]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($blob->disk)->assertMissing($blob->objectKey);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $this->artisan('documents:representations:gc --non-estimates --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    expect($before - $f->durable())->toBe(strlen($text));
    Storage::shouldReceive('disk')->never();
    expect(app(AnalysisRepresentation::class)->text($f->run))->toBe($text);
});

test('чужая или неполная квитанция сохраняет карантин и не даёт разрешения обоим GC', function (): void {
    $text = "[page:1]\nПротокол приёмки";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true);
    $version = $f->version->id;
    $sha = hash('sha256', $text);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
    $proof = app(DocumentIrProof::class);
    expect($proof->publish($version, $sha, $sha, $ir))->toBeTrue();
    $receipt = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
        ->where('namespace', DocumentIrProof::KEY);
    $payload = json_decode($receipt->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR);
    $pressure = app(DocumentBackpressure::class);
    config(['documents.retention.representations_enabled' => true, 'documents.backpressure.quarantine_bytes' => strlen($text)]);
    $handler = 'documents.non_estimates';
    $cleanup = app(CleanupPipeline::class);
    $stale = [['version' => $version + 1], ['version' => (string) $version], ['schema' => 'document-ir/0'],
        ['builder' => 'ir-builder/1.3'], ['digest' => null], ['digest' => 'bad']];
    foreach ($stale as $patch) {
        $receipt->update(['payload' => json_encode($patch + $payload, JSON_THROW_ON_ERROR)]);
        expect($proof->recover($version, $sha, $sha))->toBeNull()
            ->and($pressure->snapshot()->quarantineBytes)->toBe(strlen($text))
            ->and($pressure->transferReady())->toBeFalse()
            ->and($pressure->paused('prepare'))->toBeFalse();
        $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=0')->assertSuccessful();
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        $f->assertRetained();
    }
    $this->artisan('intel:ir:reconcile --pending')->expectsOutputToContain('"unresolved":1')->assertFailed();
    $this->artisan('intel:ir:reconcile --pending --apply')->expectsOutputToContain('"repaired":1')->assertSuccessful();
    expect($pressure->snapshot()->quarantineBytes)->toBe(0);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    foreach ($stale as $patch) {
        $receipt->update(['payload' => json_encode($patch + $payload, JSON_THROW_ON_ERROR)]);
        expect($cleanup->run(only: [$handler])[$handler]->eligible)->toBe(0)
            ->and($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(0);
    }
    expect($proof->verifyExisting($version, $sha, $sha))->toBeTrue()
        ->and($cleanup->run(only: [$handler])[$handler]->eligible)->toBe(1)
        ->and($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(1)
        ->and($cleanup->run(only: [$handler], dryRun: false)[$handler]->deleted)->toBe(0)
        ->and($proof->recover($version, $sha, $sha))->toBe($text);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
});

test('сверка достраивает закрытую копию по сохранённому представлению и сохраняет запрет очистки', function (): void {
    $text = "[page:1]\nСправки: private@example.org\n";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true);
    $sha = hash('sha256', $text);
    $version = $f->version->id;
    $table = DB::connection('intel')->table('intel_private_preparations');
    $proof = app(DocumentIrProof::class);
    $this->artisan('intel:ir:reconcile --apply')->expectsOutputToContain('"unresolved":1')->assertFailed();
    expect($table->count())->toBe(0);
    config(['intel.ir.private_preparations' => true]);
    $this->artisan('intel:ir:reconcile')->assertFailed();
    expect($table->count())->toBe(0);
    foreach ([1, 2] as $i) {
        $this->artisan('intel:ir:reconcile --apply')->expectsOutputToContain('"unresolved":1')->assertFailed();
        expect($table->count())->toBe(1)
            ->and($proof->recover($version, $sha, $sha))->toBeNull();
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        $f->assertRetained();
    }
    Storage::shouldReceive('disk')->never();
    expect(app(LocalDocumentReview::class)->stored($version, $sha)['status'])->toBe('private_review');
});
