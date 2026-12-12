<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-storage-and-references');

test('TTL освобождает только заменённое представление без ссылок и сохраняет неизменяемый снимок', function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.retention.representations_enabled' => false, 'documents.retention.representation_days' => 7]);
    $doc = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload('source', $domain));
    $create = function (string $content, int $age) use ($domain, $version): array {
        $upload = DocumentStorageFixtures::upload($content, $domain);

        return DB::transaction(function () use ($domain, $version, $upload, $age): array {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $blob = app(ArtifactRepository::class)->acquireLocked($upload);
            $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []);
            $id = DB::table('prc_document_representations')->insertGetId([
                'document_version_id' => $version->id, 'kind' => 'text', 'blob_id' => $blob->id->value,
                'preparation_recipe_hash' => DB::raw("decode(repeat('ab', 31) || lpad(to_hex({$age}),2,'0'), 'hex')"),
                'content_hash' => DB::raw("decode('{$blob->hash->hex}', 'hex')"),
                'range_key' => 'complete', 'tool_version' => 'test/1', 'coverage_manifest' => $coverage->json(),
                'coverage_manifest_schema_version' => 1, 'disk' => $blob->disk, 'storage_path' => $blob->objectKey,
                'size_bytes' => $blob->sizeBytes, 'mime' => 'text/plain', 'generated_at' => now()->subDays($age),
            ]);

            return [$id, $blob];
        });
    };
    [$old, $blob] = $create('old', 14);
    [$current, $live] = $create('new', 10);
    $run = AiFixtures::pinScreening($current);
    $repo = app(RepresentationRetentionRepository::class);
    expect($repo->candidates(7, 5))->toBe([]);
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('ac',32),'hex')"),
    ]);
    DB::table('prc_document_versions')->where('id', $version->id)->update(['published_analysis_run_id' => $run->id->value]);
    Estimate::factory()->create(['analysis_id' => null, 'analysis_run_id' => $run->id->value, 'document_version_id' => $version->id,
        'procurement_id' => $doc->procurement_id, 'platform_id' => $doc->platform_id, 'created_at' => now()->subDays(8)]);
    $this->artisan('documents:representations:gc')->expectsOutputToContain('eligible=1 archived=0')->assertSuccessful();
    $this->artisan('documents:representations:gc --apply')->assertFailed();
    $candidate = $repo->candidates(7, 5)[0];
    expect($repo->candidates(9, 5))->toBe([])
        ->and(fn () => DB::transaction(fn () => DB::table('prc_document_representations')->where('id', $old)->delete()))->toThrow(QueryException::class);
    config(['documents.retention.representations_enabled' => true]);
    DB::table('prc_documents')->where('id', $doc->id)->update(['retention_pinned_at' => now()]);
    expect($repo->retire($candidate, 7))->toBeFalse();
    DB::table('prc_documents')->where('id', $doc->id)->update(['retention_pinned_at' => null]);
    Storage::disk($live->disk)->put($live->objectKey, 'bad');
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=0 failed=1')->assertFailed();
    $this->assertDatabaseHas('prc_document_representations', ['id' => $old]);
    Storage::disk($live->disk)->put($live->objectKey, 'new');
    $this->artisan('documents:representations:gc --apply')->expectsOutputToContain('archived=1')->assertSuccessful();
    expect($repo->retire($candidate, 7))->toBeFalse()
        ->and(DB::table('prc_document_representation_retirements')->where('id', $old)->value('snapshot->blob_id'))->toBe($blob->id->value);
    $this->assertDatabaseHas('prc_document_representations', ['id' => $current]);
    DB::table('prc_document_blobs')->where('id', $blob->id->value)->update(['verified_at' => now()->subHour()]);
    $mark = app(ArtifactGcRepository::class)->markDeletion($blob, 900);
    expect($mark)->not->toBeNull();
    expect(app(ArtifactGarbageCollector::class)->deleteMarked($mark))->toBeTrue();
    Storage::disk($blob->disk)->assertMissing($blob->objectKey);
    Storage::disk($live->disk)->assertExists($live->objectKey);
});
