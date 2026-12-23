<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RetentionMode;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\RetentionPlatforms;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\BlobRetentionFixture;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-storage-and-references');

test('смешанная страница GC не передаёт разрешения и каталог соседней площадке', function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local', 'documents.retention.enabled' => true,
        'documents.retention.policy' => 'after_processing']);
    $legacy = new BlobRetentionFixture;
    $platform = Platform::factory()->create(['code' => 'second']);
    $registry = Registry::factory()->create(['platform_id' => $platform->id, 'code' => 'tender']);
    $second = new BlobRetentionFixture(procurement: Procurement::factory()->create(['registry_id' => $registry->id]), host: 'files.second.test');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $scan = fn () => collect($repo->scan($policy, 0))->filter()->keys()->all();
    expect($scan())->toBe([$legacy->document->id]);
    config(['documents.retention.platforms' => ['eis', 'second']]);
    expect($scan())->toBe([$legacy->document->id]);
    config(['platforms.second.documents_allowed_hosts' => ['zakupki.gov.ru']]);
    expect($scan())->toBe([$legacy->document->id]);
    config(['platforms.second.documents_allowed_hosts' => ['files.second.test']]);
    expect($scan())->toBe([$legacy->document->id, $second->document->id]);
    $candidate = $repo->forScreening($second->version->id, $policy);
    expect($candidate)->not->toBeNull();
    config(['documents.retention.platforms' => ['eis']]);
    expect($repo->claim($candidate, $policy))->toBeNull();
    $second->assertRetained();
    config(['documents.retention.platforms' => ['second']]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    $legacy->assertRetained();
    Storage::disk($second->version->blob->disk)->assertMissing($second->version->blob->objectKey);
    $evicted = app(EvictedDocumentRepository::class);
    $row = collect($evicted->representations(10))->filter()->sole();
    config(['documents.retention.platforms' => ['eis']]);
    expect($evicted->representations(10))->toBe([])
        ->and($evicted->claimRepresentation($row))->toBeNull();
    Storage::disk($row->string('disk'))->assertExists($row->string('object_key'));
});

test('неявные и ошибочные настройки GC не разрешают расширение хостов', function (): void {
    config(['platforms.second.documents_allowed_hosts' => ['files.second.test'], 'documents.retention.platforms' => ['second', 'eis']]);
    $scope = RetentionPlatforms::configured();
    expect($scope->permits('second', 'files.second.test'))->toBeTrue()
        ->and($scope->permits('eis', 'files.second.test'))->toBeFalse()
        ->and($scope->permits('second', 'zakupki.gov.ru'))->toBeFalse();
    config(['documents.retention.platforms' => ['eis', 'second']]);
    expect(RetentionPlatforms::configured()->cursorKey())->toBe($scope->cursorKey());
    foreach ([[], ['*'], ['second', ''], ['second.foo'], ['second', false]] as $codes) {
        config(['documents.retention.platforms' => $codes]);
        expect(RetentionPlatforms::configured()->binding())->toBe('[]');
    }
    foreach ([['*.second.test'], ['127.0.0.1'], ['files.second.test', 'https://second.test'], []] as $hosts) {
        config(['documents.retention.platforms' => ['second'], 'platforms.second.documents_allowed_hosts' => $hosts]);
        expect(RetentionPlatforms::configured()->binding())->toBe('[]');
    }
});
