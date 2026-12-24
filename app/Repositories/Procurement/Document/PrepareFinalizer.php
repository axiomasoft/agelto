<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Prepare\RestoredArchiveMember;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Exceptions\Procurement\Process\PublicationDeferred;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrIssues;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\Archive\MultiVolumeArchiveGroup;
use App\Services\Procurement\Prepare\Archive\MultiVolumeCompanionResult;
use App\Services\Procurement\Prepare\Dispatcher\StalledOcrCheckpoint;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\PublicationLocks;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StagePublicationRepository;
use Illuminate\Support\Facades\DB;

final readonly class PrepareFinalizer implements StagePublicationPreparation, StagePublicationRepository
{
    public function __construct(
        private DocumentRepresentationRepository $representations,
        private PreparePolicy $policy,
        private DocumentWorkRepository $documentWorks,
        private ProcessClock $clock,
    ) {}

    public function preparePublication(ValidatedStageResult $result): void
    {
        if ($this->policy->settingsUnavailable) {
            throw new PublicationDeferred(DeferralReason::DependencyUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        }
    }

    public function publicationLocks(WorkInput $input, ValidatedStageResult $result): PublicationLocks
    {
        if ($result instanceof PreparedDocument) {
            return new DownloadCapacityLocks([$result->text->reservation->domainId, ...array_map(fn ($b): ProcessUuid => $b->artifact->reservation->domainId, $result->manifest->batches)]);
        }

        if ($result instanceof RestoredArchiveMember || $result instanceof ExpandedArchiveResult || $result instanceof UnprocessableDocumentResult || $result instanceof MultiVolumeCompanionResult) {
            return new DownloadCapacityLocks([]);
        }

        if ($result instanceof ReusedPreparedDocument) {
            return new DownloadCapacityLocks([$result->storageDomainId]);
        }

        throw new \InvalidArgumentException('Prepared result required.');
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        if ($progress instanceof StalledOcrCheckpoint) {
            $progress = $progress->manifest;
        }
        if (! $input instanceof PrepareInput || ! $progress instanceof PrepareOcrCheckpoint || ($progress->recipeHash !== null && $input->preparationRecipeHash != $progress->recipeHash)) {
            throw new \InvalidArgumentException('Preparation checkpoint binding mismatch.');
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Fenced preparation publication');
        if (! $input instanceof PrepareInput || $input->preparationRecipeHash != $this->policy->hash) {
            throw new \InvalidArgumentException('Incomplete or unbound preparation.');
        }

        if ($result instanceof RestoredArchiveMember) {
            if ($input->documentVersionId !== $result->parentVersionId) {
                throw new \InvalidArgumentException('Archive restore version mismatch.');
            }

            // The canonical bytes have already been repaired. Do not republish the tree.
            return [];
        }

        if ($result instanceof ExpandedArchiveResult) {
            return $this->storeExpandedArchive($input, $result);
        }

        if ($result instanceof MultiVolumeCompanionResult) {
            return $this->storeMultiVolumeCompanion($input, $result);
        }

        if ($result instanceof UnprocessableDocumentResult) {
            if (config()->boolean('intel.ir.enabled')) {
                DocumentIrIssues::unsupported($input->documentVersionId, $result->reason);
            }

            return $this->storeUnprocessable($input, $result);
        }

        if ($result instanceof ReusedPreparedDocument) {
            return $this->storeReused($input, $result);
        }

        if (! $result instanceof PreparedDocument || $input->documentVersionId !== $result->head->versionId
            || $input->preparationRecipeHash != $result->manifest->recipeHash || ! $result->manifest->coverage()->complete()) {
            throw new \InvalidArgumentException('Incomplete or unbound preparation.');
        }
        $source = LedgerRow::one("SELECT encode(content_hash,'hex') AS content_hash FROM prc_document_versions WHERE id=? AND document_id=?", [$input->documentVersionId, $result->head->documentId]);
        if ($source === null || $source->string('content_hash') !== $result->manifest->sourceHash?->hex) {
            throw new \InvalidArgumentException('Preparation result source/recipe mismatch.');
        }
        $owner = $result->text->reservation;
        if ($owner->workId === null || LedgerRow::one("SELECT id FROM prc_process_work WHERE id=? AND document_version_id=? AND generation=? AND owner_token=? AND state='".WorkState::Running->value."'",
            [$owner->workId->value, $input->documentVersionId, $owner->generation, $owner->ownerToken->value]) === null) {
            throw new \LogicException('Preparation artifact owner mismatch.');
        }
        $toolVersion = $result->toolVersion ?? $this->policy->toolsVersion;
        $meta = $result->meta;
        if (! is_string($meta['rules_hash'] ?? null) || $meta['rules_hash'] === '') {
            $meta['rules_hash'] = null;
        }

        $representationRecipe = PreparePolicy::representationRecipe($input->preparationRecipeHash, $result->kind, $meta);
        if ($result->coverageTotal === null && $result->kind === RepresentationKind::Text && $result->coverageUnit === CoverageUnit::Page) {
            $packedPages = is_array($meta['page_geometry'] ?? null) ? array_column($meta['page_geometry'], 'page', 'page') : [];
            foreach ($result->manifest->batches as $batch) {
                if ($batch->artifact->reservation->workId != $owner->workId) {
                    throw new \LogicException('Batch belongs to another work.');
                }
                if ($batch->artifact->reservation->id == $result->text->reservation->id) {
                    continue;
                }
                $start = $batch->pages[0]->page - 1;
                $end = $start + count($batch->pages);
                $missing = [];
                if ($start > 0) {
                    $missing[] = new DocumentRange(0, $start);
                }
                if ($end < $result->manifest->originalPages) {
                    $missing[] = new DocumentRange($end, $result->manifest->originalPages);
                }
                $this->representations->storeLocked($result->head, $batch->artifact, $input->preparationRecipeHash, RepresentationKind::Text,
                    'pages:'.$start.':'.$end, $toolVersion, isset($packedPages[$start + 1]) ? PdfBatchArtifact::MIME : 'text/plain', new RepresentationCoverage(CoverageUnit::Page, $result->manifest->originalPages, [new DocumentRange($start, $end)], $missing));
            }
            $this->representations->storeLocked(
                head: $result->head,
                artifact: $result->text,
                recipe: $representationRecipe,
                kind: RepresentationKind::Text,
                rangeKey: 'complete',
                toolVersion: $toolVersion,
                mime: $result->mime,
                coverage: new RepresentationCoverage(
                    CoverageUnit::Page,
                    $result->manifest->originalPages,
                    $result->manifest->coverage()->covered,
                    [],
                    $result->manifest->pages(),
                    $result->manifest->qualityLabel($this->policy->qualityThreshold),
                ),
                meta: $meta,
                pageCount: $result->pageCount,
                tokenEstimate: $result->tokenEstimate,
            );
        } else {
            $units = max(1, $result->coverageTotal ?? $result->manifest->originalPages);
            $this->representations->storeLocked(
                head: $result->head,
                artifact: $result->text,
                recipe: $representationRecipe,
                kind: $result->kind,
                rangeKey: 'complete',
                toolVersion: $toolVersion,
                mime: $result->mime,
                coverage: new RepresentationCoverage(
                    $result->coverageUnit,
                    $units,
                    [new DocumentRange(0, $units)],
                    [],
                ),
                meta: $meta,
                pageCount: $result->pageCount,
                tokenEstimate: $result->tokenEstimate,
            );
        }

        if ($result->expandedChildDocumentIds !== []) {
            $this->scheduleChildrenPrepareLocked(
                parentDocumentId: $result->head->documentId,
                parentVersionId: $result->head->versionId,
                expandedChildDocumentIds: $result->expandedChildDocumentIds,
            );
        }

        $key = ContentHash::of('screening-pending:'.$input->documentVersionId.':'.$representationRecipe->hex.':'.$result->text->hash->hex);
        $id = ProcessUuid::derived('screening-intent:'.$key->hex);
        if (LedgerRow::one('SELECT id FROM prc_operation_intents WHERE id=?', [$id->value]) === null) {
            app(WorkStoreRepository::class)->storeIntent($id, $key,
                StageCode::Screening,
                new SubjectKey(SubjectKind::DocumentVersion, $input->documentVersionId),
                $representationRecipe, $result->text->hash, 1, $result->head->generation,
                IntentState::Pending);
        }

        $this->markPrepared($result->head->documentId);

        return []; // Independent analysis planning seals the recipe and creates ready screening work.
    }

    /** @return list<WorkInput> */
    private function storeReused(PrepareInput $input, ReusedPreparedDocument $result): array
    {
        if ($input->documentVersionId !== $result->head->versionId || $input->preparationRecipeHash != $result->preparationRecipeHash) {
            throw new \InvalidArgumentException('Incomplete or unbound reused preparation.');
        }
        $source = LedgerRow::one("SELECT encode(content_hash,'hex') AS content_hash FROM prc_document_versions WHERE id=? AND document_id=?", [$input->documentVersionId, $result->head->documentId]);
        if ($source === null || $source->string('content_hash') !== $result->sourceContentHash->hex) {
            throw new \InvalidArgumentException('Reused preparation source mismatch.');
        }

        $blob = new BlobReference(
            id: $result->blobId,
            domainId: $result->storageDomainId,
            hash: $result->representationHash,
            disk: $result->disk,
            objectKey: $result->storagePath,
            sizeBytes: $result->sizeBytes,
        );

        $representationRecipe = PreparePolicy::representationRecipe($input->preparationRecipeHash, $result->kind, $result->meta);
        $this->representations->storeReusedLocked(
            head: $result->head,
            blob: $blob,
            recipe: $representationRecipe,
            kind: $result->kind,
            rangeKey: $result->rangeKey,
            toolVersion: $result->toolVersion,
            mime: $result->mime,
            coverageManifestJson: $result->coverageManifestJson,
            meta: $result->meta,
            pageCount: $result->pageCount,
            tokenEstimate: $result->tokenEstimate,
        );

        $key = ContentHash::of('screening-pending:'.$input->documentVersionId.':'.$representationRecipe->hex.':'.$result->representationHash->hex);
        $id = ProcessUuid::derived('screening-intent:'.$key->hex);
        if (LedgerRow::one('SELECT id FROM prc_operation_intents WHERE id=?', [$id->value]) === null) {
            app(WorkStoreRepository::class)->storeIntent(
                $id,
                $key,
                StageCode::Screening,
                new SubjectKey(SubjectKind::DocumentVersion, $input->documentVersionId),
                $representationRecipe,
                $result->representationHash,
                1,
                $result->head->generation,
                IntentState::Pending,
            );
        }

        $this->markPrepared($result->head->documentId);

        return [];
    }

    private function markPrepared(int $documentId): void
    {
        DB::update("UPDATE prc_documents SET status='".DocumentStatus::Prepared->value."', unprocessable_reason=NULL, last_error=NULL, updated_at=clock_timestamp() WHERE id=?", [$documentId]);
    }

    public function afterSuccessors(WorkInput $input, WorkId $workId, ProcessUuid $eventId, ProcessUuid $projectionId): void {}

    /** @return list<WorkInput> */
    private function storeExpandedArchive(PrepareInput $input, ExpandedArchiveResult $result): array
    {
        if ($input->documentVersionId !== $result->head->versionId) {
            throw new \InvalidArgumentException('Expanded archive version mismatch.');
        }
        $parent = LedgerRow::one(
            'SELECT id, procurement_id, current_version_id, removed_at, archive_depth FROM prc_documents WHERE id=? FOR UPDATE',
            [$result->head->documentId],
        );
        if ($parent === null
            || $parent->nullableString('removed_at') !== null
            || $parent->nullableInt('current_version_id') !== $input->documentVersionId
            || LedgerRow::one('SELECT id FROM prc_document_versions WHERE id=? AND document_id=?', [$input->documentVersionId, $result->head->documentId]) === null) {
            throw new DocumentHeadChanged('Expanded archive parent head changed.');
        }

        $expected = $result->expandedChildDocumentIds;
        sort($expected, SORT_NUMERIC);
        $stored = array_map(
            static fn (LedgerRow $row): int => $row->int('document_id'),
            LedgerRow::all('SELECT v.document_id FROM prc_document_versions v
                JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
                WHERE v.parent_version_id=? AND d.parent_document_id=? ORDER BY v.document_id FOR SHARE OF d',
                [$input->documentVersionId, $result->head->documentId]),
        );
        $count = $result->expectedFiles ?? count($expected);
        $members = ArchiveInventory::describe($result, ($parent->nullableInt('archive_depth') ?? 0) + 1);
        $complete = $count > 0 && $count === count($expected)
            && ! in_array('missing', array_column($members, 'status'), true) && $stored === $expected
            && count($result->exclusions) === $result->skippedEntries;
        DB::insert("INSERT INTO prc_document_version_runtime_states
            (document_version_id, namespace, payload, expires_at, created_at, updated_at)
            VALUES (?, 'archive_inventory', ?::jsonb, NULL, clock_timestamp(), clock_timestamp())
            ON CONFLICT (document_version_id, namespace) DO UPDATE SET payload=EXCLUDED.payload, expires_at=NULL, updated_at=clock_timestamp()",
            [$input->documentVersionId, json_encode([
                'children' => $stored, 'skipped' => $result->skippedEntries, 'exclusions' => $result->exclusions,
                'expected' => $count, 'complete' => $complete,
                'members' => $members, 'coverage' => $complete && $result->skippedEntries === 0 && $members !== [] ? 'complete' : 'partial',
                'members_sha256_v1' => ArchiveInventory::digest($input->documentVersionId),
                'directory_only' => config()->boolean('intel.ir.enabled'),
            ], JSON_THROW_ON_ERROR)]);

        if (config()->boolean('intel.ir.enabled')) {
            DocumentIrIssues::archive($input->documentVersionId, $members);
        }
        if (! $complete) {
            return $this->storeUnprocessable($input, new UnprocessableDocumentResult(
                $result->head, UnprocessableReason::ArchiveUnsupported,
                sprintf('archive_members_mismatch expected=%d current=%d skipped=%d', $count, count($stored), $result->skippedEntries),
            ));
        }

        DB::update("UPDATE prc_documents SET status='".DocumentStatus::Expanded->value."', unprocessable_reason=NULL, last_error=NULL, updated_at=clock_timestamp() WHERE id=?", [$result->head->documentId]);

        $this->scheduleChildrenPrepareLocked(
            parentDocumentId: $result->head->documentId,
            parentVersionId: $input->documentVersionId,
            expandedChildDocumentIds: $result->expandedChildDocumentIds,
            fallbackProcurementId: $parent->nullableInt('procurement_id'),
        );

        return [];
    }

    /** @param list<int> $expandedChildDocumentIds */
    private function scheduleChildrenPrepareLocked(
        int $parentDocumentId,
        int $parentVersionId,
        array $expandedChildDocumentIds,
        ?int $fallbackProcurementId = null,
    ): void {
        $membershipRows = LedgerRow::all(
            'SELECT procurement_id, removed_at FROM prc_procurement_documents WHERE document_id = ? ORDER BY procurement_id FOR SHARE',
            [$parentDocumentId],
        );
        $activeProcurementIds = [];
        foreach ($membershipRows as $membership) {
            if ($membership->nullableString('removed_at') === null) {
                $activeProcurementIds[] = $membership->int('procurement_id');
            }
        }
        if ($membershipRows === []) {
            if ($fallbackProcurementId === null) {
                $parentRow = LedgerRow::one('SELECT procurement_id FROM prc_documents WHERE id = ?', [$parentDocumentId]);
                $fallbackProcurementId = $parentRow?->nullableInt('procurement_id');
            }
            if ($fallbackProcurementId !== null) {
                $activeProcurementIds[] = $fallbackProcurementId;
            }
        }

        $persistedChildIds = array_map(
            static fn (LedgerRow $row): int => $row->int('document_id'),
            LedgerRow::all('SELECT DISTINCT document_id FROM prc_document_versions WHERE parent_version_id=?', [$parentVersionId]),
        );
        $childIds = array_values(array_unique([...$expandedChildDocumentIds, ...$persistedChildIds]));
        sort($childIds, SORT_NUMERIC);

        foreach ($childIds as $childId) {
            if ($childId === $parentDocumentId) {
                continue;
            }
            $child = LedgerRow::one(
                'SELECT d.current_version_id, d.head_generation, d.platform_id, d.removed_at
                 FROM prc_documents d
                 JOIN prc_document_versions v ON v.id = d.current_version_id
                 WHERE d.id=? AND d.parent_document_id=? AND v.parent_version_id=?
                 FOR NO KEY UPDATE OF d',
                [$childId, $parentDocumentId, $parentVersionId],
            );
            if ($child === null || $child->nullableInt('current_version_id') === null) {
                continue;
            }
            if ($child->nullableString('removed_at') !== null) {
                DB::update(
                    'UPDATE prc_documents SET removed_at = NULL, updated_at = clock_timestamp() WHERE id = ?',
                    [$childId],
                );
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
            $this->documentWorks->prepareLocked(
                versionId: $child->int('current_version_id'),
                generation: $child->int('head_generation'),
                platformId: $child->int('platform_id'),
                recipe: $this->policy->hash,
            );
        }
    }

    /** @return list<WorkInput> */
    private function storeMultiVolumeCompanion(PrepareInput $input, MultiVolumeCompanionResult $result): array
    {
        if ($input->documentVersionId !== $result->head->versionId) {
            throw new \InvalidArgumentException('Multi-volume companion version mismatch.');
        }
        $companion = LedgerRow::one(
            'SELECT id, current_version_id, removed_at FROM prc_documents WHERE id=? FOR UPDATE',
            [$result->head->documentId],
        );
        if ($companion === null
            || $companion->nullableString('removed_at') !== null
            || $companion->nullableInt('current_version_id') !== $input->documentVersionId) {
            throw new DocumentHeadChanged('Multi-volume companion head changed.');
        }

        DB::update(
            "UPDATE prc_documents
             SET status='deduplicated_sibling',
                 deduplicated_by_document_id=?,
                 deduplication_reason=?,
                 unprocessable_reason=NULL,
                 last_error=NULL,
                 updated_at=clock_timestamp()
             WHERE id=?",
            [$result->parentDocumentId, MultiVolumeCompanionResult::REASON, $result->head->documentId],
        );

        $marker = json_encode([
            'group_key' => $result->groupKey,
            'parent_document_id' => $result->parentDocumentId,
            'parent_version_id' => $result->parentVersionId,
            'reason' => MultiVolumeCompanionResult::REASON,
        ], JSON_THROW_ON_ERROR);
        DB::insert(
            'INSERT INTO prc_document_version_runtime_states (document_version_id, namespace, payload, expires_at, created_at, updated_at)
             VALUES (?, ?, ?::jsonb, NULL, clock_timestamp(), clock_timestamp())
             ON CONFLICT (document_version_id, namespace) DO NOTHING',
            [$input->documentVersionId, MultiVolumeArchiveGroup::COMPANION_NAMESPACE, $marker],
        );

        return [];
    }

    /** @return list<WorkInput> */
    private function storeUnprocessable(PrepareInput $input, UnprocessableDocumentResult $result): array
    {
        if ($input->documentVersionId !== $result->head->versionId) {
            throw new \InvalidArgumentException('Unprocessable document version mismatch.');
        }
        if (LedgerRow::one('SELECT id FROM prc_document_versions WHERE id=? AND document_id=?', [$input->documentVersionId, $result->head->documentId]) === null) {
            throw new \InvalidArgumentException('Unprocessable document source missing.');
        }

        DB::update(
            "UPDATE prc_documents SET status='".DocumentStatus::Unprocessable->value."', unprocessable_reason=?, last_error=?, updated_at=clock_timestamp() WHERE id=?",
            [$result->reason->value, "unprocessable:{$result->reason->value}: {$result->detail}", $result->head->documentId],
        );

        $partialChildIds = array_map(
            static fn (LedgerRow $row): int => $row->int('document_id'),
            LedgerRow::all('SELECT DISTINCT document_id FROM prc_document_versions WHERE parent_version_id=?', [$input->documentVersionId]),
        );
        if ($partialChildIds !== []) {
            $encodedIds = json_encode($partialChildIds, JSON_THROW_ON_ERROR);
            DB::update(
                'UPDATE prc_documents SET removed_at=COALESCE(removed_at, clock_timestamp()), updated_at=clock_timestamp()
                 WHERE id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb))
                   AND parent_document_id=?',
                [$encodedIds, $result->head->documentId],
            );
            DB::update(
                'UPDATE prc_procurement_documents SET removed_at=COALESCE(removed_at, clock_timestamp())
                 WHERE document_id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb))
                   AND removed_at IS NULL',
                [$encodedIds],
            );
        }

        return [];
    }
}
