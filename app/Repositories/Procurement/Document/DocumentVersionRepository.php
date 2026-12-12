<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Enums\Procurement\ProcurementEventType;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\ProcurementStoreRepository;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use Illuminate\Support\Facades\DB;

/** Immutable observed revisions, independent of platform/acquisition controls after verified bytes. */
final readonly class DocumentVersionRepository
{
    public function __construct(
        private ArtifactRepository $artifacts,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
    ) {}

    public function head(int $documentId): DocumentHead
    {
        $row = LedgerRow::one('SELECT id,head_generation,current_version_id FROM prc_documents WHERE id=?', [$documentId]) ?? throw new \LogicException('Missing document.');

        return new DocumentHead($documentId, $row->int('head_generation'), $row->nullableInt('current_version_id'));
    }

    /** Caller owns full capacity→sorted subjects→work prefix; document must already be locked. */
    public function observeLocked(DocumentHead $expected, VerifiedArtifact $artifact, SourceDocumentMetadata $metadata): DocumentRevision
    {
        return $this->observeBlobLocked($expected, $this->artifacts->acquireLocked($artifact), $metadata);
    }

    public function observeBlobLocked(DocumentHead $expected, BlobReference $blob, SourceDocumentMetadata $metadata): DocumentRevision
    {
        CallerTransaction::require('Document revision publication');
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR NO KEY UPDATE', [$expected->documentId]);
        $head = $this->head($expected->documentId);
        if ($head != $expected) {
            throw new DocumentHeadChanged('Document head changed before publication.');
        }
        $current = $head->versionId === null ? null : LedgerRow::one('SELECT id,revision_no,blob_id FROM prc_document_versions WHERE id=? AND document_id=?', [$head->versionId, $head->documentId]);
        if ($metadata->parentVersionId !== null) {
            $entry = LedgerRow::one('SELECT id,document_id,revision_no,blob_id,child_ordinal FROM prc_document_versions WHERE parent_version_id=? AND normalized_entry_path=?', [$metadata->parentVersionId, $metadata->normalizedEntryPath]);
            if ($entry !== null) {
                if ($entry->int('document_id') !== $head->documentId || $entry->string('blob_id') !== $blob->id->value || $entry->int('child_ordinal') !== $metadata->childOrdinal) {
                    throw new \LogicException('Conflicting archive entry identity.');
                }

                return new DocumentRevision($entry->int('id'), $entry->int('revision_no'), $head, $blob);
            }
        }
        if ($current !== null && $current->string('blob_id') === $blob->id->value) {
            return new DocumentRevision($current->int('id'), $current->int('revision_no'), $head, $blob);
        }
        // The parent document is locked here and during retention claims. A manual download
        // may restore identical bytes but cannot orphan the last recoverable copy of a member.
        if ($current !== null && LedgerRow::one(
            'SELECT 1 FROM prc_document_versions child JOIN prc_document_blobs cb ON cb.id=child.blob_id
             WHERE child.parent_version_id=? AND cb.deletion_marked_at IS NOT NULL LIMIT 1',
            [$current->int('id')],
        ) !== null) {
            throw new DocumentHeadChanged('Restore evicted members before replacing the archive.');
        }
        $this->artifacts->referenceLocked($blob);
        $revision = ($current?->int('revision_no') ?? 0) + 1;
        $realExtension = $metadata->detectedExtension
            ?? DocumentExtensionDetector::fromContent($metadata->mime, filename: $metadata->filename);
        $versionExtension = $realExtension ?? (strtolower(pathinfo($metadata->filename, PATHINFO_EXTENSION)) ?: 'bin');
        $row = LedgerRow::one('INSERT INTO prc_document_versions(document_id,revision_no,blob_id,content_hash,size_bytes,filename,extension,mime,storage_path,disk,downloaded_at,
            etag,last_modified,first_seen_at,parent_version_id,normalized_entry_path,archive_entry_path,child_ordinal,created_at,updated_at)
            VALUES (?,?,?,decode(?,\'hex\'),?,?,?,?,?,?,clock_timestamp(),?,?,clock_timestamp(),?,?,?,?,clock_timestamp(),clock_timestamp()) RETURNING id',
            [$head->documentId, $revision, $blob->id->value, $blob->hash->hex, $blob->sizeBytes, $metadata->filename,
                $versionExtension, $metadata->mime, $blob->objectKey, $blob->disk,
                $metadata->etag, $metadata->lastModified?->format(DATE_ATOM), $metadata->parentVersionId, $metadata->normalizedEntryPath, $metadata->normalizedEntryPath, $metadata->childOrdinal]) ?? throw new \LogicException('Revision insert failed.');
        $versionId = $row->int('id');
        $changed = DB::update('UPDATE prc_documents SET current_version_id=?,head_generation=head_generation+1,status=\'downloaded\',extension=COALESCE(?,extension),deduplicated_by_document_id=NULL,deduplication_reason=NULL,updated_at=clock_timestamp()
            WHERE id=? AND head_generation=? AND current_version_id IS NOT DISTINCT FROM ?::bigint', [$versionId, $realExtension, $head->documentId, $head->generation, $head->versionId]);
        if ($changed !== 1) {
            throw new DocumentHeadChanged('Document current-head CAS failed.');
        }

        // Invalidate version-bound sibling suppressions that pointed to the previous head of this document.
        DB::update(
            "UPDATE prc_documents
             SET status = CASE WHEN current_version_id IS NOT NULL THEN 'prepared' ELSE 'discovered' END,
                 deduplicated_by_document_id = NULL,
                 deduplication_reason = NULL,
                 updated_at = clock_timestamp()
             WHERE deduplicated_by_document_id = ? AND status = 'deduplicated_sibling'",
            [$head->documentId],
        );

        $document = LedgerRow::one('SELECT procurement_id FROM prc_documents WHERE id=?', [$head->documentId]);
        $procurementId = $document?->nullableInt('procurement_id');
        if ($procurementId !== null) {
            app(ProcurementStoreRepository::class)->storeEvent(
                procurementId: $procurementId,
                eventType: $head->versionId === null ? ProcurementEventType::DocumentAdded : ProcurementEventType::DocumentReplaced,
                occurredAt: now(), entityRef: ['document_id' => $head->documentId, 'document_version_id' => $versionId]);
        }

        if ($head->versionId !== null) {
            $procurementIds = [];
            if ($procurementId !== null && $procurementId > 0) {
                $procurementIds[$procurementId] = true;
            }
            foreach (LedgerRow::all(
                'SELECT procurement_id FROM prc_procurement_documents WHERE document_id=? AND removed_at IS NULL ORDER BY procurement_id',
                [$head->documentId],
            ) as $link) {
                $linkedProcId = $link->int('procurement_id');
                if ($linkedProcId > 0) {
                    $procurementIds[$linkedProcId] = true;
                }
            }
            $sortedProcIds = array_keys($procurementIds);
            sort($sortedProcIds, SORT_NUMERIC);
            $deduplicator = $this->deduplicator ?? app(ProcurementSiblingDeduplicator::class);
            foreach ($sortedProcIds as $procId) {
                $deduplicator->deduplicateEstimatesForProcurementLocked($procId);
            }
        }

        return new DocumentRevision($versionId, $revision, new DocumentHead($head->documentId, $head->generation + 1, $versionId), $blob);
    }
}
