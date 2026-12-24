<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\ProcurementEventType;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Repositories\Procurement\Intelligence\Membership\DocumentRevisionWithDelta;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEvent;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\ProcurementStoreRepository;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Immutable observed revisions, independent of platform/acquisition controls after verified bytes. */
final readonly class DocumentVersionRepository
{
    public function __construct(
        private ArtifactRepository $artifacts,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?PackageMembershipEventRepository $membershipEvents = null,
    ) {}

    /** Return metadata only if the IR receipt reproduces the original object itself. */
    public function reversibleSource(DocumentHead $head, BlobReference $blob): ?SourceDocumentMetadata
    {
        $row = LedgerRow::one("SELECT v.filename,v.mime FROM prc_document_versions v
            JOIN prc_document_version_runtime_states proof ON proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
            WHERE v.id=? AND v.document_id=? AND v.blob_id=? AND v.parent_version_id IS NULL
              AND v.content_hash=decode(?, 'hex') AND v.size_bytes=?
              AND proof.expires_at IS NULL AND proof.payload->'exact'='true'::jsonb AND proof.payload->>'prepared'=encode(v.content_hash,'hex')
              AND proof.payload->>'source'=encode(v.content_hash,'hex')",
            [$head->versionId, $head->documentId, $blob->id->value, $blob->hash->hex, $blob->sizeBytes]);

        return $row === null ? null : new SourceDocumentMetadata($row->string('filename'), $row->string('mime'));
    }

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

    public function observeLockedWithDelta(
        DocumentHead $expected,
        VerifiedArtifact $artifact,
        SourceDocumentMetadata $metadata,
        ?string $sourceRevisionRef = null,
        ?\DateTimeInterface $observedAt = null,
    ): DocumentRevisionWithDelta {
        return $this->observeBlobLockedWithDelta(
            $expected,
            $this->artifacts->acquireLocked($artifact),
            $metadata,
            $sourceRevisionRef,
            $observedAt,
        );
    }

    public function observeBlobLocked(DocumentHead $expected, BlobReference $blob, SourceDocumentMetadata $metadata): DocumentRevision
    {
        $outcome = $this->observeBlobLockedWithDelta($expected, $blob, $metadata);
        if ($outcome->membershipEvents !== []) {
            ($this->membershipEvents ?? app(PackageMembershipEventRepository::class))
                ->scheduleAfterCommit($outcome->membershipEvents);
        }

        return $outcome->revision;
    }

    public function observeBlobLockedWithDelta(
        DocumentHead $expected,
        BlobReference $blob,
        SourceDocumentMetadata $metadata,
        ?string $sourceRevisionRef = null,
        ?\DateTimeInterface $observedAt = null,
    ): DocumentRevisionWithDelta {
        CallerTransaction::require('Document revision publication');
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR NO KEY UPDATE', [$expected->documentId]);
        $head = $this->head($expected->documentId);
        if ($head != $expected) {
            throw new DocumentHeadChanged('Document head changed before publication.');
        }
        $current = $head->versionId === null ? null : LedgerRow::one("SELECT id,revision_no,blob_id,encode(content_hash,'hex') AS content_hash FROM prc_document_versions WHERE id=? AND document_id=?", [$head->versionId, $head->documentId]);
        if ($metadata->parentVersionId !== null) {
            $entry = LedgerRow::one('SELECT id,document_id,revision_no,blob_id,child_ordinal FROM prc_document_versions WHERE parent_version_id=? AND normalized_entry_path=?', [$metadata->parentVersionId, $metadata->normalizedEntryPath]);
            if ($entry !== null) {
                if ($entry->int('document_id') !== $head->documentId || $entry->string('blob_id') !== $blob->id->value || $entry->int('child_ordinal') !== $metadata->childOrdinal) {
                    throw new \LogicException('Conflicting archive entry identity.');
                }

                return new DocumentRevisionWithDelta(new DocumentRevision($entry->int('id'), $entry->int('revision_no'), $head, $blob), []);
            }
        }
        if ($current !== null && $current->string('blob_id') === $blob->id->value) {
            return new DocumentRevisionWithDelta(new DocumentRevision($current->int('id'), $current->int('revision_no'), $head, $blob), []);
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
            VALUES (?,?,?,decode(?,\'hex\'),?,?,?,?,?,?,clock_timestamp(),?,?,clock_timestamp(),?,?,?,?,clock_timestamp(),clock_timestamp()) RETURNING id, downloaded_at',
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
        $documentDeduplicatedSibling = DocumentStatus::DeduplicatedSibling->value;
        $documentDiscovered = DocumentStatus::Discovered->value;
        $documentPrepared = DocumentStatus::Prepared->value;
        DB::update(
            "UPDATE prc_documents
             SET status = CASE WHEN current_version_id IS NOT NULL THEN '{$documentPrepared}' ELSE '{$documentDiscovered}' END,
                 deduplicated_by_document_id = NULL,
                 deduplication_reason = NULL,
                 updated_at = clock_timestamp()
             WHERE deduplicated_by_document_id = ? AND status = '{$documentDeduplicatedSibling}'",
            [$head->documentId],
        );

        $document = LedgerRow::one('SELECT procurement_id, parent_document_id FROM prc_documents WHERE id=?', [$head->documentId]);
        $procurementId = $document?->nullableInt('procurement_id');
        if ($procurementId !== null) {
            app(ProcurementStoreRepository::class)->storeEvent(
                procurementId: $procurementId,
                eventType: $head->versionId === null ? ProcurementEventType::DocumentAdded : ProcurementEventType::DocumentReplaced,
                occurredAt: now(), entityRef: ['document_id' => $head->documentId, 'document_version_id' => $versionId]);
        }

        $membershipEvents = [];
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

            $hashChanged = $current === null || trim($current->string('content_hash')) !== $blob->hash->hex;
            if ($hashChanged && $document?->nullableInt('parent_document_id') === null && $metadata->parentVersionId === null) {
                $eventObservedAt = $observedAt !== null
                    ? CarbonImmutable::instance($observedAt)->utc()->toDateTimeImmutable()
                    : CarbonImmutable::parse($row->string('downloaded_at'), 'UTC')->utc()->toDateTimeImmutable();
                $effectiveRevisionRef = $sourceRevisionRef ?? ($metadata->etag !== null && $metadata->etag !== '' ? $metadata->etag : null);
                foreach ($this->activeMembershipProcurements($head->documentId, $procurementId) as [$targetProcId, $epochMonth]) {
                    $membershipEvents[] = new MembershipEvent(
                        epochMonth: $epochMonth,
                        subjectKind: SubjectKindCode::Procurement,
                        subjectId: $targetProcId,
                        documentId: $head->documentId,
                        eventKind: MembershipEventKind::HashChanged,
                        observedAt: $eventObservedAt,
                        documentVersionId: $versionId,
                        contentHash: $blob->hash->hex,
                        sourceRevisionRef: $effectiveRevisionRef,
                    );
                }
            }
        }

        return new DocumentRevisionWithDelta(
            new DocumentRevision($versionId, $revision, new DocumentHead($head->documentId, $head->generation + 1, $versionId), $blob),
            $membershipEvents,
        );
    }

    /**
     * @return list<array{int, string}>
     */
    private function activeMembershipProcurements(int $documentId, ?int $fallbackProcurementId): array
    {
        $rows = LedgerRow::all(
            "SELECT pd.procurement_id,
                    to_char(date_trunc('month', COALESCE(p.published_at, p.first_seen_at) AT TIME ZONE 'UTC'), 'YYYY-MM-DD') AS epoch_month
             FROM prc_procurement_documents pd
             JOIN prc_procurements p ON p.id = pd.procurement_id
             WHERE pd.document_id = ? AND pd.removed_at IS NULL
             ORDER BY pd.procurement_id",
            [$documentId],
        );

        if ($rows !== []) {
            $targets = [];
            foreach ($rows as $row) {
                $targets[] = [$row->int('procurement_id'), $row->string('epoch_month')];
            }

            return $targets;
        }

        if ($fallbackProcurementId === null || $fallbackProcurementId <= 0) {
            return [];
        }

        // Если документ связан через prc_procurement_documents, но уже снят (removed_at IS NOT NULL),
        // не эмитим hash_changed, чтобы не перебить состояние removed в membershipAsOf().
        if (LedgerRow::one('SELECT 1 FROM prc_procurement_documents WHERE document_id = ? LIMIT 1', [$documentId]) !== null) {
            return [];
        }

        $fallback = LedgerRow::one(
            "SELECT id, to_char(date_trunc('month', COALESCE(published_at, first_seen_at) AT TIME ZONE 'UTC'), 'YYYY-MM-DD') AS epoch_month
             FROM prc_procurements WHERE id = ?",
            [$fallbackProcurementId],
        );

        return $fallback === null ? [] : [[$fallback->int('id'), $fallback->string('epoch_month')]];
    }
}
