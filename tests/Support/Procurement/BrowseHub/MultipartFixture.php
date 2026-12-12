<?php

declare(strict_types=1);

namespace Tests\Support\Procurement\BrowseHub;

use BrowseHub\Configuration\BrowseHubOptions;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Database\SchemaTables;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\TestEnvironmentGuard;

final class MultipartFixture
{
    public static function install(): FilesystemAdapter
    {
        TestEnvironmentGuard::assertActiveTestDatabase(app());
        $config = config()->array('filesystems.disks.s3');
        if (getenv('PROCESS_CORE_TEST') !== '1' || ($config['endpoint'] ?? null) !== 'http://object-storage:9000'
            || ($config['bucket'] ?? null) !== 'core-test') {
            throw new LogicException('Multipart test requires the isolated core-test S3 bucket.');
        }
        $config['driver'] = 's3';
        $config['root'] = 'rig-checks/desktop-multipart/'.Str::uuid();
        config()->set('filesystems.disks.s3', $config);
        config()->set('browsehub.s3_multipart.enabled', true);
        config()->set('browsehub.s3_multipart.upload_endpoint', 'http://object-storage:9000');
        config()->set('services.desktop_s3.upload_endpoint', 'http://object-storage:9000');
        app()->forgetInstance(BrowseHubOptions::class);
        config()->set('documents.disk', 's3');
        $disk = Storage::build($config);
        Storage::set('s3', $disk);

        return $disk;
    }

    public static function cleanup(FilesystemAdapter $disk, string $task): void
    {
        $raw = DB::table(SchemaTables::table('tasks'))->where('id', $task)->value('multipart_upload');
        if (is_string($raw)) {
            $stored = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            app(MultipartArtifactStorage::class)->abort($stored['key'], $stored['upload_id']);
        }
        $disk->deleteDirectory('staging');
        $disk->deleteDirectory('documents/uploads');
    }
}
