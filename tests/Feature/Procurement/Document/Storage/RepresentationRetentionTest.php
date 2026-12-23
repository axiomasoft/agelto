<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\Retention\DocumentRepresentationEviction;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

pest()->group('document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.retention.representations_enabled' => true, 'documents.retention.representation_days' => 7]);
});

final readonly class RepresentationRetentionFixture
{
    public Document $doc;

    public DocumentRevision $version;

    public int $old;

    public BlobReference $blob;

    public int $current;

    public BlobReference $live;

    public AnalysisRunSnapshot $run;

    public function __construct(bool $degraded = false)
    {
        $this->doc = DocumentStorageFixtures::document();
        $domain = DocumentStorageFixtures::domain();
        $this->version = DocumentStorageFixtures::observe(new DocumentHead($this->doc->id, 1, null), DocumentStorageFixtures::upload('source', $domain));
        [$this->old, $this->blob] = $this->create('old', 14);
        [$this->current, $this->live] = $this->create('new', 10, $degraded);
        $this->run = AiFixtures::pinScreening($this->current);
    }

    public function publish(): void
    {
        DB::table('prc_analysis_runs')->where('id', $this->run->id->value)->update([
            'publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('ac',32),'hex')"),
        ]);
        DB::table('prc_document_versions')->where('id', $this->version->id)->update(['published_analysis_run_id' => $this->run->id->value]);
        Estimate::factory()->create(['analysis_id' => null, 'analysis_run_id' => $this->run->id->value, 'document_version_id' => $this->version->id,
            'procurement_id' => $this->doc->procurement_id, 'platform_id' => $this->doc->platform_id, 'created_at' => now()->subDays(8)]);
    }

    /** @return array{int, BlobReference} */
    private function create(string $content, int $age, bool $degraded = false): array
    {
        $domain = $this->version->blob->domainId;
        $upload = DocumentStorageFixtures::upload($content, $domain);

        return DB::transaction(function () use ($domain, $upload, $age, $degraded): array {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $blob = app(ArtifactRepository::class)->acquireLocked($upload);
            $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []);
            $manifest = json_decode($coverage->json(), true, flags: JSON_THROW_ON_ERROR);
            if ($degraded) {
                $manifest['quality_label'] = 'degraded';
            }
            $id = DB::table('prc_document_representations')->insertGetId([
                'document_version_id' => $this->version->id, 'kind' => 'text', 'blob_id' => $blob->id->value,
                'preparation_recipe_hash' => DB::raw("decode(repeat('ab', 31) || lpad(to_hex({$age}),2,'0'), 'hex')"),
                'content_hash' => DB::raw("decode('{$blob->hash->hex}', 'hex')"),
                'range_key' => 'complete', 'tool_version' => 'test/1', 'coverage_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
                'coverage_manifest_schema_version' => 1, 'disk' => $blob->disk, 'storage_path' => $blob->objectKey,
                'size_bytes' => $blob->sizeBytes, 'mime' => 'text/plain', 'generated_at' => now()->subDays($age),
            ]);

            return [$id, $blob];
        });
    }
}

test('TTL освобождает только заменённое представление без ссылок и сохраняет неизменяемый снимок', function (): void {
    config(['documents.retention.representations_enabled' => false]);
    $f = new RepresentationRetentionFixture;
    $repo = app(RepresentationRetentionRepository::class);
    $eviction = app(DocumentRepresentationEviction::class);
    expect($repo->candidates(7, 5))->toBe([]);
    $f->publish();
    $this->artisan('documents:representations:gc')->expectsOutputToContain('eligible=1 archived=0')->assertSuccessful();
    $this->artisan('documents:representations:gc --apply')->assertFailed();
    $candidate = $repo->candidates(7, 5)[0];
    expect($repo->candidates(9, 5))->toBe([])
        ->and(fn () => $eviction->retire($candidate, 7))->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('prc_document_representations')->where('id', $f->old)->delete()))->toThrow(QueryException::class);
    config(['documents.retention.representations_enabled' => true]);
    DB::table('prc_documents')->where('id', $f->doc->id)->update(['retention_pinned_at' => now()]);
    expect($eviction->retire($candidate, 7))->toBeFalse();
    DB::table('prc_documents')->where('id', $f->doc->id)->update(['retention_pinned_at' => null]);
    Storage::disk($f->live->disk)->put($f->live->objectKey, 'bad');
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0 failed=1')->assertFailed();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
    Storage::disk($f->live->disk)->put($f->live->objectKey, 'new');
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=1')->assertSuccessful();
    expect($eviction->retire($candidate, 7))->toBeFalse()
        ->and(DB::table('prc_document_representation_retirements')->where('id', $f->old)->value('snapshot->blob_id'))->toBe($f->blob->id->value);
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->current]);
    DB::table('prc_document_blobs')->where('id', $f->blob->id->value)->update(['verified_at' => now()->subHour()]);
    $mark = app(ArtifactGcRepository::class)->markDeletion($f->blob, 900);
    expect($mark)->not->toBeNull();
    expect(app(ArtifactGarbageCollector::class)->deleteMarked($mark))->toBeTrue();
    Storage::disk($f->blob->disk)->assertMissing($f->blob->objectKey);
    Storage::disk($f->live->disk)->assertExists($f->live->objectKey);
});

test('партия продолжает обход после повреждённой замены и возвращается к ней после ремонта', function (): void {
    $first = new RepresentationRetentionFixture;
    $first->publish();
    $next = new RepresentationRetentionFixture;
    $next->publish();
    Storage::disk($first->live->disk)->put($first->live->objectKey, 'bad');
    $this->artisan('documents:representations:gc --apply --limit=1')->expectsOutputToContain('archived=0 failed=1')->assertFailed();
    $key = 'documents.retention.representations.cursor.7';
    expect((int) Cache::get($key))->toBe($first->old);
    Cache::put($key, (string) $first->old, now()->addDay());
    $this->artisan('documents:representations:gc --limit=2')->expectsOutputToContain('eligible=2 archived=0')->assertSuccessful();
    $this->artisan('documents:representations:gc --apply --limit=1')->expectsOutputToContain('archived=1 failed=0')->assertSuccessful();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $first->old]);
    $this->assertDatabaseHas('prc_document_representation_retirements', ['id' => $next->old]);
    Storage::disk($first->live->disk)->put($first->live->objectKey, 'new');
    $this->artisan('documents:representations:gc --apply --limit=1')->expectsOutputToContain('archived=1 failed=0')->assertSuccessful();
    $this->assertDatabaseHas('prc_document_representation_retirements', ['id' => $first->old]);
});

test('устаревшее поколение, ремонт и сниженное качество замены не разрешают архивацию', function (): void {
    $degraded = new RepresentationRetentionFixture(degraded: true);
    $degraded->publish();
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $repo = app(RepresentationRetentionRepository::class);
    $candidates = $repo->candidates(7, 5);
    expect($candidates)->toHaveCount(1)->and($candidates[0]->id)->toBe($f->old);
    $repairs = app(ArtifactRepairRepository::class);
    $claim = $repairs->beginLocalRepair($f->live, takeoverStopped: false) ?? throw new LogicException('Missing repair claim.');
    expect($claim)->not->toBe('');
    expect(app(DocumentRepresentationEviction::class)->retire($candidates[0], 7))->toBeFalse()
        ->and($repo->candidates(7, 5))->toBe([]);
    $repairs->finishVerifiedRepair($f->live, $claim);
    expect($repo->candidates(7, 5))->toHaveCount(1);
    DB::table('prc_document_versions')->where('id', $f->version->id)->increment('analysis_generation');
    expect(app(DocumentRepresentationEviction::class)->retire($candidates[0], 7))->toBeFalse()
        ->and($repo->candidates(7, 5))->toBe([]);
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
});

test('завершившийся ремонт с неполной записью отменяет прежнюю проверку замены', function (): void {
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $repo = app(RepresentationRetentionRepository::class);
    $candidate = $repo->candidates(7, 1)[0];
    $repairs = app(ArtifactRepairRepository::class);
    $claim = $repairs->beginLocalRepair($f->live, takeoverStopped: false) ?? throw new LogicException('Missing repair claim.');
    expect($claim)->not->toBe('');
    Storage::disk($f->live->disk)->put($f->live->objectKey, 'n');
    expect($repairs->finishRemoteRepair($f->live, $claim))->toBeTrue();

    $fresh = $repo->candidates(7, 1)[0];
    expect($fresh->replacementGeneration)->toBe($candidate->replacementGeneration)
        ->and($fresh->storageRevision)->not->toBe($candidate->storageRevision)
        ->and($repo->retireVerified($candidate, 7))->toBeFalse();
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0 failed=1')->assertFailed();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
    $this->assertDatabaseMissing('prc_document_representation_retirements', ['id' => $f->old]);
});

test('обновления объекта и резерва различимы даже внутри одной транзакции', function (bool $reservation): void {
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $repo = app(RepresentationRetentionRepository::class);
    DB::transaction(function () use ($f, $repo, $reservation): void {
        $table = $reservation ? 'prc_storage_reservations' : 'prc_document_blobs';
        $row = DB::table($table)->where('id', $f->live->id->value);
        $sameValue = $reservation ? ['status' => 'transferred'] : ['deletion_generation' => 0];
        $row->update($sameValue);
        $candidate = $repo->candidates(7, 1)[0];
        $row->update($sameValue);
        expect($repo->retireVerified($candidate, 7))->toBeFalse();
    });
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=1 failed=0')->assertSuccessful();
})->with(['объект' => false, 'резерв' => true]);

test('физическая очистка повторно проверяет ссылки на эталон и сырой результат после архивации', function (string $reference): void {
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=1')->assertSuccessful();
    DB::table('prc_document_blobs')->where('id', $f->blob->id->value)->update(['verified_at' => now()->subHour()]);
    $repo = app(ArtifactGcRepository::class);
    $ticket = $repo->markDeletion($f->blob, 900);
    expect($ticket)->not->toBeNull();
    if ($reference === 'fixture') {
        Fixture::factory()->create(['disk' => $f->blob->disk, 'storage_path' => $f->blob->objectKey, 'sha256' => $f->blob->hash->hex]);
    } else {
        DB::table('prc_estimates')->where('analysis_run_id', $f->run->id->value)
            ->update(['raw_result_disk' => null, 'raw_result_ref' => $f->blob->objectKey]);
    }
    expect($repo->unreferencedBatch())->toBe([])
        ->and($repo->markDeletion($f->blob, 900))->toBeNull()
        ->and(app(ArtifactGarbageCollector::class)->deleteMarked($ticket))->toBeFalse();
    Storage::disk($f->blob->disk)->assertExists($f->blob->objectKey);
    $this->assertDatabaseHas('prc_document_blobs', ['id' => $f->blob->id->value]);
})->with(['fixture', 'estimate']);

test('при обязательном IR прежнее представление защищено без подтверждения замены', function (): void {
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $repo = app(RepresentationRetentionRepository::class);
    $candidate = $repo->candidates(7, 1)[0];
    config(['intel.ir.enabled' => true]);
    expect($repo->candidates(7, 1))->toBe([])
        ->and($repo->retireVerified($candidate, 7))->toBeFalse();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
});

test('TTL сверяет результат публикации даже при доступном IR замены', function (): void {
    config(['intel.ir.enabled' => true]);
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $sha = $f->version->blob->hash->hex;
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, 'new', 'txt');
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $f->live->hash->hex, $ir))->toBeTrue();
    $this->artisan('documents:representations:gc')->expectsOutputToContain('eligible=1 archived=0')->assertSuccessful();
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0')->assertSuccessful();
    $item = Item::factory()->create(['estimate_id' => DB::table('prc_estimates')->soleValue('id'), 'name' => 'Монтаж']);
    DB::transaction(fn () => EstimatePublicationReceipt::recordLocked($f->run->id->value));
    $items = DB::table('prc_estimate_items')->where('id', $item->id);
    $items->update(['name' => 'Утрата']);
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0')->assertSuccessful();
    $items->update(['name' => 'Монтаж']);
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=1')->assertSuccessful();
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0')->assertSuccessful();
    Storage::disk($f->live->disk)->assertExists($f->live->objectKey);
    expect(app(DocumentIrProof::class)->recover($f->version->id, $sha, $f->live->hash->hex))->toBe('new');
});

test('явный список площадок ограничивает TTL и отзывается после отбора', function (): void {
    $f = new RepresentationRetentionFixture;
    $f->publish();
    $code = DB::table('prc_platforms')->where('id', $f->doc->platform_id)->soleValue('code');
    config(['documents.retention.platforms' => [$code], 'platforms.'.$code.'.documents_allowed_hosts' => ['files.second.test']]);
    $repo = app(RepresentationRetentionRepository::class);
    $candidate = $repo->candidates(7, 1)[0];
    config(['documents.retention.platforms' => []]);
    expect($repo->candidates(7, 1))->toBe([])
        ->and($repo->retireVerified($candidate, 7))->toBeFalse();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $f->old]);
});
