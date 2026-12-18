<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StoragePhase;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Services\Procurement\Document\Workspace\WorkspaceLockHandle;
use Illuminate\Support\Facades\Storage;

test('исчезновение каталога prepare подтверждается только на доступном диске после снятия flock', function (): void {
    $disk = Storage::fake('local');
    $request = new StorageReservationRequest(ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(),
        1, 1073741824, StoragePhase::Prepare, 'local', ProcessUuid::random(), ProcessUuid::random());
    $key = $request->objectKey();
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->makeDirectory($key);
    $lock = WorkspaceLockHandle::acquire($disk->path($key).'.lock');
    try {
        $disk->deleteDirectory($key);
        expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    } finally {
        $lock->release();
    }

    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeTrue();
    $disk->put($key.'.owner', 'initializing');
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->delete($key.'.owner');
    $disk->put($key, 'spool');
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->delete($key);
    $disk->put($key.'/tool-stuck.active', 'unconfirmed');
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->put($key.'/php-finished', $request->id->value);
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->delete($key.'/tool-stuck.active');
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeTrue();
    $disk->put($key.'/php-finished', ProcessUuid::random()->value);
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeFalse();
    $disk->deleteDirectory(dirname($key));
    expect(PrepareStorageRepository::stoppedWithoutOwnerFile($request))->toBeTrue();
});
