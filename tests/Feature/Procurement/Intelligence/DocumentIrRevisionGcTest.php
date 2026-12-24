<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\BlobRetentionFixture;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('два цикла сборщиков после смены версии или владельца не используют устаревший допуск', function (string $scenario): void {
    StoredDocumentFixtures::reset();
    Http::preventStrayRequests();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local', 'intel.ir.enabled' => true,
        'documents.retention.enabled' => true, 'documents.retention.policy' => 'combined', 'documents.retention.representations_enabled' => true]);
    $text = "[page:1]\nНомер | Наименование | Единица | Количество | Цена | Сумма\n1 | Покраска | м2 | 10 | 6 | 60";
    $f = new BlobRetentionFixture('ignore', $text, reversible: true, sameDomain: true);
    $blob = $f->version->blob;
    $sha = hash('sha256', $text);
    $proof = app(DocumentIrProof::class);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
    expect($proof->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::Combined);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $this->artisan('documents:representations:gc --non-estimates')->assertSuccessful();
    $f->assertRetained();
    if ($scenario === 'shared') {
        $other = DocumentStorageFixtures::document();
        $revision = DocumentStorageFixtures::observe(new DocumentHead($other->id, 1, null),
            DocumentStorageFixtures::upload($text, $blob->domainId), new SourceDocumentMetadata('other.txt', 'text/plain'));
        expect($revision->blob->id->value)->toBe($blob->id->value);
    } elseif ($scenario === 'revision') {
        $revision = DocumentStorageFixtures::observe($f->version->head, DocumentStorageFixtures::upload($text."\nНовая редакция", $blob->domainId),
            new SourceDocumentMetadata('next.txt', 'text/plain'));
        expect($revision->id)->not->toBe($f->version->id)
            ->and(app(CurrentDocumentIr::class)->read($f->version->id, $sha))->toBeNull()
            ->and($proof->recover($revision->id, $sha, $sha))->toBeNull();
    } elseif ($scenario === 'quarantine') {
        DB::table('prc_document_version_runtime_states')->where('document_version_id', $f->version->id)
            ->where('namespace', DocumentIrProof::KEY)->update(['payload->version' => $f->version->id + 1]);
        expect(app(DocumentBackpressure::class)->snapshot(report: true)->quarantineBytes)->toBe(strlen($text));
    }
    if ($scenario !== 'eligible') {
        expect($repo->claim($candidate, $policy))->toBeNull();
    }
    $before = $f->durable();
    for ($i = 0; $i < 2; $i++) {
        $deleted = (int) ($scenario === 'eligible' && $i === 0);
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain("evicted=$deleted")->assertSuccessful();
        $this->artisan('documents:representations:gc --non-estimates --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        if ($scenario === 'eligible') {
            Storage::disk($blob->disk)->assertMissing($blob->objectKey);
            expect($before - $f->durable())->toBe(strlen($text));
        } else {
            $f->assertRetained();
            expect($before)->toBe($f->durable());
        }
        if (isset($revision)) {
            expect(hash('sha256', Storage::disk($revision->blob->disk)->get($revision->blob->objectKey)))->toBe($revision->blob->hash->hex);
        }
    }
    if ($scenario === 'quarantine') {
        expect($proof->recover($f->version->id, $sha, $sha))->toBeNull();
        expect($proof->verifyExisting($f->version->id, $sha, $sha))->toBeTrue();
    }
    Storage::shouldReceive('disk')->never();
    $restored = $proof->verifiedEnvelope($f->version->id, $sha, $sha);
    expect($proof->recover($f->version->id, $sha, $sha))->toBe($text);
    $items = (new FlowEstimateParser)->parse($restored)['items'];
    expect($items)->toHaveCount(1)->and($items[0]['source_location'])->toBe('page:1:line:2')
        ->and($items[0]['total_price_curr'])->toBe('60');
    Http::assertNothingSent();
})->with(['shared', 'revision', 'quarantine', 'eligible']);
