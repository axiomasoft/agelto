<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Document;

use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\DocumentStoreRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\StoredDocumentWriter;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Storage\FileLocationResolver;
use App\Support\Files\MimeDetector;
use Illuminate\Support\Facades\DB;

final readonly class ExpandArchiveEntryAction
{
    public function __construct(
        private DocumentStoreRepository $documents,
        private FileLocationResolver $locations,
        private BlobStore $blobs,
        private StoredDocumentWriter $writer,
        private StorageCapacityRepository $capacity,
        private ArtifactGarbageCollector $gc,
    ) {}

    public function execute(
        Document $parent,
        DocumentVersion $parentVersion,
        string $entryPath,
        string $localPath,
        int $childOrdinal = 0,
        ?ArchiveBudget $rootBudget = null,
    ): DocumentVersion {
        $stream = is_file($localPath) ? @fopen($localPath, 'rb') : false;
        if (! is_resource($stream)) {
            throw new \RuntimeException("Не удалось прочитать извлечённую запись архива: {$entryPath}");
        }

        $reservation = null;
        try {
            $sizeBytes = fstat($stream)['size'] ?? null;
            $prefix = fread($stream, 8192);
            if ($sizeBytes === null || $prefix === false) {
                throw new \RuntimeException("Не удалось прочитать извлечённую запись архива: {$entryPath}");
            }

            $context = hash_init('sha256');
            hash_update($context, $prefix);
            $remainingBytes = hash_update_stream($context, $stream);

            if (strlen($prefix) + $remainingBytes !== $sizeBytes) {
                throw new \RuntimeException("Не удалось прочитать запись архива целиком: {$entryPath}");
            }

            $hash = new ContentHash(hex: hash_final($context));
            $mime = MimeDetector::of($prefix);
            $detectedExtension = DocumentExtensionDetector::fromContent(
                mime: $mime,
                contentHead: $prefix,
                filename: basename($entryPath),
                localPath: $localPath,
            );
            $reservation = $this->capacity->reserveStoredUpload(disk: $this->locations->currentDocumentsDisk(), sizeBytes: $sizeBytes);
            $upload = $this->blobs->put(
                reservation: new StoredBlobUpload(reservation: $reservation, hash: $hash, sizeBytes: $sizeBytes),
                source: $stream,
            );

            return $this->writer->archiveEntry(
                parent: $parent,
                parentVersion: $parentVersion,
                entryPath: $entryPath,
                ordinal: $childOrdinal,
                attributes: [
                    'filename' => basename($entryPath),
                    'mime' => $mime,
                    'detected_extension' => $detectedExtension,
                ],
                upload: $upload,
                rootBudget: $rootBudget,
            );
        } finally {
            fclose($stream);
            if ($reservation !== null) {
                try {
                    $this->gc->cleanup($reservation);
                } catch (\Throwable $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                }
            }
        }
    }

    public function markParentExpanded(Document $parent): void
    {
        DB::transaction(function () use ($parent): void {
            $parentRow = LedgerRow::one(
                'SELECT id, procurement_id, current_version_id FROM prc_documents WHERE id=? FOR UPDATE',
                [$parent->id],
            );
            $this->documents->update(document: $parent, attributes: [
                'status' => DocumentStatus::Expanded,
                'unprocessable_reason' => null,
                'last_error' => null,
            ]);
            if ($parentRow === null || $parentRow->nullableInt('current_version_id') === null) {
                return;
            }
            $parentVersionId = $parentRow->int('current_version_id');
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

            $children = LedgerRow::all(
                'SELECT d.id, d.removed_at
                 FROM prc_documents d
                 JOIN prc_document_versions v ON v.id = d.current_version_id
                 WHERE d.parent_document_id = ? AND v.parent_version_id = ?
                 ORDER BY d.id
                 FOR NO KEY UPDATE OF d',
                [$parent->id, $parentVersionId],
            );
            foreach ($children as $child) {
                $childId = $child->int('id');
                if ($child->nullableString('removed_at') !== null) {
                    DB::update('UPDATE prc_documents SET removed_at = NULL, updated_at = clock_timestamp() WHERE id = ?', [$childId]);
                }
                foreach ($activeProcurementIds as $procurementId) {
                    DB::insert(
                        'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
                         VALUES (?, ?, clock_timestamp(), NULL)
                         ON CONFLICT (procurement_id, document_id)
                         DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
                         WHERE prc_procurement_documents.removed_at IS NOT NULL',
                        [$procurementId, $childId],
                    );
                }
            }
        });
    }
}
