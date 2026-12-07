<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Actions\Procurement\Document\FinalizeRepresentationAction;
use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Publishes prepared representations via BlobStore::put() (single PUT + verified read-back),
 * eliminating ListObjectsV2 staging scans, double PUTs, and unguarded object deletes.
 */
final readonly class RepresentationWriter
{
    public function __construct(
        private FinalizeRepresentationAction $finalize,
        private StorageCapacityRepository $capacity,
        private BlobStore $blobs,
        private ArtifactGarbageCollector $gc,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function write(Filesystem $disk, DocumentVersion $version, RepresentationKind $kind, string $path, string $content, array $attributes): DocumentRepresentation
    {
        $stream = fopen('php://temp', 'w+b');

        if (! is_resource($stream)) {
            throw new \RuntimeException('Не удалось открыть временный поток representation.');
        }

        try {
            if (fwrite($stream, $content) !== strlen($content)) {
                throw new \RuntimeException('Не удалось записать representation во временный поток.');
            }

            return $this->writeStream(
                disk: $disk,
                version: $version,
                kind: $kind,
                path: $path,
                stream: $stream,
                attributes: $attributes,
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  array<string, mixed>  $attributes
     */
    public function writeStream(Filesystem $disk, DocumentVersion $version, RepresentationKind $kind, string $path, mixed $stream, array $attributes): DocumentRepresentation
    {
        if (! is_resource($stream)) {
            throw new \InvalidArgumentException('Representation content must be a stream resource.');
        }

        $this->rewind($stream);
        [$contentHash, $sizeBytes] = $this->hash($stream);
        $this->rewind($stream);

        $configuredDisk = config('documents.disk');
        $diskName = is_string($attributes['disk'] ?? null) && $attributes['disk'] !== ''
            ? $attributes['disk']
            : (is_string($configuredDisk) && $configuredDisk !== '' ? $configuredDisk : 'documents');

        $reservation = $this->capacity->reserveStoredUpload(disk: $diskName, sizeBytes: $sizeBytes);

        try {
            $upload = $this->blobs->put(
                reservation: new StoredBlobUpload(
                    reservation: $reservation,
                    hash: new ContentHash(hex: $contentHash),
                    sizeBytes: $sizeBytes,
                ),
                source: $stream,
            );
            $this->blobs->verifyExisting($upload, storedUpload: true);

            $attributes['disk'] = $diskName;
            $attributes['storage_path'] = $upload->reservation->objectKey();
            $attributes['size_bytes'] = $sizeBytes;
            $attributes['content_hash'] = $contentHash;

            return $this->finalize->execute(
                version: $version,
                kind: $kind,
                attributes: $attributes,
                upload: $upload,
            );
        } finally {
            // Only un-transferred staging reservations are cleaned; canonical blobs stay intact.
            try {
                $this->gc->cleanup($reservation);
            } catch (\Throwable $cleanupFailure) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
            }
        }
    }

    /** @param resource $stream */
    private function rewind(mixed $stream): void
    {
        if (rewind($stream) !== true) {
            throw new \RuntimeException('Representation stream must be seekable.');
        }
    }

    /**
     * @param  resource  $stream
     * @return array{string, int}
     */
    private function hash(mixed $stream): array
    {
        $context = hash_init('sha256');
        $size = hash_update_stream($context, $stream);

        return [hash_final($context), $size];
    }
}
