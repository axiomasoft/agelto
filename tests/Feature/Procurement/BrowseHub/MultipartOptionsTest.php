<?php

declare(strict_types=1);

namespace Tests\Feature\Procurement\BrowseHub;

use App\Services\Procurement\BrowseHub\AgeltoS3MultipartArtifactStorage;
use BrowseHub\Configuration\MultipartOptions;

test('адрес S3 не переопределяет явный запрет multipart', function (bool $enabled): void {
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('filesystems.disks.s3.driver', 's3');
    $storage = app()->makeWith(AgeltoS3MultipartArtifactStorage::class, [
        'options' => new MultipartOptions(enabled: $enabled, uploadEndpoint: 'https://storage.example.test', disk: 's3'),
    ]);

    expect($storage->isEnabled())->toBe($enabled);
})->with([false, true]);
