<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\RestoreAuthorization;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Exceptions\Procurement\Document\ManualRestoreSuperseded;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use Aws\CommandInterface;
use Aws\Middleware;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToReadFile;

/** Platform-free bounded immutable uploads. An uncertain write never releases its reservation. */
final readonly class BlobStore
{
    private const int PREFIX_BYTES = 8192;

    public function __construct(private StorageCapacityRepository $capacity, private ArtifactGarbageCollector $gc,
        private PrepareWorkspace $workspace, private ArtifactRepairRepository $artifacts) {}

    /**
     * @param  resource  $source
     */
    public function put(StorageReservationRequest|StoredBlobUpload $reservation, $source, ?StorageReservationRequest $temporary = null, ?ExecutionContext $execution = null, bool $cleanupTemporary = true): VerifiedArtifact
    {
        TransactionGuard::forbidActive('Object I/O');
        if (! is_resource($source) || get_resource_type($source) !== 'stream') {
            throw new \InvalidArgumentException('Expected a readable stream.');
        }
        if ($reservation instanceof StoredBlobUpload) {
            return $this->putStored($reservation, $source);
        }
        if ($temporary === null || $temporary->domainId == $reservation->domainId || $temporary->byteUpperBound < $reservation->byteUpperBound
            || ! Storage::disk($temporary->disk)->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new \InvalidArgumentException('Upload spool needs a separate local temporary capacity reservation.');
        }
        $prepareSpool = $temporary->phase === StoragePhase::Prepare;
        $workspace = $prepareSpool ? $this->workspace->open($temporary) : null;
        $temporaryWriterRecorded = false;
        $temporaryWriting = false;
        $spool = null;
        try {
            if (! $prepareSpool) {
                $this->workspace->beginFileWrite($temporary);
                $temporaryWriterRecorded = true;
                $temporaryWriting = true;
            }
            [$size, $expected] = $this->spoolSource($source, $reservation, $temporary, $workspace, $execution, $spool);
            $this->uploadSpooledObject($reservation, $spool, $size, $execution);

            return $this->verify($reservation, $expected, $size, $execution);
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
            if ($prepareSpool) {
                if ($cleanupTemporary) {
                    $this->cleanupQuietly(fn () => $this->workspace->finish($temporary));
                }
            } else {
                if ($temporaryWriting) {
                    $this->cleanupQuietly(fn () => $this->capacity->finishWrite($temporary));
                }
                if ($temporaryWriterRecorded) {
                    $this->cleanupQuietly(fn () => $this->workspace->clearFileWriter($temporary));
                }
                if ($cleanupTemporary) {
                    $this->cleanupQuietly(function () use ($temporaryWriterRecorded, $temporary): void {
                        if ($temporaryWriterRecorded) {
                            $this->gc->cleanup($temporary);
                        } else {
                            $this->workspace->cleanupUnclaimedFileWrite($temporary);
                        }
                    });
                }
            }
        }
    }

    /**
     * @param  resource  $source
     * @param  resource|null  $spool
     *
     * @param-out resource  $spool
     *
     * @return array{0: int, 1: ContentHash}
     */
    private function spoolSource(
        $source,
        StorageReservationRequest $reservation,
        StorageReservationRequest $temporary,
        ?string $workspace,
        ?ExecutionContext $execution,
        mixed &$spool,
    ): array {
        $tmpDisk = Storage::disk($temporary->disk);
        if (! $tmpDisk->makeDirectory(dirname($temporary->objectKey()))) {
            throw new ArtifactUnavailable('Temporary directory unavailable.');
        }
        $opened = fopen($workspace === null ? $tmpDisk->path($temporary->objectKey()) : $workspace.'/spool', 'x+b');
        if ($opened === false) {
            throw new ArtifactUnavailable('Temporary storage unavailable.');
        }
        $spool = $opened;
        try {
            $hashed = BoundedStreamHasher::process(
                source: $source,
                maxBytes: $reservation->byteUpperBound,
                sink: $spool,
                chunkSize: 8192,
                hash: true,
                capReadLength: true,
                onTick: $execution === null ? null : static fn () => $execution->tick(),
            );
        } catch (BoundedStreamException $exception) {
            throw match ($exception->reason) {
                BoundedStreamException::REASON_READ => new ArtifactUnavailable('Source stream failed.', previous: $exception),
                BoundedStreamException::REASON_OVERFLOW => new ArtifactUnavailable('Stream exceeds its reserved byte ceiling.', previous: $exception),
                default => new ArtifactUnavailable('Temporary storage write failed.', previous: $exception),
            };
        }

        return [$hashed->bytes, new ContentHash($hashed->sha256)];
    }

    /** @param resource $spool */
    private function uploadSpooledObject(
        StorageReservationRequest $reservation,
        $spool,
        int $size,
        ?ExecutionContext $execution,
    ): void {
        $disk = Storage::disk($reservation->disk);
        $remote = ! $disk->getAdapter() instanceof LocalFilesystemAdapter
            && config("filesystems.disks.{$reservation->disk}.driver") === 's3';
        if ($remote && $reservation->attemptId === null) {
            throw new ArtifactUnavailable('Remote upload requires a work attempt.');
        }
        $putStarted = false;
        $confirmed = false;
        $writerRecorded = false;
        $writing = false;
        $execution?->tick();
        try {
            $this->workspace->beginFileWrite($reservation);
            $writerRecorded = true;
            $writing = true;
            try {
                if ($disk->exists($reservation->objectKey())) {
                    throw new ArtifactUnavailable('Immutable upload key already exists.');
                }
                if (! rewind($spool)) {
                    throw new ArtifactUnavailable('Temporary upload stream cannot be rewound.');
                }
                $execution?->tick();
                $options = $remote ? $this->remoteWriteOptions($reservation->disk, $reservation, $spool, $size) : [];
                $putStarted = true;
                $confirmed = $remote
                    ? $disk->put($reservation->objectKey(), $spool, $options)
                    : $disk->put($reservation->objectKey(), $spool);
            } catch (FilesystemException $failure) {
                throw new ArtifactUnavailable('Object write failed.', previous: $failure);
            }
            if (! $confirmed) {
                throw new ArtifactUnavailable('Object write unconfirmed.');
            }
        } finally {
            // A failed remote response can leave a request in flight after the caller exits.
            if (! $remote) {
                if ($writing) {
                    $this->cleanupQuietly(fn () => $this->capacity->finishWrite($reservation));
                }
                if ($writerRecorded) {
                    $this->cleanupQuietly(fn () => $this->workspace->clearFileWriter($reservation));
                }
            } elseif ($writing && (! $putStarted || $confirmed)) {
                // Reconciliation may already have acknowledged this stopped writer.
                $this->cleanupQuietly(fn () => $this->capacity->finishStoppedWrite($reservation));
            }
        }

        if ($remote) {
            $this->artifacts->assertRemoteWriter($reservation);
        }
    }

    /** @param resource $source */
    private function putStored(StoredBlobUpload $upload, $source): VerifiedArtifact
    {
        $reservation = $upload->reservation;
        $disk = Storage::disk($reservation->disk);
        $key = $reservation->objectKey();
        $remote = ! $disk->getAdapter() instanceof LocalFilesystemAdapter;
        if ($remote && config("filesystems.disks.{$reservation->disk}.driver") !== 's3') {
            throw new ArtifactUnavailable('Stored upload requires a local or S3 disk.');
        }
        if ($upload->sizeBytes < 0 || $upload->sizeBytes > $reservation->byteUpperBound
            || (fstat($source)['size'] ?? null) !== $upload->sizeBytes || ! rewind($source)) {
            throw new ArtifactUnavailable('Stored upload requires a seekable stream of the verified size.');
        }
        $this->capacity->assertStoredUploadLease($reservation);
        $options = $remote ? $this->remoteWriteOptions(
            disk: $reservation->disk, writer: $reservation, source: $source, size: $upload->sizeBytes, storedUpload: true,
        ) : [];

        $writeClaimAcquired = false;
        $writerRecorded = false;
        $started = false;
        $confirmed = false;
        try {
            if ($remote) {
                $this->capacity->beginWrite($reservation);
                $writeClaimAcquired = true;
            } else {
                $this->workspace->beginStoredFileWrite($reservation);
                $writeClaimAcquired = true;
                $writerRecorded = true;
            }
            $this->capacity->assertStoredUploadLease($reservation);
            $started = true;
            try {
                $confirmed = $remote ? $disk->put(path: $key, contents: $source, options: $options) : $disk->put(path: $key, contents: $source);
            } catch (FilesystemException $failure) {
                throw new ArtifactUnavailable("Не удалось сохранить запись архива в object storage: {$key}", previous: $failure);
            }
        } finally {
            if ($writeClaimAcquired && (! $remote || ! $started || $confirmed)) {
                $this->cleanupQuietly(fn () => $this->capacity->finishStoppedWrite($reservation));
            }
            if (! $remote && $writerRecorded) {
                $this->cleanupQuietly(fn () => $this->workspace->clearFileWriter($reservation));
            }
        }
        if (! $confirmed) {
            throw new ArtifactUnavailable("Не удалось сохранить запись архива в object storage: {$key}");
        }
        $this->capacity->assertStoredUploadLease($reservation);
        if (! $this->matchesBlob(disk: $disk, key: $key, expectedHash: $upload->hash, expectedSize: $upload->sizeBytes, execution: null)) {
            throw new ArtifactUnavailable("Object storage вернул неполную или другую запись архива: {$key}");
        }

        return new VerifiedArtifact(reservation: $reservation, hash: $upload->hash, sizeBytes: $upload->sizeBytes);
    }

    /**
     * Потоково проверяет размер и SHA-256 каталогизированного блоба и возвращает его первые 8 KiB.
     *
     * @param  (\Closure(string): void)|null  $observe
     */
    public function verifyBlobReference(BlobReference $blob, ?ExecutionContext $execution = null, ?\Closure $observe = null): string
    {
        TransactionGuard::forbidActive('Object I/O');
        $prefix = '';
        foreach ($this->cataloguedChunks($blob, self::PREFIX_BYTES, $execution) as $chunk) {
            $observe?->__invoke($chunk);
            if (strlen($prefix) < self::PREFIX_BYTES) {
                $prefix .= substr($chunk, 0, self::PREFIX_BYTES - strlen($prefix));
            }
        }

        return $prefix;
    }

    /** Полное чтение с проверкой допустимого размера до обращения к хранилищу. */
    public function readVerifiedBytes(BlobReference $blob, int $maxBytes, ?ExecutionContext $execution = null): string
    {
        TransactionGuard::forbidActive('Object I/O');
        if ($maxBytes < 1 || $blob->sizeBytes > $maxBytes) {
            throw new BlobIntegrityMismatchException('Pre-catalogued blob exceeds allowed byte ceiling.');
        }

        $buffer = '';
        foreach ($this->cataloguedChunks($blob, 65536, $execution) as $chunk) {
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * Оба потребителя дочитывают объект до сверки размера и SHA-256. Ошибки наблюдателя
     * остаются у вызывающего кода и не классифицируются как сбой чтения объекта.
     *
     * @param  int<1, max>  $chunkSize
     * @return \Generator<int, non-empty-string, void, void>
     */
    private function cataloguedChunks(BlobReference $blob, int $chunkSize, ?ExecutionContext $execution): \Generator
    {
        $disk = $this->streamingReader(Storage::disk($blob->disk));
        try {
            if (! $disk->exists($blob->objectKey)) {
                throw new ArtifactUnavailable('Pre-catalogued blob object missing.');
            }
            $stream = $disk->readStream($blob->objectKey);
        } catch (FilesystemException $failure) {
            throw new ArtifactUnavailable('Pre-catalogued blob stream unavailable.', previous: $failure);
        }
        if (! is_resource($stream)) {
            throw new ArtifactUnavailable('Pre-catalogued blob stream unavailable.');
        }

        try {
            $hashed = yield from BoundedStreamHasher::chunks(
                source: $stream,
                maxBytes: $blob->sizeBytes,
                chunkSize: $chunkSize,
                capReadLength: true,
                onTick: $execution === null ? null : $execution->tick(...),
            );
            if ($hashed->bytes !== $blob->sizeBytes) {
                throw new BlobIntegrityMismatchException('Pre-catalogued blob size mismatch (truncated object).');
            }
            if (! hash_equals($blob->hash->hex, $hashed->sha256)) {
                throw new BlobIntegrityMismatchException('Pre-catalogued blob SHA-256 mismatch.');
            }
        } catch (BoundedStreamException $exception) {
            throw match ($exception->reason) {
                BoundedStreamException::REASON_OVERFLOW => new BlobIntegrityMismatchException('Pre-catalogued blob exceeds recorded size.', previous: $exception),
                default => new ArtifactUnavailable('Pre-catalogued blob read failed.', previous: $exception),
            };
        } finally {
            fclose($stream);
        }
    }

    /**
     * Single-pass verified stream copy from a staged artifact directly into a caller-provided sink.
     *
     * @param  resource  $sink
     */
    public function streamVerified(
        StorageReservationRequest $reservation,
        ContentHash $expected,
        int $size,
        mixed $sink,
        ?ExecutionContext $execution = null,
    ): void {
        TransactionGuard::forbidActive('Object I/O');
        if (! is_resource($sink) || get_resource_type($sink) !== 'stream') {
            throw new \InvalidArgumentException('Expected a writable sink stream.');
        }
        $this->capacity->assertStaged($reservation);
        $reader = $this->streamingReader(Storage::disk($reservation->disk));
        try {
            $stream = $reader->readStream($reservation->objectKey());
        } catch (UnableToReadFile|FilesystemException $failure) {
            throw new ArtifactUnavailable('Prepared batch changed or became unavailable during assembly.', previous: $failure);
        }
        if (! is_resource($stream)) {
            throw new ArtifactUnavailable('Prepared batch changed or became unavailable during assembly.');
        }
        try {
            $hashed = BoundedStreamHasher::process(
                source: $stream,
                maxBytes: min($reservation->byteUpperBound, $size),
                sink: $sink,
                chunkSize: 65536,
                hash: true,
                capReadLength: true,
                onTick: $execution === null ? null : static fn () => $execution->tick(),
            );
            if ($hashed->bytes !== $size || $hashed->sha256 !== $expected->hex) {
                throw new ArtifactUnavailable('Prepared batch changed or became unavailable during assembly.');
            }
        } catch (BoundedStreamException $exception) {
            throw new ArtifactUnavailable('Prepared batch changed or became unavailable during assembly.', previous: $exception);
        } finally {
            fclose($stream);
        }
    }

    public function verify(StorageReservationRequest $reservation, ContentHash $expected, int $size, ?ExecutionContext $execution = null): VerifiedArtifact
    {
        TransactionGuard::forbidActive('Object I/O');
        $this->capacity->assertStaged($reservation);
        try {
            $stream = $this->streamingReader(Storage::disk($reservation->disk))->readStream($reservation->objectKey());
        } catch (FilesystemException $failure) {
            throw new ArtifactUnavailable('Immutable object unavailable.', previous: $failure);
        }
        if (! is_resource($stream)) {
            throw new ArtifactUnavailable('Immutable object unavailable.');
        }
        try {
            $hashed = BoundedStreamHasher::process(
                source: $stream,
                maxBytes: min($reservation->byteUpperBound, $size),
                chunkSize: 8192,
                capReadLength: true,
                onTick: $execution === null ? null : static fn () => $execution->tick(),
            );
            if ($hashed->bytes !== $size || $hashed->sha256 !== $expected->hex) {
                throw new ArtifactUnavailable('Immutable object verification failed.');
            }

            return new VerifiedArtifact($reservation, $expected, $size);
        } catch (BoundedStreamException $exception) {
            throw match ($exception->reason) {
                BoundedStreamException::REASON_OVERFLOW => new ArtifactUnavailable(
                    $size < $reservation->byteUpperBound ? 'Immutable object verification failed.' : 'Stored object exceeds reservation.',
                    previous: $exception,
                ),
                default => new ArtifactUnavailable('Object verification read failed.', previous: $exception),
            };
        } finally {
            fclose($stream);
        }
    }

    /** Verify the original target outside DB locks, including a change of download transport. */
    public function verifyDesktopUpload(VerifiedArtifact $artifact, ?ProcessUuid $workId, ?int $generation = null): ?BlobReference
    {
        $restore = $workId === null ? null : ArtifactRepairRepository::restoreAuthorization($workId, $generation);
        $this->verifyExisting($artifact, storedUpload: true, restore: $restore);

        return $restore !== null && $restore->blob->hash == $artifact->hash && $restore->blob->domainId != $artifact->reservation->domainId
            ? $restore->blob : null;
    }

    /** Verify/repair a deduplicated object's immutable bytes before the DB-only ref acquisition gate. */
    public function verifyExisting(
        VerifiedArtifact $artifact,
        ?ExecutionContext $execution = null,
        bool $storedUpload = false,
        ?RestoreAuthorization $restore = null,
    ): void {
        TransactionGuard::forbidActive('Object I/O');
        if ($restore !== null && $restore->blob->hash != $artifact->hash) {
            // Different bytes are a new revision. They must not be written to the old canonical key.
            $restore = null;
        }
        $restoreTarget = $restore?->blob;
        $domain = $restoreTarget->domainId ?? $artifact->reservation->domainId;
        $row = $this->artifacts->findByHash($domain, $artifact->hash);
        if ($row === null) {
            if ($restoreTarget !== null) {
                throw new ArtifactUnavailable('Restore target disappeared.');
            }

            return;
        }
        $evicted = $row->nullableString('evicted_at') !== null;
        $pending = ! $evicted && $row->nullableString('deletion_marked_at') !== null;
        if ($pending && $row->bool('linked')) {
            throw new ArtifactUnavailable('Blob deletion is not confirmed.');
        }
        $key = $row->string('object_key');
        $blob = new BlobReference(new ProcessUuid($row->string('id')), $domain,
            $artifact->hash, $row->string('disk'), $key, $row->int('size_bytes'));
        if ($blob->sizeBytes !== $artifact->sizeBytes || ($restoreTarget !== null && $restoreTarget != $blob)) {
            throw new ArtifactUnavailable('Restore target identity mismatch.');
        }
        $disk = Storage::disk($blob->disk);
        if (! $evicted && $this->matches($disk, $key, $artifact, $execution)) {
            return;
        }
        // An orphan marked by GC can only pass read-only verification. acquireLocked fences the reference.
        if ($pending) {
            throw new ArtifactUnavailable('Blob deletion is not confirmed.');
        }
        $remote = ! $disk->getAdapter() instanceof LocalFilesystemAdapter;
        if ($remote && config("filesystems.disks.{$blob->disk}.driver") !== 's3') {
            throw new ArtifactUnavailable('Canonical repair requires a local or S3 disk.');
        }
        try {
            $source = $this->streamingReader(Storage::disk($artifact->reservation->disk))->readStream($artifact->reservation->objectKey());
        } catch (FilesystemException $failure) {
            throw new ArtifactUnavailable('Verified repair source unavailable.', previous: $failure);
        }
        if (! is_resource($source)) {
            throw new ArtifactUnavailable('Verified repair source unavailable.');
        }
        $verified = false;
        $repairClaimed = false;
        $localWriterRecorded = false;
        $isStoredUpload = $storedUpload || ($artifact->reservation->workId === null
            && $artifact->reservation->attemptId === null
            && $artifact->reservation->operationId === null
            && $artifact->reservation->phase === StoragePhase::Prepare);
        $spooled = null;
        $spoolPath = null;
        try {
            $execution?->tick();
            $uploadStream = $source;
            if ($remote) {
                $spoolPath = PipelineTemporaryFile::create(prefix: 's3_repair_', extension: 'bin');
                $spooled = fopen($spoolPath, 'w+b');
                if (! is_resource($spooled)) {
                    throw new ArtifactUnavailable('Unable to open local spool for S3 repair.');
                }
                $this->spoolRepair($source, $spooled, $artifact, $execution);
                $uploadStream = $spooled;
            }
            $options = $remote ? $this->remoteWriteOptions(
                disk: $blob->disk,
                writer: $artifact->reservation,
                source: $uploadStream,
                size: $artifact->sizeBytes,
                storedUpload: $isStoredUpload,
            ) : [];
            // Acquire local repair flock()/.repair-owner BEFORE committing the DB writing claim so a crash
            // never leaves a writing claim without owner proof; take over confirmed-stopped partial repairs.
            if ($remote) {
                try {
                    $claim = $this->artifacts->beginRemoteRepair($blob, source: $artifact->reservation, storedUpload: $isStoredUpload, restore: $restore);
                } catch (ArtifactUnavailable $failure) {
                    $previous = $this->stoppedRemoteClaim($blob);
                    if ($previous === null) {
                        throw $failure;
                    }
                    $claim = $this->artifacts->beginRemoteRepair($blob, source: $artifact->reservation,
                        storedUpload: $isStoredUpload, stoppedClaim: $previous->string('repair_claimed_at'), restore: $restore);
                }
            } else {
                if (! $this->artifacts->exists($blob->id)) {
                    return;
                }
                $stoppedLocal = $this->workspace->repairWriterStopped($blob);
                $this->workspace->recordRepairWriter($blob);
                $localWriterRecorded = true;
                $claim = $this->artifacts->beginLocalRepair($blob, takeoverStopped: $stoppedLocal, restore: $restore);
            }
            if ($claim === null) {
                return;
            }
            $repairClaimed = true;
            if (! $remote) {
                $this->removeStoppedPart($disk, $key);
            }
            // A previous write may have completed before the catalogue transaction failed.
            if (! $evicted || ! $this->matches($disk, $key, $artifact, $execution)) {
                try {
                    $confirmed = $remote
                        ? $disk->put($key, $uploadStream, $options)
                        : $this->replaceLocalBlob($disk, $key, $source, $artifact, $execution);
                } catch (FilesystemException $failure) {
                    throw new ArtifactUnavailable('Immutable duplicate repair unconfirmed.', previous: $failure);
                }
                if (! $confirmed || ! $this->matches($disk, $key, $artifact, $execution)) {
                    throw new ArtifactUnavailable('Immutable duplicate repair unconfirmed.');
                }
            }
            $this->artifacts->finishVerifiedRepair($blob, $claim);
            $verified = true;
        } finally {
            if (is_resource($spooled)) {
                fclose($spooled);
            }
            if ($spoolPath !== null && is_file($spoolPath)) {
                @unlink($spoolPath);
            }
            fclose($source);
            if ($localWriterRecorded) {
                if ($repairClaimed && ! $verified) {
                    $this->workspace->releaseRepairLock($blob);
                } else {
                    $this->workspace->clearRepairWriter($blob);
                }
            }
        }
    }

    /**
     * @param  resource  $source
     * @param  resource  $sink
     */
    private function spoolRepair($source, $sink, VerifiedArtifact $artifact, ?ExecutionContext $execution): void
    {
        try {
            $hashed = BoundedStreamHasher::process(
                source: $source,
                maxBytes: $artifact->sizeBytes,
                sink: $sink,
                chunkSize: 65536,
                capReadLength: true,
                onTick: $execution === null ? null : static fn () => $execution->tick(),
            );
        } catch (BoundedStreamException $exception) {
            throw new ArtifactUnavailable('Repair source copy failed.', previous: $exception);
        }
        if ($hashed->bytes !== $artifact->sizeBytes || $hashed->sha256 !== $artifact->hash->hex
            || ! fflush($sink) || ! rewind($sink)) {
            throw new ArtifactUnavailable('Repair source verification failed.');
        }
    }

    /** The local repair lock covers the sibling file, including cleanup after a crash. */
    private function removeStoppedPart(Filesystem $disk, string $key): void
    {
        $path = $disk->path($key.'.repair-part');
        if ((is_file($path) || is_link($path)) && ! @unlink($path)) {
            throw new ArtifactUnavailable('Cannot remove interrupted local repair.');
        }
    }

    /** @param  resource  $source */
    private function replaceLocalBlob(Filesystem $disk, string $key, $source, VerifiedArtifact $artifact, ?ExecutionContext $execution): bool
    {
        // The local adapter uses rename within this directory. Readers see either complete file.
        $part = $key.'.repair-part';
        $path = $disk->path($part);
        $sink = @fopen($path, 'x+b');
        if ($sink === false) {
            throw new ArtifactUnavailable('Local repair temporary file unavailable.');
        }
        try {
            if (! chmod($path, 0600)) {
                throw new ArtifactUnavailable('Local repair temporary file permissions unavailable.');
            }
            $this->spoolRepair($source, $sink, $artifact, $execution);
            if (! $this->matches($disk, $part, $artifact, $execution)) {
                throw new ArtifactUnavailable('Local repair temporary file verification failed.');
            }

            try {
                return $disk->move($part, $key);
            } catch (FilesystemException $failure) {
                throw new ArtifactUnavailable('Local repair atomic move failed.', previous: $failure);
            }
        } finally {
            if (is_resource($sink)) {
                fclose($sink);
            }
            $this->cleanupQuietly(fn () => $this->removeStoppedPart($disk, $key));
        }
    }

    /** @param \Closure(): mixed $operation */
    private function cleanupQuietly(\Closure $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
        }
    }

    /**
     * @param  resource  $source
     * @return array{mup_threshold: int, before_upload: \Closure(CommandInterface): void}
     */
    private function remoteWriteOptions(string $disk, StorageReservationRequest $writer, $source, int $size, bool $storedUpload = false): array
    {
        $timeout = config("filesystems.disks.{$disk}.http.timeout");
        if ((! is_float($timeout) && ! is_int($timeout)) || ! is_finite($timeout) || $timeout <= 0) {
            throw new ArtifactUnavailable('Remote upload requires a finite HTTP timeout.');
        }
        if ((fstat($source)['size'] ?? null) !== $size) {
            throw new ArtifactUnavailable('Remote upload requires a stream of the verified size.');
        }
        $assertWriter = $storedUpload
            ? fn () => $this->capacity->assertStoredUploadLease($writer)
            : fn () => $this->artifacts->assertRemoteWriter($writer);
        $assertWriter();

        // Recovery waits for one request timeout after the lease. An unknown size, multipart
        // upload or SDK retry could extend writes past that window.
        return [
            'mup_threshold' => PHP_INT_MAX,
            'before_upload' => static function (CommandInterface $command) use ($assertWriter, $timeout): void {
                $command['@retries'] = 0;
                $httpOptions = $command['@http'];
                $command['@http'] = ['timeout' => $timeout] + (is_array($httpOptions) ? $httpOptions : []);
                $command->getHandlerList()->appendAttempt(Middleware::tap($assertWriter));
            },
        ];
    }

    private function stoppedRemoteClaim(BlobReference $blob): ?LedgerRow
    {
        $claim = $this->artifacts->remoteRepairClaim($blob);
        $claimedAt = $claim?->nullableString('repair_claimed_at');
        if ($claim === null || $claimedAt === null) {
            return null;
        }
        $attempt = $claim->nullableString('repair_attempt_id');
        $stopped = $attempt === null
            ? $this->workspace->remoteStoredRepairStopped($blob->disk, $claimedAt)
            : $this->workspace->remoteWriterStopped($blob->disk, new ProcessUuid($attempt));

        return $stopped ? $claim : null;
    }

    /** @param  (\Closure(): void)|null  $heartbeat */
    public function recoverStoppedRepair(BlobReference $blob, ?\Closure $heartbeat = null): bool
    {
        TransactionGuard::forbidActive('Object I/O');
        $heartbeat?->__invoke();
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter && config("filesystems.disks.{$blob->disk}.driver") === 's3') {
            $claim = $this->stoppedRemoteClaim($blob);
            $heartbeat?->__invoke();
            if ($claim === null) {
                return false;
            }
            $claimedAt = $claim->string('repair_claimed_at');
            if ($claim->nullableInt('repair_deletion_generation') === null) {
                // A normal repair retains the original durable charge, even on partial writes.
                return $this->artifacts->finishRemoteRepair($blob, claim: $claimedAt);
            }
            if (! $this->matchesBlob($disk, $blob->objectKey, $blob->hash, $blob->sizeBytes, null, $heartbeat)) {
                return false;
            }
            try {
                $this->artifacts->finishVerifiedRepair($blob, $claimedAt);
            } catch (ManualRestoreSuperseded) {
                return false;
            }

            return true;
        }
        if (! $this->workspace->repairWriterStopped($blob)) {
            return false;
        }
        $heartbeat?->__invoke();
        $this->workspace->acquireRepairLock($blob);
        try {
            $this->removeStoppedPart($disk, $blob->objectKey);
            if (! $this->matchesBlob($disk, $blob->objectKey, $blob->hash, $blob->sizeBytes, null, $heartbeat)) {
                $this->workspace->releaseRepairLock($blob);

                return false;
            }
            $heartbeat?->__invoke();
            $claim = $this->artifacts->remoteRepairClaim($blob)?->nullableString('repair_claimed_at');
            if ($claim === null) {
                $this->workspace->releaseRepairLock($blob);

                return false;
            }
            $this->artifacts->finishVerifiedRepair($blob, $claim);
        } catch (ManualRestoreSuperseded) {
            $this->workspace->releaseRepairLock($blob);

            return false;
        } catch (\Throwable $failure) {
            $this->workspace->releaseRepairLock($blob);

            throw $failure;
        }
        $heartbeat?->__invoke();
        $this->workspace->clearRepairWriter($blob);

        return true;
    }

    private function matches(Filesystem $disk, string $key, VerifiedArtifact $artifact, ?ExecutionContext $execution): bool
    {
        return $this->matchesBlob($disk, $key, $artifact->hash, $artifact->sizeBytes, $execution);
    }

    /** @param  (\Closure(): void)|null  $onTick */
    private function matchesBlob(
        Filesystem $disk,
        string $key,
        ContentHash $expectedHash,
        int $expectedSize,
        ?ExecutionContext $execution,
        ?\Closure $onTick = null,
    ): bool {
        $reader = $this->streamingReader($disk);
        try {
            if (! $reader->exists($key)) {
                return false;
            }
            try {
                $stream = $reader->readStream($key);
            } catch (UnableToReadFile) {
                $execution?->tick();
                $onTick?->__invoke();
                $stream = $reader->readStream($key);
            }
        } catch (FilesystemException $failure) {
            throw new ArtifactUnavailable('Immutable object read unavailable.', previous: $failure);
        }
        if (! is_resource($stream)) {
            throw new ArtifactUnavailable('Immutable object read unavailable.');
        }
        $tick = match (true) {
            $execution !== null && $onTick !== null => static function () use ($execution, $onTick): void {
                $execution->tick();
                $onTick();
            },
            $execution !== null => static fn () => $execution->tick(),
            default => $onTick,
        };
        try {
            $hashed = BoundedStreamHasher::process(
                source: $stream,
                maxBytes: $expectedSize,
                chunkSize: 8192,
                capReadLength: true,
                onTick: $tick,
            );

            return $hashed->bytes === $expectedSize && $hashed->sha256 === $expectedHash->hex;
        } catch (BoundedStreamException $exception) {
            if ($exception->reason === BoundedStreamException::REASON_OVERFLOW) {
                return false;
            }

            throw new ArtifactUnavailable('Immutable duplicate verification failed.', previous: $exception);
        } finally {
            fclose($stream);
        }
    }

    private function streamingReader(Filesystem $disk): Filesystem
    {
        if ($disk instanceof AwsS3V3Adapter && ($disk->getConfig()['stream_reads'] ?? false) !== true) {
            return Storage::build([...$disk->getConfig(), 'stream_reads' => true]);
        }

        return $disk;
    }
}
