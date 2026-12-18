<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Cleanup\BlobSweep;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

test('сироты с одинаковым verified_at обходятся по UUID, повторная выдача карантинного поколения запрещена', function (): void {
    StoredDocumentFixtures::reset();
    config()->set(['documents.disk' => 'local', 'documents.download.disk' => 'local']);
    $domain = DocumentStorageFixtures::domain();
    $ids = [];
    foreach (['first', 'second', 'third'] as $body) {
        $upload = DocumentStorageFixtures::upload($body, $domain);
        $blob = DB::transaction(function () use ($domain, $upload) {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(ArtifactRepository::class)->acquireLocked($upload);
        });
        $ids[] = $blob->id->value;
    }
    sort($ids);
    DB::table('prc_document_blobs')->whereIn('id', $ids)
        ->update(['verified_at' => DB::raw("statement_timestamp()-interval '2 hours'")]);

    $policy = new BlobRetentionPolicy(RetentionMode::Combined, 0);
    $next = fn (bool $apply) => app(BlobSweep::class)->candidates($policy, 3600, 1, $apply, null)->current();
    $first = $next(true);
    expect($first->id->value)->toBe($ids[0])
        ->and($next(false)->id->value)->toBe($ids[1])
        ->and($next(true)->id->value)->toBe($ids[1])
        ->and($next(true)->id->value)->toBe($ids[2]);

    $sweep = app(BlobSweep::class);
    $ticket = $sweep->claimOrphan($first, 3600);
    expect($ticket)->not->toBeNull()
        ->and($sweep->claimOrphan($first, 3600))->toBeNull()
        ->and(DB::table('prc_document_blobs')->where('id', $first->id->value)->value('deletion_generation'))->toBe($ticket->generation);
});
