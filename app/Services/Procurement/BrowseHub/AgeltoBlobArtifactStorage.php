<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Storage\FileLocationResolver;
use App\Support\Files\MimeDetector;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use BrowseHub\Contracts\Challenges\PayloadValidator;
use BrowseHub\Contracts\Storage\ArtifactStorage;
use BrowseHub\Domain\Dto\StagedArtifact;
use BrowseHub\Domain\Dto\StoredArtifact;
use BrowseHub\Infrastructure\Eloquent\Task;
use InvalidArgumentException;
use LogicException;
use Override;
use RuntimeException;
use Throwable;

/**
 * Two-phase streaming ArtifactStorage adapter backed by Agelto's BlobStore, StorageCapacityRepository,
 * and ArtifactRepository (`prc_document_blobs`).
 */
final readonly class AgeltoBlobArtifactStorage implements ArtifactStorage
{
    private const int STREAM_CHUNK_BYTES = 65536;

    public function __construct(
        private StorageCapacityRepository $capacity,
        private BlobStore $blobs,
        private ArtifactRepository $artifacts,
        private ArtifactGarbageCollector $gc,
        private FileLocationResolver $locations,
        private PayloadValidator $validator,
    ) {}

    /**
     * @param  resource  $stream
     */
    #[Override]
    public function stageStream(
        Task $task,
        mixed $stream,
        int $expectedBytes,
        string $expectedSha256,
        ?string $filename,
        ?string $mime,
    ): StagedArtifact {
        if (! is_resource($stream)) {
            throw new InvalidArgumentException('stageStream requires a readable stream resource.');
        }

        $generation = self::restoreGeneration($task);
        $spool = tmpfile();
        if (! is_resource($spool)) {
            throw new RuntimeException('Unable to open temporary upload spool.');
        }

        $reservation = null;
        $committedVerification = false;

        try {
            $maxBytes = min($expectedBytes, $task->max_bytes);
            try {
                $hashed = BoundedStreamHasher::process(
                    source: $stream,
                    maxBytes: $maxBytes,
                    sink: $spool,
                    chunkSize: self::STREAM_CHUNK_BYTES,
                    hash: true,
                    capReadLength: true,
                );
            } catch (BoundedStreamException $exception) {
                if ($exception->reason === BoundedStreamException::REASON_OVERFLOW) {
                    throw new InvalidArgumentException(DesktopTaskError::PayloadTooLarge->value, previous: $exception);
                }

                throw new RuntimeException('Failed reading upload stream.', previous: $exception);
            }

            if ($hashed->bytes === 0) {
                throw new InvalidArgumentException(DesktopTaskError::UpstreamEmptyBody->value);
            }

            if (! hash_equals(strtolower($expectedSha256), $hashed->sha256)) {
                throw new InvalidArgumentException('sha256_mismatch');
            }

            if (! rewind($spool)) {
                throw new RuntimeException('Temporary upload spool cannot be rewound.');
            }

            $prefix = fread($spool, 8192);
            if ($prefix === false) {
                throw new RuntimeException('Failed reading payload prefix.');
            }

            if (! rewind($spool)) {
                throw new RuntimeException('Temporary upload spool cannot be rewound.');
            }

            $detectedMime = MimeDetector::of($prefix);
            $validation = $this->validator->validate($task, $prefix, $detectedMime, $task->allow_html);
            if (! $validation->valid) {
                throw new InvalidArgumentException($validation->errorCode ?? DesktopTaskError::ChallengeOrHtmlPayload->value);
            }

            $resolvedFilename = $this->resolveFilename($task, $filename);
            $detectedExtension = DocumentExtensionDetector::fromContent($detectedMime, $prefix, $resolvedFilename);
            $finalMime = $this->appendTextCharsetIfApplicable($task, $detectedMime, $mime);

            $disk = $this->locations->currentDocumentsDisk();
            $reservation = $this->capacity->reserveStoredUpload(disk: $disk, sizeBytes: $hashed->bytes);
            $verified = $this->blobs->put(
                reservation: new StoredBlobUpload(
                    reservation: $reservation,
                    hash: new ContentHash($hashed->sha256),
                    sizeBytes: $hashed->bytes,
                ),
                source: $spool,
            );
            $metadata = self::verifyStaging($this->blobs, $task, $verified, $generation);
            $committedVerification = true;

            return new StagedArtifact(
                stagingKey: $reservation->objectKey(),
                sha256: $verified->hash->hex,
                sizeBytes: $verified->sizeBytes,
                filename: $resolvedFilename,
                mime: $finalMime,
                detectedExtension: $detectedExtension,
                metadata: $metadata,
                attachment: $verified,
            );
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
            if ($reservation !== null && ! $committedVerification) {
                try {
                    $this->gc->cleanup($reservation);
                } catch (Throwable) {
                    // Best-effort cleanup of uncommitted reservation.
                }
            }
        }
    }

    public static function restoreGeneration(Task $task): ?int
    {
        return $task->consumer_key === TaskKind::Document->consumerKey()
            ? ArtifactRepairRepository::restoreAuthorization(new ProcessUuid($task->consumer_ref))?->generation
            : null;
    }

    /** @return array<string, string> */
    public static function verifyStaging(BlobStore $blobs, Task $task, VerifiedArtifact $verified, ?int $generation = null): array
    {
        $workId = $task->consumer_key === TaskKind::Document->consumerKey() ? new ProcessUuid($task->consumer_ref) : null;
        $restored = $blobs->verifyDesktopUpload($verified, $workId, $generation);
        $metadata = $generation === null ? [] : ['restore_generation' => (string) $generation];
        if ($restored === null) {
            return ['disk' => $verified->reservation->disk, ...$metadata];
        }

        return ['disk' => $restored->disk, 'restore_domain_id' => $restored->domainId->value, ...$metadata];
    }

    #[Override]
    public function commitLocked(Task $task, StagedArtifact $staged): StoredArtifact
    {
        $verified = $staged->attachment;
        if (! $verified instanceof VerifiedArtifact) {
            throw new LogicException('AgeltoBlobArtifactStorage::commitLocked requires a VerifiedArtifact attachment.');
        }

        $restore = $task->consumer_key === TaskKind::Document->consumerKey()
            ? ArtifactRepairRepository::restoreAuthorization(new ProcessUuid($task->consumer_ref), lock: true)
            : null;
        if ($restore !== null && ($staged->metadata['restore_generation'] ?? null) !== (string) $restore->generation) {
            throw new ArtifactUnavailable('Document restore generation changed.');
        }
        $domain = $staged->metadata['restore_domain_id'] ?? null;
        if ($domain !== null) {
            // Upload capacity belongs to the staging domain. The original blob already owns its durable charge.
            $this->capacity->assertStaged($verified->reservation);
            $blob = $restore?->blob;
            if ($blob === null || $blob->domainId->value !== $domain || $blob->hash != $verified->hash
                || $blob->sizeBytes !== $verified->sizeBytes) {
                throw new ArtifactUnavailable('Document restore target changed.');
            }
        } else {
            $blob = $this->artifacts->acquireLocked($verified);
        }
        $this->artifacts->referenceLocked($blob);

        return new StoredArtifact(
            artifactRef: $blob->id->value,
            filename: $staged->filename,
            mime: $staged->mime,
            sizeBytes: $blob->sizeBytes,
            sha256: $blob->hash->hex,
            detectedExtension: $staged->detectedExtension,
            metadata: $staged->metadata,
        );
    }

    #[Override]
    public function cleanupStaged(StagedArtifact $staged): void
    {
        $verified = $staged->attachment;
        if ($verified instanceof VerifiedArtifact) {
            $this->gc->cleanup($verified->reservation);
        }
    }

    private function resolveFilename(Task $task, ?string $filename): string
    {
        if (is_string($filename) && trim($filename) !== '') {
            return trim($filename);
        }

        if (is_string($task->expected_filename) && trim($task->expected_filename) !== '') {
            return trim($task->expected_filename);
        }

        return match ($task->consumer_key) {
            TaskKind::ListingCsv->consumerKey() => 'listing.csv',
            TaskKind::DetailPart->consumerKey() => 'detail-part.html',
            default => 'document',
        };
    }

    private function appendTextCharsetIfApplicable(Task $task, string $detectedMime, ?string $httpMime): string
    {
        if (! in_array($task->consumer_key, [TaskKind::ListingCsv->consumerKey(), TaskKind::DetailPart->consumerKey()], true)) {
            return $detectedMime;
        }

        if ($httpMime !== null && preg_match('/\bcharset\s*=\s*["\']?([a-zA-Z0-9_.:-]{1,32})["\']?/i', $httpMime, $charset) === 1) {
            return $detectedMime.'; charset='.$charset[1];
        }

        return $detectedMime;
    }
}
