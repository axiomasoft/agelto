<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Document\Storage\VerifiedStoredArtifact;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Manual imports and retained format tools publish verified immutable metadata through the same blob gate. */
final readonly class StoredDocumentWriter
{
    public function __construct(
        private StorageCapacityRepository $capacity,
        private ArtifactRepository $artifacts,
        private DocumentVersionRepository $versions,
        private ProcessTransaction $transactions,
        private DocumentRepresentationRepository $representations,
    ) {}

    /** @param array<string,mixed> $attributes */
    public function version(array $attributes): DocumentVersion
    {
        $documentId = $attributes['document_id'] ?? null;
        $filename = $attributes['filename'] ?? null;
        $mime = $attributes['mime'] ?? null;
        if (! is_int($documentId) || ! is_string($filename) || ! is_string($mime)) {
            throw new \InvalidArgumentException('Typed document id, filename and MIME are required.');
        }
        $inputDisk = is_string($attributes['disk'] ?? null) ? $attributes['disk'] : '';
        $inputPath = is_string($attributes['storage_path'] ?? null) ? $attributes['storage_path'] : '';
        $verified = $this->verify($attributes);
        $blob = $verified->blob;
        $parent = $attributes['parent_version_id'] ?? null;
        $path = $attributes['archive_entry_path'] ?? null;
        if (($parent !== null && ! is_int($parent)) || ($path !== null && ! is_string($path))) {
            throw new \InvalidArgumentException('Invalid archive lineage.');
        }
        $ordinal = $parent === null ? null : ($attributes['child_ordinal'] ?? null);
        if ($ordinal !== null && ! is_int($ordinal)) {
            throw new \InvalidArgumentException('Explicit archive ordinal required.');
        }
        $metadata = new SourceDocumentMetadata($filename, $mime, parentVersionId: $parent,
            normalizedEntryPath: $path, childOrdinal: $ordinal);
        /** @var array{int,BlobReference} $committed */
        $committed = $this->transactions->run(function () use ($blob, $verified, $documentId, $metadata): array {
            $this->capacity->lockDomains([$blob->domainId]);
            DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$documentId]);
            $stored = $this->artifacts->adoptStoredLocked($verified);

            return [$this->versions->observeBlobLocked($this->versions->head($documentId), $stored, $metadata)->id, $stored];
        });
        [$id, $stored] = $committed;
        $this->cleanupUnreferencedDuplicate($inputDisk, $inputPath, $stored);

        return DocumentVersion::query()->findOrFail($id);
    }

    /** @param array<string,mixed> $attributes */
    public function archiveEntry(
        Document $parent,
        DocumentVersion $parentVersion,
        string $entryPath,
        int $ordinal,
        array $attributes,
        ?VerifiedArtifact $upload = null,
        ?ArchiveBudget $rootBudget = null,
    ): DocumentVersion {
        $inputDisk = is_string($attributes['disk'] ?? null) ? $attributes['disk'] : '';
        $inputPath = is_string($attributes['storage_path'] ?? null) ? $attributes['storage_path'] : '';
        $verified = $upload ?? $this->verify($attributes);
        $domain = $verified instanceof VerifiedArtifact ? $verified->reservation->domainId : $verified->blob->domainId;
        $entrySizeBytes = $verified instanceof VerifiedArtifact ? $verified->sizeBytes : $verified->blob->sizeBytes;
        $duplicate = $upload === null ? null : $this->verifiedArchiveDuplicate($upload);
        $filename = $attributes['filename'] ?? null;
        $mime = $attributes['mime'] ?? null;
        if (! is_string($filename) || ! is_string($mime) || $parentVersion->document_id !== $parent->id) {
            throw new \InvalidArgumentException('Archive parent/metadata mismatch.');
        }
        $detectedExtension = is_string($attributes['detected_extension'] ?? null) && $attributes['detected_extension'] !== ''
            ? $attributes['detected_extension']
            : DocumentExtensionDetector::fromContent($mime, filename: $filename);
        $metadata = new SourceDocumentMetadata(
            filename: $filename,
            mime: $mime,
            parentVersionId: $parentVersion->id,
            normalizedEntryPath: $entryPath,
            childOrdinal: $ordinal,
            detectedExtension: $detectedExtension,
        );
        $rootVersionId = $rootBudget !== null ? ArchiveWorkspaceHelper::rootVersionId($parentVersion) : null;
        /** @var array{int,BlobReference} $committed */
        $committed = $this->transactions->run(function () use ($parent, $parentVersion, $entryPath, $verified, $metadata, $domain, $duplicate, $detectedExtension, $filename, $rootBudget, $rootVersionId, $entrySizeBytes): array {
            $this->capacity->lockDomains([$domain]);
            if ($rootVersionId !== null) {
                DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$rootVersionId]);
            }
            $parentRow = LedgerRow::one(
                'SELECT id, procurement_id, platform_id, current_version_id, removed_at FROM prc_documents WHERE id=? FOR UPDATE',
                [$parent->id],
            );
            if ($parentRow === null
                || $parentRow->nullableString('removed_at') !== null
                || $parentRow->nullableInt('current_version_id') !== $parentVersion->id
                || ! DB::table('prc_document_versions')->where('id', $parentVersion->id)->where('document_id', $parent->id)->exists()) {
                throw new DocumentHeadChanged('Archive parent mapping changed.');
            }
            if ($rootVersionId !== null) {
                $alreadyCommitted = LedgerRow::one(
                    'SELECT id FROM prc_document_versions WHERE parent_version_id=? AND normalized_entry_path=?',
                    [$parentVersion->id, $entryPath],
                ) !== null;
                if (! $alreadyCommitted) {
                    $reservedRow = LedgerRow::one(
                        'SELECT reserved_bytes FROM prc_archive_entry_reservations WHERE parent_version_id=? AND is_directory=false AND member_key=?',
                        [$parentVersion->id, $entryPath],
                    );
                    [$usedEntries, $usedBytes] = ArchiveWorkspaceHelper::treeUsage($rootVersionId);
                    $deltaEntries = $reservedRow !== null ? 0 : 1;
                    $deltaBytes = $reservedRow !== null ? max(0, $entrySizeBytes - $reservedRow->int('reserved_bytes')) : $entrySizeBytes;
                    if ($usedEntries + $deltaEntries > $rootBudget->maxEntries) {
                        throw new ArchiveValidationException('превышен лимит числа записей архива');
                    }
                    if ($usedBytes + $deltaBytes > $rootBudget->maxTotalBytes) {
                        throw new ArchiveValidationException('превышен суммарный размер архива');
                    }
                }
            }
            $childDepth = $parent->archive_depth + 1;
            $child = Document::query()->firstOrCreate([
                'procurement_id' => $parentRow->nullableInt('procurement_id'),
                'external_id' => $parentVersion->id.':'.$entryPath,
            ], [
                'platform_id' => $parentRow->int('platform_id'),
                'parent_document_id' => $parent->id,
                'archive_depth' => $childDepth,
                'title' => basename($entryPath),
                'extension' => $detectedExtension ?? DocumentExtensionDetector::fromName($filename, $entryPath),
                'status' => DocumentStatus::Downloaded,
            ]);
            // Parent lock serializes the identity even for NULL procurement_id; child+version commit together.
            $childRow = LedgerRow::one('SELECT id, parent_document_id, removed_at FROM prc_documents WHERE id=? FOR UPDATE', [$child->id])
                ?? throw new \LogicException('Missing archive child document.');
            if ($childRow->nullableInt('parent_document_id') === null) {
                DB::update(
                    'UPDATE prc_documents SET parent_document_id=?, archive_depth=? WHERE id=?',
                    [$parent->id, $childDepth, $child->id],
                );
            }
            $membershipRows = LedgerRow::all(
                'SELECT procurement_id, removed_at FROM prc_procurement_documents WHERE document_id = ? ORDER BY procurement_id FOR SHARE',
                [$parent->id],
            );
            $activeProcurementIds = [];
            foreach ($membershipRows as $membership) {
                if ($membership->nullableString('removed_at') === null) {
                    $activeProcurementIds[] = $membership->int('procurement_id');
                }
            }
            if ($membershipRows === [] && $parentRow->nullableInt('procurement_id') !== null) {
                $activeProcurementIds[] = $parentRow->int('procurement_id');
            }
            if ($childRow->nullableString('removed_at') === null) {
                foreach ($activeProcurementIds as $procurementId) {
                    DB::insert(
                        'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
                         VALUES (?, ?, clock_timestamp(), NULL)
                         ON CONFLICT (procurement_id, document_id)
                         DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
                         WHERE prc_procurement_documents.removed_at IS NOT NULL',
                        [$procurementId, $child->id],
                    );
                }
            }
            if ($verified instanceof VerifiedArtifact) {
                $this->capacity->assertStoredUploadLease($verified->reservation);
                $stored = $this->artifacts->acquireLocked($verified);
                if ($duplicate !== null && $stored->id != $verified->reservation->id && $stored != $duplicate) {
                    throw new ArtifactUnavailable('Canonical archive entry changed during publication.');
                }
            } else {
                $stored = $this->artifacts->adoptStoredLocked($verified);
            }

            return [$this->versions->observeBlobLocked($this->versions->head($child->id), $stored, $metadata)->id, $stored];
        });
        [$id, $stored] = $committed;
        if ($upload === null) {
            $this->cleanupUnreferencedDuplicate($inputDisk, $inputPath, $stored);
        }

        return DocumentVersion::query()->findOrFail($id);
    }

    private function verifiedArchiveDuplicate(VerifiedArtifact $upload): ?BlobReference
    {
        $reservation = $upload->reservation;
        $existing = $this->artifacts->storedReferenceByHash(domain: $reservation->domainId, hash: $upload->hash);
        if ($existing !== null && ($existing->disk !== $reservation->disk
            || $this->digestObject(disk: $existing->disk, path: $existing->objectKey) !== [$upload->hash->hex, $upload->sizeBytes])) {
            throw new ArtifactUnavailable('Canonical deduplicated object is unavailable.');
        }

        return $existing;
    }

    /** @param array<string,mixed> $attributes */
    public function representation(
        DocumentVersion $version,
        RepresentationKind $kind,
        array $attributes,
        ?VerifiedArtifact $upload = null,
    ): DocumentRepresentation {
        $inputDisk = is_string($attributes['disk'] ?? null) ? $attributes['disk'] : '';
        $inputPath = is_string($attributes['storage_path'] ?? null) ? $attributes['storage_path'] : '';
        $verified = $upload ?? $this->verify($attributes);
        $domain = $verified instanceof VerifiedArtifact ? $verified->reservation->domainId : $verified->blob->domainId;
        $duplicate = $upload === null ? null : $this->verifiedArchiveDuplicate($upload);
        $meta = $attributes['meta'] ?? [];
        if (! is_array($meta)) {
            throw new \InvalidArgumentException('Representation metadata must be an object.');
        }
        $tool = $meta['tool'] ?? 'stored-format';
        $toolVersion = $meta['tool_version'] ?? '1';
        $pages = $attributes['page_count'] ?? 1;
        if (! is_string($tool) || ! is_string($toolVersion) || ! is_int($pages)) {
            throw new \InvalidArgumentException('Typed tool metadata and page count required.');
        }
        $recipe = new ContentHash(hex: hash('sha256', json_encode([$tool, $toolVersion, $meta], JSON_THROW_ON_ERROR)));
        $metadata = [
            'page_count' => ($attributes['page_count'] ?? null) === null ? null : $pages,
            'token_estimate' => $attributes['token_estimate'] ?? null,
            'mime' => $attributes['mime'] ?? null,
            'meta' => $meta,
        ];
        /** @var array{int,BlobReference} $committed */
        $committed = $this->transactions->run(function () use ($version, $kind, $metadata, $domain, $verified, $duplicate, $recipe, $toolVersion, $pages): array {
            $this->capacity->lockDomains([$domain]);
            DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$version->document_id]);
            DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$version->id]);
            if ($verified instanceof VerifiedArtifact) {
                $this->capacity->assertStoredUploadLease($verified->reservation);
                $stored = $this->artifacts->acquireLocked($verified);
                if ($duplicate !== null && $stored->id != $verified->reservation->id && $stored != $duplicate) {
                    throw new ArtifactUnavailable('Canonical representation blob changed during publication.');
                }
            } else {
                $stored = $this->artifacts->adoptStoredLocked($verified);
            }
            $id = $this->representations->storeImportedLocked(
                versionId: $version->id,
                blob: $stored,
                recipe: $recipe,
                kind: $kind,
                toolVersion: $toolVersion,
                pages: $pages,
                metadata: $metadata,
            );

            return [$id, $stored];
        });
        [$id, $stored] = $committed;
        if ($upload === null) {
            $this->cleanupUnreferencedDuplicate($inputDisk, $inputPath, $stored);
        }

        return DocumentRepresentation::query()->findOrFail($id);
    }

    /** @param array<string,mixed> $attributes */
    private function verify(array $attributes): VerifiedStoredArtifact
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Stored object verification must run outside database transactions.');
        }
        $disk = $attributes['disk'] ?? null;
        $path = $attributes['storage_path'] ?? null;
        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            throw new \InvalidArgumentException('Explicit disk and immutable object key are required.');
        }
        [$hex, $size] = $this->digestObject($disk, $path);
        if (($attributes['content_hash'] ?? $hex) !== $hex || ($attributes['size_bytes'] ?? $size) !== $size) {
            throw new ArtifactUnavailable('Stored object hash or size mismatch.');
        }
        $domain = $this->capacity->provisionImportDomain($disk);
        $hash = new ContentHash(hex: $hex);
        $existing = $this->artifacts->storedReferenceAt(disk: $disk, objectKey: $path);
        if ($existing === null) {
            $existing = $this->artifacts->storedReferenceByHash(domain: $domain, hash: $hash);
            if ($existing !== null) {
                // Different sources/recipes can produce identical bytes under different immutable keys.
                // Verify the winning object outside locks before reusing its exact reference.
                if ($existing->disk !== $disk || $this->digestObject($disk, $existing->objectKey) !== [$hex, $size]) {
                    throw new ArtifactUnavailable('Canonical deduplicated object is unavailable.');
                }
            }
        }
        if ($existing !== null) {
            if ($existing->hash != $hash || $existing->sizeBytes !== $size) {
                throw new ArtifactUnavailable('Stored object metadata changed.');
            }

            return new VerifiedStoredArtifact(blob: $existing, catalogued: true);
        }

        return new VerifiedStoredArtifact(
            blob: new BlobReference(
                id: new ProcessUuid(value: (string) Str::uuid()),
                domainId: $domain,
                hash: $hash,
                disk: $disk,
                objectKey: $path,
                sizeBytes: $size,
            ),
            catalogued: false,
        );
    }

    /** @return array{string,int} */
    private function digestObject(string $disk, string $path): array
    {
        $maxBytes = config()->integer('documents.download.max_bytes');
        $filesystem = Storage::disk($disk);
        if ($filesystem instanceof AwsS3V3Adapter && ($filesystem->getConfig()['stream_reads'] ?? false) !== true) {
            // Avoid buffering the whole HTTP response before the bounded read can stop it.
            $filesystem = Storage::build([...$filesystem->getConfig(), 'stream_reads' => true]);
        }
        $stream = $filesystem->readStream($path);
        if (! is_resource($stream)) {
            throw new ArtifactUnavailable('Stored object stream unavailable.');
        }
        try {
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, max(1, min(8192, $maxBytes - $size + 1)));
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new ArtifactUnavailable('Stored object stream read failed.');
                }
                $size += strlen($chunk);
                if ($size > $maxBytes) {
                    throw new ArtifactUnavailable('Stored object exceeds the document byte ceiling.');
                }
                hash_update($hash, $chunk);
            }

            return [hash_final($hash), $size];
        } finally {
            fclose($stream);
        }
    }

    private function cleanupUnreferencedDuplicate(string $inputDisk, string $inputPath, BlobReference $stored): void
    {
        if (DB::transactionLevel() !== 0 || $inputDisk === '' || $inputPath === '') {
            return;
        }
        if ($inputDisk === $stored->disk && $inputPath === $stored->objectKey) {
            return;
        }
        if ($this->artifacts->isCatalogued(disk: $inputDisk, objectKey: $inputPath)) {
            return;
        }
        try {
            Storage::disk($inputDisk)->delete($inputPath);
        } catch (\Throwable) {
            // Best-effort cleanup of unreferenced duplicate object outside transaction.
        }
    }
}
