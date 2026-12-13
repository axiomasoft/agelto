<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Storage\FileLocationResolver;
use App\Support\Database\TransactionGuard;
use BrowseHub\Configuration\MultipartOptions;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Domain\Dto\CompletedMultipart;
use BrowseHub\Domain\Dto\StagedArtifact;
use BrowseHub\Infrastructure\Eloquent\Task;
use BrowseHub\Infrastructure\Storage\S3MultipartArtifactStorage;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Filesystem\AwsS3V3Adapter;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Throwable;

/**
 * Agelto S3 multipart staging adapter delegating S3 protocol steps to {@see S3MultipartArtifactStorage}
 * and promoting verified staging objects into reserved `prc_document_blobs` storage domains.
 */
final readonly class AgeltoS3MultipartArtifactStorage implements MultipartArtifactStorage
{
    public function __construct(
        private FilesystemFactory $filesystems,
        private MultipartOptions $options,
        private StorageCapacityRepository $capacity,
        private BlobStore $blobs,
        private ArtifactGarbageCollector $gc,
        private FileLocationResolver $locations,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        $disk = $this->activeDisk();
        if (config("filesystems.disks.{$disk}.driver") !== 's3') {
            return false;
        }

        return $this->delegate($disk)->isEnabled();
    }

    #[Override]
    public function partSizeBytes(): int
    {
        return $this->options->partSizeBytes;
    }

    #[Override]
    public function maxBytes(): int
    {
        return $this->options->maxBytes;
    }

    #[Override]
    public function uploadTtlSeconds(): int
    {
        return $this->options->uploadTtlSeconds;
    }

    #[Override]
    public function start(string $stagingKey): string
    {
        TransactionGuard::forbidActive('Direct multipart S3 start');

        return $this->delegate($this->activeDisk())->start($stagingKey);
    }

    /**
     * @param  list<string>  $checksums
     * @return list<array{number: int, bytes: int, url: string, headers: array<string, string>}>
     */
    #[Override]
    public function signedParts(string $stagingKey, string $uploadId, int $bytes, array $checksums, int $expiresAt): array
    {
        TransactionGuard::forbidActive('Signing direct S3 upload');

        return $this->delegate($this->activeDisk())->signedParts($stagingKey, $uploadId, $bytes, $checksums, $expiresAt);
    }

    /**
     * @param  list<string>  $checksums
     */
    #[Override]
    public function completeStaging(string $stagingKey, string $uploadId, int $bytes, array $checksums): CompletedMultipart
    {
        TransactionGuard::forbidActive('Direct multipart S3 complete');

        return $this->delegate($this->activeDisk())->completeStaging($stagingKey, $uploadId, $bytes, $checksums);
    }

    #[Override]
    public function readPrefix(CompletedMultipart $completed, int $bytes = 8192): string
    {
        TransactionGuard::forbidActive('Direct multipart S3 prefix read');

        return $this->delegate($completed->disk)->readPrefix($completed, $bytes);
    }

    #[Override]
    public function promoteStaged(
        Task $task,
        CompletedMultipart $completed,
        string $sha256,
        int $bytes,
        string $filename,
        string $mime,
        ?string $detectedExtension = null,
    ): StagedArtifact {
        TransactionGuard::forbidActive('Direct multipart S3 promote');
        $generation = AgeltoBlobArtifactStorage::restoreGeneration($task);

        $disk = $completed->disk !== '' ? $completed->disk : $this->activeDisk();
        $adapter = $this->filesystems->disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new RuntimeException('Direct multipart promotion requires an S3 adapter.');
        }

        $reservation = $this->capacity->reserveStoredUpload(disk: $disk, sizeBytes: $bytes);
        $promoted = false;

        try {
            $this->capacity->beginWrite($reservation);

            $bucket = $adapter->getConfig()['bucket'] ?? null;
            if (! is_string($bucket) || $bucket === '') {
                throw new RuntimeException('S3 disk configuration must define a non-empty bucket.');
            }

            $source = implode('/', array_map(rawurlencode(...), explode('/', $bucket.'/'.$adapter->path($completed->key))));
            $client = $adapter->getClient();
            $client->execute($client->getCommand('CopyObject', [
                'Bucket' => $bucket,
                'Key' => $adapter->path($reservation->objectKey()),
                'CopySource' => $source,
                'CopySourceIfMatch' => $completed->etag,
            ]));

            $this->capacity->finishStoppedWrite($reservation);
            try {
                $verified = $this->blobs->verify($reservation, new ContentHash($sha256), $bytes);
            } catch (ArtifactUnavailable $verificationFailure) {
                if ($verificationFailure->getMessage() === 'Immutable object verification failed.') {
                    throw new InvalidArgumentException('sha256_mismatch', previous: $verificationFailure);
                }
                throw $verificationFailure;
            }
            $metadata = AgeltoBlobArtifactStorage::verifyStaging($this->blobs, $task, $verified, $generation);

            $prefix = $detectedExtension === null && $bytes > 0
                ? $this->readPrefix($completed, min(8192, $bytes))
                : null;
            $extension = $detectedExtension ?? DocumentExtensionDetector::fromContent($mime, $prefix, $filename);

            $staged = new StagedArtifact(
                stagingKey: $reservation->objectKey(),
                sha256: $verified->hash->hex,
                sizeBytes: $verified->sizeBytes,
                filename: $filename,
                mime: $mime,
                detectedExtension: $extension,
                metadata: $metadata + ['etag' => $completed->etag, 'source_key' => $completed->key],
                attachment: $verified,
            );
            $promoted = true;

            return $staged;
        } finally {
            if (! $promoted) {
                try {
                    $this->gc->cleanup($reservation);
                } catch (Throwable) {
                    // Best-effort cleanup of failed promotion reservation.
                }
            }
        }
    }

    #[Override]
    public function abort(string $stagingKey, string $uploadId): void
    {
        TransactionGuard::forbidActive('Direct multipart S3 abort');

        $this->delegate($this->activeDisk())->abort($stagingKey, $uploadId);
    }

    #[Override]
    public function deleteStaging(string $stagingKey): void
    {
        TransactionGuard::forbidActive('Direct multipart S3 delete');

        $this->delegate($this->activeDisk())->deleteStaging($stagingKey);
    }

    private function activeDisk(): string
    {
        $configured = $this->locations->currentDocumentsDisk();

        return $configured !== '' ? $configured : ($this->options->disk ?? 's3');
    }

    private function delegate(string $disk): S3MultipartArtifactStorage
    {
        $rawDiskConfig = config("filesystems.disks.{$disk}");
        /** @var array<string, mixed>|null $diskConfig */
        $diskConfig = is_array($rawDiskConfig) ? $rawDiskConfig : $this->options->diskConfig;

        $uploadEndpoint = $this->options->uploadEndpoint;
        $legacyEndpoint = config('services.desktop_s3.upload_endpoint');
        if (($uploadEndpoint === null || $uploadEndpoint === '') && is_string($legacyEndpoint) && $legacyEndpoint !== '') {
            $uploadEndpoint = $legacyEndpoint;
        }

        return new S3MultipartArtifactStorage(
            filesystems: $this->filesystems,
            options: new MultipartOptions(
                enabled: $this->options->enabled,
                uploadEndpoint: $uploadEndpoint,
                disk: $disk,
                partSizeBytes: $this->options->partSizeBytes,
                maxBytes: $this->options->maxBytes,
                uploadTtlSeconds: $this->options->uploadTtlSeconds,
                stagingPrefix: $this->options->stagingPrefix,
                diskConfig: $diskConfig,
            ),
            allowHttpEndpoint: app()->environment('testing'),
        );
    }
}
