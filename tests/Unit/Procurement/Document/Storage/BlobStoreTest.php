<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Services\Procurement\Document\BlobStore;
use App\Support\Streams\BoundedStreamException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/** @param resource $stream */
function cataloguedStream(string $expected, $stream): BlobReference
{
    $blob = new BlobReference(ProcessUuid::random(), ProcessUuid::random(), ContentHash::of($expected),
        'catalogued', 'binary', strlen($expected));
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->once()->with($blob->objectKey)->andReturnTrue();
    $disk->shouldReceive('readStream')->once()->with($blob->objectKey)->andReturn($stream);
    Storage::set($blob->disk, $disk);

    return $blob;
}

/** @return resource */
function blobMemoryStream(string $bytes)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

test('проверка за один проход возвращает первые 8 КиБ, наблюдатель видит все непустые порции', function (int $size): void {
    $bytes = substr(str_repeat("a\0b\xFF", 17000), 0, $size);
    $store = app(BlobStore::class);
    $stream = blobMemoryStream($bytes);
    $chunks = [];
    $prefix = $store->verifyBlobReference(cataloguedStream($bytes, $stream), observe: static function (string $chunk) use (&$chunks): void {
        $chunks[] = $chunk;
    });

    expect($prefix)->toBe(substr($bytes, 0, 8192))
        ->and($chunks)->toBe(str_split($bytes, 8192))
        ->and(is_resource($stream))->toBeFalse();

    $stream = blobMemoryStream($bytes);
    expect($store->readVerifiedBytes(cataloguedStream($bytes, $stream), max(1, $size)))->toBe($bytes)
        ->and(is_resource($stream))->toBeFalse();
})->with([0, 1, 8192, 8193, 65536, 65537]);

test('обе проверки отличают изменение размера и SHA-256 от недоступности диска', function (string $actual, string $reason): void {
    $store = app(BlobStore::class);
    $stream = blobMemoryStream($actual);
    $blob = cataloguedStream('abc', $stream);
    expect(fn () => $store->verifyBlobReference($blob))->toThrow(BlobIntegrityMismatchException::class, $reason)
        ->and(is_resource($stream))->toBeFalse();

    $stream = blobMemoryStream($actual);
    $blob = cataloguedStream('abc', $stream);
    expect(fn () => $store->readVerifiedBytes($blob, 10))->toThrow(BlobIntegrityMismatchException::class, $reason)
        ->and(is_resource($stream))->toBeFalse();
})->with([
    'усечение' => ['ab', 'truncated object'],
    'лишний байт' => ['abcd', 'exceeds recorded size'],
    'подмена' => ['xyz', 'SHA-256 mismatch'],
]);

test('превышение лимита блокирует обращение к диску', function (int $limit): void {
    $blob = new BlobReference(ProcessUuid::random(), ProcessUuid::random(), ContentHash::of('abc'), 'unused', 'binary', 3);
    expect(fn () => app(BlobStore::class)->readVerifiedBytes($blob, $limit))
        ->toThrow(BlobIntegrityMismatchException::class, 'exceeds allowed byte ceiling');
})->with([0, 2]);

test('наблюдатель не получает порцию сверх размера и его исключение не меняет тип', function (): void {
    $bytes = str_repeat('x', 8192);
    $store = app(BlobStore::class);
    $seen = '';
    $observe = static function (string $chunk) use (&$seen): void {
        $seen .= $chunk;
    };
    $blob = cataloguedStream($bytes, blobMemoryStream($bytes.'y'));
    expect(fn () => $store->verifyBlobReference($blob, observe: $observe))->toThrow(BlobIntegrityMismatchException::class)
        ->and($seen)->toBe($bytes);

    $stream = blobMemoryStream($bytes);
    $blob = cataloguedStream($bytes, $stream);
    $failure = new BoundedStreamException(BoundedStreamException::REASON_WRITE, 'Не удалось сохранить копию');
    expect(fn () => $store->verifyBlobReference($blob, observe: static fn () => throw $failure))->toThrow($failure)
        ->and(is_resource($stream))->toBeFalse();
});

test('пустое чтение без EOF прерывает операцию и закрывает поток', function (): void {
    [$source, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        stream_set_blocking($source, false);
        $blob = cataloguedStream('a', $source);
        expect(fn () => app(BlobStore::class)->readVerifiedBytes($blob, 1))->toThrow(ArtifactUnavailable::class, 'read failed')
            ->and(is_resource($source))->toBeFalse();
    } finally {
        fclose($peer);
    }
});
