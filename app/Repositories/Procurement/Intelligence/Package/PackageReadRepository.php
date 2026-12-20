<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Package;

use App\Dto\Procurement\Intelligence\Package\PackageCounts;
use App\Dto\Procurement\Intelligence\Package\PackageCoverage;
use App\Dto\Procurement\Intelligence\Package\PackageDocument;
use App\Dto\Procurement\Intelligence\Package\PackageDocumentStatus;
use App\Dto\Procurement\Intelligence\Package\PackageExclusion;
use App\Dto\Procurement\Intelligence\Package\PackageExclusionReason;
use App\Dto\Procurement\Intelligence\Package\PackageReadCapabilities;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Intelligence\Package\PackageSnapshot;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Единая read-only выборка текущего состава пакета закупки (01.1, S02, D01, I9).
 *
 * Репозиторий не зависит от Filament-ресурсов: он принимает уже ограниченные
 * серверные выборки по типам ресурсов ({@see PackageReadScope}), проверяет
 * инвариант v1 `tenant_id IS NULL`, оценивает видимость цепочки предков на
 * каждом переходе и формирует 100%-ную раскладку Zero Silent Loss без N+1.
 */
final readonly class PackageReadRepository
{
    public const string RULES_VERSION = 'package-read/1';

    private const int MAX_ARCHIVE_DEPTH = 10;

    private const int MAX_READ_ATTEMPTS = 2;

    /**
     * @param  (Closure(int): void)|null  $afterSnapshotRead  Тестовый хук между чтением и контрольной пересъёмкой состава.
     */
    public function __construct(
        private ?Closure $afterSnapshotRead = null,
    ) {}

    /**
     * @throws AuthorizationException
     */
    public function forProcurement(PackageReadScope $scope, int $procurementId): PackageSnapshot
    {
        $subject = SubjectRef::procurement($procurementId, $scope->tenantId);
        $subject->assertV1TenantNull();

        if ($scope->procurements === null) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $capabilities = new PackageReadCapabilities(
            canReadDocuments: $scope->documents !== null,
            canReadAnalyses: $scope->analyses !== null,
            canReadEstimates: $scope->estimates !== null,
        );

        $attempt = 1;

        while (true) {
            $procurement = $this->findVisibleProcurement($scope->procurements, $procurementId);
            if ($procurement === null) {
                throw new AuthorizationException('Procurement is not accessible.');
            }

            [$snapshot, $workingVersionIds] = $this->readAttempt(
                scope: $scope,
                subject: $subject,
                procurement: $procurement,
                capabilities: $capabilities,
                attempt: $attempt,
            );

            if ($this->afterSnapshotRead !== null) {
                ($this->afterSnapshotRead)($attempt);
            }

            $verifiedKey = $this->verifyCompositionKey(
                scope: $scope,
                procurementId: $procurementId,
                capabilities: $capabilities,
                workingVersionIds: $workingVersionIds,
            );

            if ($verifiedKey === $snapshot->compositionKey) {
                return $snapshot;
            }

            if ($attempt >= self::MAX_READ_ATTEMPTS) {
                return new PackageSnapshot(
                    id: $snapshot->id,
                    subject: $snapshot->subject,
                    procurementId: $snapshot->procurementId,
                    revisionRef: $snapshot->revisionRef,
                    observedAt: $snapshot->observedAt,
                    asOf: $snapshot->asOf,
                    generation: $snapshot->generation,
                    rulesVersion: $snapshot->rulesVersion,
                    compositionKey: $snapshot->compositionKey,
                    coverage: PackageCoverage::Stale,
                    counts: $snapshot->counts,
                    documents: $snapshot->documents,
                    exclusions: $snapshot->exclusions,
                    capabilities: $snapshot->capabilities,
                    readAttempts: $attempt,
                    staleReason: 'composition_changed_during_read',
                );
            }

            $attempt++;
        }
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     */
    private function findVisibleProcurement(Builder $procurementsScope, int $procurementId): ?Procurement
    {
        return (clone $procurementsScope)
            ->publicPlatform()
            ->whereKey($procurementId)
            ->select([
                'prc_procurements.id',
                'prc_procurements.platform_id',
                'prc_procurements.current_revision_id',
                'prc_procurements.head_generation',
            ])
            ->first();
    }

    /**
     * @return array{0: PackageSnapshot, 1: list<int>}
     */
    private function readAttempt(
        PackageReadScope $scope,
        SubjectRef $subject,
        Procurement $procurement,
        PackageReadCapabilities $capabilities,
        int $attempt,
    ): array {
        $procurementId = $this->requireInt($procurement->getKey(), 'procurement.id');
        $platformId = $procurement->platform_id;
        $revisionId = $this->nullableInt($procurement->getAttribute('current_revision_id'));
        $generation = $procurement->head_generation;
        $observedAt = CarbonImmutable::now('UTC');
        $snapshotId = (string) Str::uuid7();

        if ($scope->documents === null) {
            $compositionKey = $this->computeCompositionKey(
                procurementId: $procurementId,
                revisionId: $revisionId,
                generation: $generation,
                capabilities: $capabilities,
                documentFingerprints: [],
                analysisFingerprints: [],
                estimateFingerprints: [],
            );

            return [
                new PackageSnapshot(
                    id: $snapshotId,
                    subject: $subject,
                    procurementId: $procurementId,
                    revisionRef: $revisionId !== null ? (string) $revisionId : null,
                    observedAt: $observedAt,
                    asOf: $observedAt,
                    generation: $generation,
                    rulesVersion: self::RULES_VERSION,
                    compositionKey: $compositionKey,
                    coverage: PackageCoverage::Partial,
                    counts: PackageCounts::empty(),
                    documents: [],
                    exclusions: [],
                    capabilities: $capabilities,
                    readAttempts: $attempt,
                ),
                [],
            ];
        }

        $rawDocs = $this->loadProcurementDocuments($scope->documents, $procurementId, $platformId);
        /** @var array<int, Document> $knownDocsById */
        $knownDocsById = [];
        foreach ($rawDocs as $doc) {
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $knownDocsById[$docId] = $doc;
        }

        $this->loadMissingAncestors($scope->documents, $knownDocsById);
        $linksByDocId = $this->loadProcurementLinks($procurementId, array_keys($knownDocsById));

        /** @var list<PackageExclusion> $exclusions */
        $exclusions = [];
        /** @var list<Document> $activeCandidates */
        $activeCandidates = [];
        /** @var list<array{id: int, head_generation: int, current_version_id: ?int, status: string, removed_at: ?string, link_removed_at: ?string, deduplicated_by_document_id: ?int}> $documentFingerprints */
        $documentFingerprints = [];

        foreach ($rawDocs as $doc) {
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $link = $linksByDocId[$docId] ?? null;
            $linkRemovedAt = $link['removed_at'] ?? null;

            $documentFingerprints[] = [
                'id' => $docId,
                'head_generation' => $doc->head_generation,
                'current_version_id' => $this->nullableInt($doc->getAttribute('current_version_id')),
                'status' => $doc->status->value,
                'removed_at' => $doc->removed_at?->toIso8601String(),
                'link_removed_at' => $linkRemovedAt,
                'deduplicated_by_document_id' => $doc->deduplicated_by_document_id,
            ];

            if ($doc->removed_at !== null) {
                $exclusions[] = new PackageExclusion($docId, PackageExclusionReason::RemovedDocument);

                continue;
            }

            if ($linkRemovedAt !== null) {
                $exclusions[] = new PackageExclusion($docId, PackageExclusionReason::RemovedLink);

                continue;
            }

            if ($doc->deduplicated_by_document_id !== null || $doc->status === DocumentStatus::DeduplicatedSibling) {
                $exclusions[] = new PackageExclusion($docId, PackageExclusionReason::DeduplicatedSibling);

                continue;
            }

            $activeCandidates[] = $doc;
        }

        $candidateAndAncestorVersionIds = $this->collectCurrentVersionIds($knownDocsById);
        $versionsById = $this->loadVersionsAndArtifacts($candidateAndAncestorVersionIds);

        /** @var list<array{document: Document, version: ?array{id: int, document_id: int, parent_version_id: ?int, archive_entry_path: ?string, has_original_blob: bool, has_text_representation: bool, has_any_representation: bool}, parent_document_id: ?int, parent_version_id: ?int, parent_title: ?string, archive_entry_path: ?string}> $workingEntries */
        $workingEntries = [];
        /** @var list<int> $workingDocumentIds */
        $workingDocumentIds = [];
        /** @var list<int> $workingVersionIds */
        $workingVersionIds = [];

        foreach ($activeCandidates as $doc) {
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $currentVersionId = $this->nullableInt($doc->getAttribute('current_version_id'));
            $version = ($currentVersionId !== null && isset($versionsById[$currentVersionId]) && $versionsById[$currentVersionId]['document_id'] === $docId)
                ? $versionsById[$currentVersionId]
                : null;

            $parentDocumentId = null;
            $parentVersionId = null;
            $parentTitle = null;
            $archiveEntryPath = null;

            if ($doc->parent_document_id !== null) {
                $chain = $this->evaluateAncestorChain(
                    document: $doc,
                    procurementId: $procurementId,
                    platformId: $platformId,
                    knownDocsById: $knownDocsById,
                    linksByDocId: $linksByDocId,
                    versionsById: $versionsById,
                );

                if ($chain['valid']) {
                    $parentDocumentId = $doc->parent_document_id;
                    $parentVersionId = $version !== null ? $version['parent_version_id'] : null;
                    $parentTitle = $chain['direct_parent_title'];
                    $archiveEntryPath = $version !== null ? $version['archive_entry_path'] : null;
                } else {
                    $hasOwnActiveLink = isset($linksByDocId[$docId]) && $linksByDocId[$docId]['removed_at'] === null;
                    if (! $hasOwnActiveLink) {
                        if (! $chain['inaccessible']) {
                            $exclusions[] = new PackageExclusion($docId, PackageExclusionReason::UnverifiedParentChain);
                        }

                        continue;
                    }
                    // Дочерний документ имеет собственную активную связь с закупкой,
                    // но предок недоступен или невалиден: имя, ID и путь предка не раскрываем.
                }
            }

            $workingDocumentIds[] = $docId;
            if ($version !== null) {
                $workingVersionIds[] = $version['id'];
            }

            $workingEntries[] = [
                'document' => $doc,
                'version' => $version,
                'parent_document_id' => $parentDocumentId,
                'parent_version_id' => $parentVersionId,
                'parent_title' => $parentTitle,
                'archive_entry_path' => $archiveEntryPath,
            ];
        }

        [$screeningByVersion, $extractionByVersion, $analysisFingerprints] = $scope->analyses !== null
            ? $this->loadActiveAnalyses($scope->analyses, $workingVersionIds)
            : [[], [], []];

        [$estimatesByVersion, $estimateFingerprints] = $scope->estimates !== null
            ? $this->loadPrimaryEstimates($scope->estimates, $procurementId, $platformId, $workingVersionIds)
            : [[], []];

        $workSignals = $this->loadWorkSignals(
            workingDocumentIds: $workingDocumentIds,
            workingVersionIds: $workingVersionIds,
            capabilities: $capabilities,
        );

        /** @var list<PackageDocument> $packageDocuments */
        $packageDocuments = [];
        $analyzedCount = 0;
        $classifiedSkipCount = 0;
        $pendingCount = 0;
        $toolFailureCount = 0;
        $sourceUnavailableCount = 0;
        $withVersionCount = 0;
        $withScreeningCount = 0;
        $withTechSpecScreeningCount = 0;
        $withPrimaryEstimateCount = 0;

        foreach ($workingEntries as $entry) {
            $doc = $entry['document'];
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $version = $entry['version'];
            $versionId = $version !== null ? $version['id'] : null;

            $screening = $versionId !== null ? ($screeningByVersion[$versionId] ?? null) : null;
            $extraction = $versionId !== null ? ($extractionByVersion[$versionId] ?? null) : null;
            $primaryEstimateIds = $versionId !== null ? ($estimatesByVersion[$versionId] ?? []) : [];
            $primaryEstimateCount = count($primaryEstimateIds);
            $primaryEstimateId = $primaryEstimateIds[0] ?? null;

            $screeningId = $screening !== null ? $this->requireInt($screening->getKey(), 'analysis.id') : null;
            $screeningDocType = ($screening !== null && is_string($screening->document_type))
                ? AiDocumentType::tryFrom($screening->document_type)
                : null;
            $storedScreening = $screening?->storedScreeningResult();
            $screeningDisposition = $storedScreening?->decision->disposition;
            $screeningDecisionReason = $storedScreening?->decision->reason;
            $screeningSummary = $storedScreening?->summary;
            $screeningResultReadable = $storedScreening !== null;
            $acceptedId = $extraction !== null ? $this->requireInt($extraction->getKey(), 'analysis.id') : null;
            $screeningPreliminary = $screeningId !== null && $acceptedId === null && $primaryEstimateCount === 0;

            $hasVersion = $version !== null;
            $hasOriginalBlob = $version !== null && $version['has_original_blob'];
            $hasTextRepresentation = $version !== null && $version['has_text_representation'];
            $hasAnyRepresentation = $version !== null && $version['has_any_representation'];

            $docSignals = $workSignals['by_document'][$docId] ?? ['active' => [], 'failed' => []];
            $verSignals = $versionId !== null
                ? ($workSignals['by_version'][$versionId] ?? ['active' => [], 'failed' => []])
                : ['active' => [], 'failed' => []];

            [$status, $reason] = $this->classifyDocument(
                document: $doc,
                hasVersion: $hasVersion,
                hasOriginalBlob: $hasOriginalBlob,
                hasAnyRepresentation: $hasAnyRepresentation,
                screeningId: $screeningId,
                screeningDisposition: $screeningDisposition,
                screeningResultReadable: $screeningResultReadable,
                acceptedId: $acceptedId,
                primaryEstimateCount: $primaryEstimateCount,
                capabilities: $capabilities,
                activeStages: array_values(array_unique([...$docSignals['active'], ...$verSignals['active']])),
                failedStages: array_values(array_unique([...$docSignals['failed'], ...$verSignals['failed']])),
            );

            match ($status) {
                PackageDocumentStatus::Analyzed => $analyzedCount++,
                PackageDocumentStatus::ClassifiedSkip => $classifiedSkipCount++,
                PackageDocumentStatus::Pending => $pendingCount++,
                PackageDocumentStatus::ToolFailure => $toolFailureCount++,
                PackageDocumentStatus::SourceUnavailable => $sourceUnavailableCount++,
            };

            if ($hasVersion) {
                $withVersionCount++;
            }

            if ($screeningId !== null) {
                $withScreeningCount++;
                if ($screeningDocType === AiDocumentType::TechSpec) {
                    $withTechSpecScreeningCount++;
                }
            }

            if ($primaryEstimateCount > 0) {
                $withPrimaryEstimateCount++;
            }

            $packageDocuments[] = new PackageDocument(
                snapshotId: $snapshotId,
                documentId: $docId,
                title: $doc->title,
                extension: $doc->extension,
                documentStatus: $doc->status,
                versionId: $versionId,
                parentDocumentId: $entry['parent_document_id'],
                parentVersionId: $entry['parent_version_id'],
                parentTitle: $entry['parent_title'],
                archiveEntryPath: $entry['archive_entry_path'],
                screeningId: $screeningId,
                screeningDocumentType: $screeningDocType,
                screeningDisposition: $screeningDisposition,
                screeningDecisionReason: $screeningDecisionReason,
                screeningSummary: $screeningSummary,
                screeningResultReadable: $screeningResultReadable,
                screeningPreliminary: $screeningPreliminary,
                acceptedId: $acceptedId,
                primaryEstimateId: $primaryEstimateId,
                primaryEstimateIds: $primaryEstimateIds,
                primaryEstimateCount: $primaryEstimateCount,
                hasVersion: $hasVersion,
                hasOriginalBlob: $hasOriginalBlob,
                hasTextRepresentation: $hasTextRepresentation,
                status: $status,
                reason: $reason,
            );
        }

        $counts = new PackageCounts(
            totalDocs: count($packageDocuments),
            analyzed: $analyzedCount,
            classifiedSkip: $classifiedSkipCount,
            pending: $pendingCount,
            toolFailure: $toolFailureCount,
            sourceUnavailable: $sourceUnavailableCount,
            withVersion: $withVersionCount,
            withScreening: $withScreeningCount,
            withTechSpecScreening: $withTechSpecScreeningCount,
            withPrimaryEstimate: $withPrimaryEstimateCount,
        );

        $coverage = $this->resolveCoverage($counts, $capabilities);

        $compositionKey = $this->computeCompositionKey(
            procurementId: $procurementId,
            revisionId: $revisionId,
            generation: $generation,
            capabilities: $capabilities,
            documentFingerprints: $documentFingerprints,
            analysisFingerprints: $analysisFingerprints,
            estimateFingerprints: $estimateFingerprints,
        );

        return [
            new PackageSnapshot(
                id: $snapshotId,
                subject: $subject,
                procurementId: $procurementId,
                revisionRef: $revisionId !== null ? (string) $revisionId : null,
                observedAt: $observedAt,
                asOf: $observedAt,
                generation: $generation,
                rulesVersion: self::RULES_VERSION,
                compositionKey: $compositionKey,
                coverage: $coverage,
                counts: $counts,
                documents: $packageDocuments,
                exclusions: $exclusions,
                capabilities: $capabilities,
                readAttempts: $attempt,
            ),
            $workingVersionIds,
        ];
    }

    /**
     * @param  Builder<Document>  $documentsScope
     * @return EloquentCollection<int, Document>
     */
    private function loadProcurementDocuments(Builder $documentsScope, int $procurementId, int $platformId): EloquentCollection
    {
        return (clone $documentsScope)
            ->publicPlatform()
            ->where('prc_documents.procurement_id', $procurementId)
            ->where('prc_documents.platform_id', $platformId)
            ->orderBy('prc_documents.id')
            ->select([
                'prc_documents.id',
                'prc_documents.procurement_id',
                'prc_documents.platform_id',
                'prc_documents.title',
                'prc_documents.extension',
                'prc_documents.status',
                'prc_documents.source_url',
                'prc_documents.access_descriptor',
                'prc_documents.current_version_id',
                'prc_documents.parent_document_id',
                'prc_documents.archive_depth',
                'prc_documents.deduplicated_by_document_id',
                'prc_documents.deduplication_reason',
                'prc_documents.removed_at',
                'prc_documents.unprocessable_reason',
                'prc_documents.failed_permanently',
                'prc_documents.head_generation',
            ])
            ->get();
    }

    /**
     * Пакетно подгружает предков, которых нет в исходном списке документов закупки,
     * применяя действующую политику видимости `$documentsScope` на каждом переходе.
     *
     * @param  Builder<Document>  $documentsScope
     * @param  array<int, Document>  $knownDocsById
     */
    private function loadMissingAncestors(Builder $documentsScope, array &$knownDocsById): void
    {
        /** @var array<int, true> $attempted */
        $attempted = [];

        for ($depth = 0; $depth < self::MAX_ARCHIVE_DEPTH; $depth++) {
            /** @var list<int> $missingIds */
            $missingIds = [];

            foreach ($knownDocsById as $doc) {
                $parentId = $doc->parent_document_id;
                if ($parentId !== null && ! isset($knownDocsById[$parentId]) && ! isset($attempted[$parentId])) {
                    $missingIds[] = $parentId;
                    $attempted[$parentId] = true;
                }
            }

            if ($missingIds === []) {
                return;
            }

            $parents = (clone $documentsScope)
                ->publicPlatform()
                ->whereIn('prc_documents.id', $missingIds)
                ->select([
                    'prc_documents.id',
                    'prc_documents.procurement_id',
                    'prc_documents.platform_id',
                    'prc_documents.title',
                    'prc_documents.status',
                    'prc_documents.current_version_id',
                    'prc_documents.parent_document_id',
                    'prc_documents.deduplicated_by_document_id',
                    'prc_documents.removed_at',
                ])
                ->get();

            foreach ($parents as $parent) {
                $parentId = $this->requireInt($parent->getKey(), 'parent_document.id');
                $knownDocsById[$parentId] = $parent;
            }
        }
    }

    /**
     * @param  list<int>  $documentIds
     * @return array<int, array{removed_at: ?string}>
     */
    private function loadProcurementLinks(int $procurementId, array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $rows = DB::table('prc_procurement_documents')
            ->where('procurement_id', $procurementId)
            ->whereIn('document_id', $documentIds)
            ->get(['document_id', 'removed_at']);

        $links = [];
        foreach ($rows as $row) {
            $docId = $this->requireInt($row->document_id, 'prc_procurement_documents.document_id');
            $links[$docId] = [
                'removed_at' => $this->nullableString($row->removed_at),
            ];
        }

        return $links;
    }

    /**
     * @param  array<int, Document>  $knownDocsById
     * @return list<int>
     */
    private function collectCurrentVersionIds(array $knownDocsById): array
    {
        $versionIds = [];
        foreach ($knownDocsById as $doc) {
            $versionId = $this->nullableInt($doc->getAttribute('current_version_id'));
            if ($versionId !== null) {
                $versionIds[$versionId] = $versionId;
            }
        }

        return array_values($versionIds);
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, array{id: int, document_id: int, parent_version_id: ?int, archive_entry_path: ?string, has_original_blob: bool, has_text_representation: bool, has_any_representation: bool}>
     */
    private function loadVersionsAndArtifacts(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $rows = DB::table('prc_document_versions as v')
            ->leftJoin('prc_document_blobs as b', 'b.id', '=', 'v.blob_id')
            ->whereIn('v.id', $versionIds)
            ->selectRaw(
                'v.id, v.document_id, v.parent_version_id, v.archive_entry_path, '
                .'(b.id IS NOT NULL AND b.verified_at IS NOT NULL AND b.evicted_at IS NULL AND b.deletion_marked_at IS NULL) AS has_original_blob, '
                .'EXISTS (SELECT 1 FROM prc_document_representations r JOIN prc_document_blobs rb ON rb.id = r.blob_id '
                ."WHERE r.document_version_id = v.id AND r.kind = 'text' "
                .'AND rb.verified_at IS NOT NULL AND rb.evicted_at IS NULL AND rb.deletion_marked_at IS NULL) AS has_text_representation, '
                .'EXISTS (SELECT 1 FROM prc_document_representations r JOIN prc_document_blobs rb ON rb.id = r.blob_id '
                .'WHERE r.document_version_id = v.id '
                .'AND rb.verified_at IS NOT NULL AND rb.evicted_at IS NULL AND rb.deletion_marked_at IS NULL) AS has_any_representation',
            )
            ->get();

        $versions = [];
        foreach ($rows as $row) {
            $id = $this->requireInt($row->id, 'prc_document_versions.id');
            $versions[$id] = [
                'id' => $id,
                'document_id' => $this->requireInt($row->document_id, 'prc_document_versions.document_id'),
                'parent_version_id' => $this->nullableInt($row->parent_version_id),
                'archive_entry_path' => $this->nullableString($row->archive_entry_path),
                'has_original_blob' => $this->toBool($row->has_original_blob),
                'has_text_representation' => $this->toBool($row->has_text_representation),
                'has_any_representation' => $this->toBool($row->has_any_representation),
            ];
        }

        return $versions;
    }

    /**
     * Проверяет всю цепочку предков вложенного документа с применением политики видимости
     * и правил актуальности на каждом переходе.
     *
     * @param  array<int, Document>  $knownDocsById
     * @param  array<int, array{removed_at: ?string}>  $linksByDocId
     * @param  array<int, array{id: int, document_id: int, parent_version_id: ?int, archive_entry_path: ?string, has_original_blob: bool, has_text_representation: bool, has_any_representation: bool}>  $versionsById
     * @return array{valid: bool, inaccessible: bool, direct_parent_title: ?string}
     */
    private function evaluateAncestorChain(
        Document $document,
        int $procurementId,
        int $platformId,
        array $knownDocsById,
        array $linksByDocId,
        array $versionsById,
    ): array {
        $docId = $this->requireInt($document->getKey(), 'document.id');
        /** @var array<int, true> $visited */
        $visited = [$docId => true];
        $cursor = $document;
        $directParentTitle = null;

        for ($depth = 0; $depth < self::MAX_ARCHIVE_DEPTH; $depth++) {
            $parentId = $cursor->parent_document_id;
            if ($parentId === null) {
                return [
                    'valid' => true,
                    'inaccessible' => false,
                    'direct_parent_title' => $directParentTitle,
                ];
            }

            if (isset($visited[$parentId])) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }
            $visited[$parentId] = true;

            $parent = $knownDocsById[$parentId] ?? null;
            if ($parent === null) {
                return ['valid' => false, 'inaccessible' => true, 'direct_parent_title' => null];
            }

            if ($parent->procurement_id !== $procurementId || $parent->platform_id !== $platformId) {
                return ['valid' => false, 'inaccessible' => true, 'direct_parent_title' => null];
            }

            $parentLinkRemoved = ($linksByDocId[$parentId]['removed_at'] ?? null) !== null;
            if (
                $parent->removed_at !== null
                || $parentLinkRemoved
                || $parent->deduplicated_by_document_id !== null
                || $parent->status === DocumentStatus::DeduplicatedSibling
            ) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }

            $cursorVersionId = $this->nullableInt($cursor->getAttribute('current_version_id'));
            $parentVersionIdOnChild = $cursorVersionId !== null ? ($versionsById[$cursorVersionId]['parent_version_id'] ?? null) : null;
            $parentCurrentVersionId = $this->nullableInt($parent->getAttribute('current_version_id'));

            if ($parentVersionIdOnChild !== null && $parentCurrentVersionId !== null && $parentVersionIdOnChild !== $parentCurrentVersionId) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }

            if ($depth === 0) {
                $directParentTitle = $parent->title;
            }

            $cursor = $parent;
        }

        return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
    }

    /**
     * @param  Builder<Analysis>  $analysesScope
     * @param  list<int>  $versionIds
     * @return array{
     *     0: array<int, Analysis>,
     *     1: array<int, Analysis>,
     *     2: list<array{id: int, document_version_id: int, step: string, review_status: string}>
     * }
     */
    private function loadActiveAnalyses(Builder $analysesScope, array $versionIds): array
    {
        if ($versionIds === []) {
            return [[], [], []];
        }

        $analyses = (clone $analysesScope)
            ->publicPlatform()
            ->active()
            ->where('prc_ai_analyses.status', AnalysisStatus::Succeeded->value)
            ->whereIn('prc_ai_analyses.step', [AnalysisStep::Screening->value, AnalysisStep::Extraction->value])
            ->whereIn('prc_ai_analyses.document_version_id', $versionIds)
            ->orderBy('prc_ai_analyses.id')
            ->select([
                'prc_ai_analyses.id',
                'prc_ai_analyses.document_version_id',
                'prc_ai_analyses.analysis_run_id',
                'prc_ai_analyses.step',
                'prc_ai_analyses.status',
                'prc_ai_analyses.document_type',
                'prc_ai_analyses.result',
                'prc_ai_analyses.review_status',
                'prc_ai_analyses.superseded_at',
            ])
            ->get();

        $screeningByVersion = [];
        $extractionByVersion = [];
        $fingerprints = [];

        foreach ($analyses as $analysis) {
            $id = $this->requireInt($analysis->getKey(), 'analysis.id');
            $fingerprints[] = [
                'id' => $id,
                'document_version_id' => $analysis->document_version_id,
                'step' => $analysis->step->value,
                'review_status' => $analysis->review_status->value,
            ];

            match ($analysis->step) {
                AnalysisStep::Screening => $screeningByVersion[$analysis->document_version_id] = $analysis,
                AnalysisStep::Extraction => $extractionByVersion[$analysis->document_version_id] = $analysis,
            };
        }

        return [$screeningByVersion, $extractionByVersion, $fingerprints];
    }

    /**
     * @param  Builder<Estimate>  $estimatesScope
     * @param  list<int>  $versionIds
     * @return array{
     *     0: array<int, list<int>>,
     *     1: list<array{id: int, document_version_id: int, analysis_run_id: ?string, validation_status: string}>
     * }
     */
    private function loadPrimaryEstimates(
        Builder $estimatesScope,
        int $procurementId,
        int $platformId,
        array $versionIds,
    ): array {
        if ($versionIds === []) {
            return [[], []];
        }

        $estimates = (clone $estimatesScope)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->where('prc_estimates.procurement_id', $procurementId)
            ->where('prc_estimates.platform_id', $platformId)
            ->whereIn('prc_estimates.document_version_id', $versionIds)
            ->orderBy('prc_estimates.ordinal')
            ->orderBy('prc_estimates.id')
            ->select([
                'prc_estimates.id',
                'prc_estimates.document_version_id',
                'prc_estimates.analysis_run_id',
                'prc_estimates.validation_status',
            ])
            ->get();

        /** @var array<int, list<int>> $byVersion */
        $byVersion = [];
        $fingerprints = [];

        foreach ($estimates as $estimate) {
            $id = $this->requireInt($estimate->getKey(), 'estimate.id');
            $byVersion[$estimate->document_version_id][] = $id;
            $fingerprints[] = [
                'id' => $id,
                'document_version_id' => $estimate->document_version_id,
                'analysis_run_id' => $estimate->analysis_run_id,
                'validation_status' => $estimate->validation_status,
            ];
        }

        usort(
            $fingerprints,
            static fn (array $a, array $b): int => $a['id'] <=> $b['id'],
        );

        return [$byVersion, $fingerprints];
    }

    /**
     * Загружает сигналы активных и сбойных работ строго по разрешённым стадиям (без утечки скрытых анализов).
     *
     * @param  list<int>  $workingDocumentIds
     * @param  list<int>  $workingVersionIds
     * @return array{
     *     by_document: array<int, array{active: list<string>, failed: list<string>}>,
     *     by_version: array<int, array{active: list<string>, failed: list<string>}>
     * }
     */
    private function loadWorkSignals(
        array $workingDocumentIds,
        array $workingVersionIds,
        PackageReadCapabilities $capabilities,
    ): array {
        if ($workingDocumentIds === []) {
            return ['by_document' => [], 'by_version' => []];
        }

        $stages = [
            StageCode::Download->value,
            StageCode::Prepare->value,
        ];

        if ($capabilities->canReadAnalyses) {
            $stages[] = StageCode::Screening->value;
        }

        if ($capabilities->canReadAnalyses || $capabilities->canReadEstimates) {
            $stages[] = StageCode::Extraction->value;
            $stages[] = StageCode::Publication->value;
        }

        $rows = DB::table('prc_process_work')
            ->whereIn('stage', $stages)
            ->whereIn('state', [
                WorkState::Ready->value,
                WorkState::Admitted->value,
                WorkState::Running->value,
                WorkState::Deferred->value,
                WorkState::Blocked->value,
                WorkState::FailedItem->value,
            ])
            ->where(static function (QueryBuilder $query) use ($workingDocumentIds, $workingVersionIds): void {
                $query->whereIn('document_id', $workingDocumentIds);
                if ($workingVersionIds !== []) {
                    $query->orWhereIn('document_version_id', $workingVersionIds);
                }
            })
            ->get(['document_id', 'document_version_id', 'stage', 'state']);

        $byDocument = [];
        $byVersion = [];

        foreach ($rows as $row) {
            $stage = $this->nullableString($row->stage);
            $state = $this->nullableString($row->state);
            if ($stage === null || $state === null) {
                continue;
            }

            $bucket = ($state === WorkState::Blocked->value || $state === WorkState::FailedItem->value) ? 'failed' : 'active';
            $docId = $this->nullableInt($row->document_id);
            $verId = $this->nullableInt($row->document_version_id);

            if ($docId !== null) {
                $byDocument[$docId] ??= ['active' => [], 'failed' => []];
                $byDocument[$docId][$bucket][] = $stage;
            }

            if ($verId !== null) {
                $byVersion[$verId] ??= ['active' => [], 'failed' => []];
                $byVersion[$verId][$bucket][] = $stage;
            }
        }

        return ['by_document' => $byDocument, 'by_version' => $byVersion];
    }

    /**
     * Детерминированная классификация Zero Silent Loss для одного рабочего документа.
     *
     * @param  list<string>  $activeStages
     * @param  list<string>  $failedStages
     * @return array{0: PackageDocumentStatus, 1: string}
     */
    private function classifyDocument(
        Document $document,
        bool $hasVersion,
        bool $hasOriginalBlob,
        bool $hasAnyRepresentation,
        ?int $screeningId,
        ?ScreeningDisposition $screeningDisposition,
        bool $screeningResultReadable,
        ?int $acceptedId,
        int $primaryEstimateCount,
        PackageReadCapabilities $capabilities,
        array $activeStages,
        array $failedStages,
    ): array {
        if ($primaryEstimateCount > 0) {
            return [PackageDocumentStatus::Analyzed, 'primary_estimate'];
        }

        if ($acceptedId !== null) {
            return [PackageDocumentStatus::Analyzed, 'extraction_accepted'];
        }

        if ($screeningId !== null) {
            if ($screeningDisposition === ScreeningDisposition::Ignore) {
                return [PackageDocumentStatus::ClassifiedSkip, 'screening_ignore'];
            }

            if ($screeningDisposition === ScreeningDisposition::Extract) {
                if (in_array(StageCode::Extraction->value, $failedStages, true) || in_array(StageCode::Publication->value, $failedStages, true)) {
                    return [PackageDocumentStatus::ToolFailure, 'extraction_failed'];
                }

                if (in_array(StageCode::Extraction->value, $activeStages, true) || in_array(StageCode::Publication->value, $activeStages, true)) {
                    return [PackageDocumentStatus::Pending, 'extraction_pending'];
                }
            }

            return [
                PackageDocumentStatus::Analyzed,
                $screeningResultReadable ? 'screening_analyzed' : 'screening_unreadable',
            ];
        }

        if ($document->status === DocumentStatus::Unprocessable) {
            $unprocessableReason = $this->resolveUnprocessableReason($document);
            if ($unprocessableReason === UnprocessableReason::SignatureFile) {
                return [PackageDocumentStatus::ClassifiedSkip, UnprocessableReason::SignatureFile->value];
            }

            return [
                PackageDocumentStatus::ToolFailure,
                $unprocessableReason !== null ? $unprocessableReason->value : 'unprocessable',
            ];
        }

        if (! $hasVersion) {
            if (in_array(StageCode::Download->value, $failedStages, true)) {
                return [PackageDocumentStatus::SourceUnavailable, 'download_failed'];
            }

            if ($document->failed_permanently) {
                return [PackageDocumentStatus::SourceUnavailable, 'download_failed_permanently'];
            }

            $hasSourceLink = (is_string($document->source_url) && trim($document->source_url) !== '')
                || $document->getRawOriginal('access_descriptor') !== null;

            if (! $hasSourceLink && ! in_array(StageCode::Download->value, $activeStages, true)) {
                return [PackageDocumentStatus::SourceUnavailable, 'source_unavailable'];
            }

            return [PackageDocumentStatus::Pending, 'no_version'];
        }

        if ($document->status === DocumentStatus::Expanded) {
            return [PackageDocumentStatus::ClassifiedSkip, 'archive_container'];
        }

        $toolFailureStage = $this->firstMatchingStage($failedStages, [
            StageCode::Prepare->value,
            StageCode::Screening->value,
            StageCode::Extraction->value,
            StageCode::Publication->value,
        ]);

        if ($toolFailureStage !== null) {
            return [PackageDocumentStatus::ToolFailure, $toolFailureStage.'_failed'];
        }

        if ($document->failed_permanently) {
            return [PackageDocumentStatus::ToolFailure, 'processing_failed_permanently'];
        }

        if (! $hasOriginalBlob && ! $hasAnyRepresentation) {
            return [PackageDocumentStatus::SourceUnavailable, 'artifacts_unavailable'];
        }

        return [
            PackageDocumentStatus::Pending,
            $capabilities->canReadAnalyses ? 'awaiting_analysis' : 'analyses_restricted',
        ];
    }

    private function resolveCoverage(PackageCounts $counts, PackageReadCapabilities $capabilities): PackageCoverage
    {
        if (! $capabilities->canReadDocuments) {
            return PackageCoverage::Partial;
        }

        if ($counts->totalDocs === 0) {
            return PackageCoverage::Empty;
        }

        if (! $capabilities->isFull()) {
            return PackageCoverage::Partial;
        }

        if ($counts->pending > 0 || $counts->toolFailure > 0 || $counts->sourceUnavailable > 0) {
            return PackageCoverage::Partial;
        }

        return PackageCoverage::Complete;
    }

    /**
     * Контрольная пересъёмка ключа состава для обнаружения конкурентного изменения между чтениями.
     *
     * @param  list<int>  $workingVersionIds
     *
     * @throws AuthorizationException
     */
    private function verifyCompositionKey(
        PackageReadScope $scope,
        int $procurementId,
        PackageReadCapabilities $capabilities,
        array $workingVersionIds,
    ): string {
        if ($scope->procurements === null) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $procurement = $this->findVisibleProcurement($scope->procurements, $procurementId);
        if ($procurement === null) {
            throw new AuthorizationException('Procurement is not accessible.');
        }

        $platformId = $procurement->platform_id;
        $revisionId = $this->nullableInt($procurement->getAttribute('current_revision_id'));
        $generation = $procurement->head_generation;

        if ($scope->documents === null) {
            return $this->computeCompositionKey(
                procurementId: $procurementId,
                revisionId: $revisionId,
                generation: $generation,
                capabilities: $capabilities,
                documentFingerprints: [],
                analysisFingerprints: [],
                estimateFingerprints: [],
            );
        }

        $docs = (clone $scope->documents)
            ->publicPlatform()
            ->where('prc_documents.procurement_id', $procurementId)
            ->where('prc_documents.platform_id', $platformId)
            ->orderBy('prc_documents.id')
            ->select([
                'prc_documents.id',
                'prc_documents.head_generation',
                'prc_documents.current_version_id',
                'prc_documents.status',
                'prc_documents.removed_at',
                'prc_documents.deduplicated_by_document_id',
            ])
            ->get();

        $docIds = [];
        foreach ($docs as $doc) {
            $docIds[] = $this->requireInt($doc->getKey(), 'document.id');
        }

        $linksByDocId = $this->loadProcurementLinks($procurementId, $docIds);

        $documentFingerprints = [];
        foreach ($docs as $doc) {
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $documentFingerprints[] = [
                'id' => $docId,
                'head_generation' => $doc->head_generation,
                'current_version_id' => $this->nullableInt($doc->getAttribute('current_version_id')),
                'status' => $doc->status->value,
                'removed_at' => $doc->removed_at?->toIso8601String(),
                'link_removed_at' => $linksByDocId[$docId]['removed_at'] ?? null,
                'deduplicated_by_document_id' => $doc->deduplicated_by_document_id,
            ];
        }

        $analysisFingerprints = [];
        if ($scope->analyses !== null && $workingVersionIds !== []) {
            $analyses = (clone $scope->analyses)
                ->publicPlatform()
                ->active()
                ->where('prc_ai_analyses.status', AnalysisStatus::Succeeded->value)
                ->whereIn('prc_ai_analyses.step', [AnalysisStep::Screening->value, AnalysisStep::Extraction->value])
                ->whereIn('prc_ai_analyses.document_version_id', $workingVersionIds)
                ->orderBy('prc_ai_analyses.id')
                ->select([
                    'prc_ai_analyses.id',
                    'prc_ai_analyses.document_version_id',
                    'prc_ai_analyses.step',
                    'prc_ai_analyses.review_status',
                ])
                ->get();

            foreach ($analyses as $analysis) {
                $analysisFingerprints[] = [
                    'id' => $this->requireInt($analysis->getKey(), 'analysis.id'),
                    'document_version_id' => $analysis->document_version_id,
                    'step' => $analysis->step->value,
                    'review_status' => $analysis->review_status->value,
                ];
            }
        }

        $estimateFingerprints = [];
        if ($scope->estimates !== null && $workingVersionIds !== []) {
            $estimates = (clone $scope->estimates)
                ->publicPlatform()
                ->primary()
                ->nonDuplicate()
                ->where('prc_estimates.procurement_id', $procurementId)
                ->where('prc_estimates.platform_id', $platformId)
                ->whereIn('prc_estimates.document_version_id', $workingVersionIds)
                ->orderBy('prc_estimates.id')
                ->select([
                    'prc_estimates.id',
                    'prc_estimates.document_version_id',
                    'prc_estimates.analysis_run_id',
                    'prc_estimates.validation_status',
                ])
                ->get();

            foreach ($estimates as $estimate) {
                $estimateFingerprints[] = [
                    'id' => $this->requireInt($estimate->getKey(), 'estimate.id'),
                    'document_version_id' => $estimate->document_version_id,
                    'analysis_run_id' => $estimate->analysis_run_id,
                    'validation_status' => $estimate->validation_status,
                ];
            }
        }

        return $this->computeCompositionKey(
            procurementId: $procurementId,
            revisionId: $revisionId,
            generation: $generation,
            capabilities: $capabilities,
            documentFingerprints: $documentFingerprints,
            analysisFingerprints: $analysisFingerprints,
            estimateFingerprints: $estimateFingerprints,
        );
    }

    /**
     * @param  list<array{id: int, head_generation: int, current_version_id: ?int, status: string, removed_at: ?string, link_removed_at: ?string, deduplicated_by_document_id: ?int}>  $documentFingerprints
     * @param  list<array{id: int, document_version_id: int, step: string, review_status: string}>  $analysisFingerprints
     * @param  list<array{id: int, document_version_id: int, analysis_run_id: ?string, validation_status: string}>  $estimateFingerprints
     */
    private function computeCompositionKey(
        int $procurementId,
        ?int $revisionId,
        int $generation,
        PackageReadCapabilities $capabilities,
        array $documentFingerprints,
        array $analysisFingerprints,
        array $estimateFingerprints,
    ): string {
        $payload = [
            'rules_version' => self::RULES_VERSION,
            'procurement_id' => $procurementId,
            'revision_id' => $revisionId,
            'generation' => $generation,
            'capabilities' => [
                'documents' => $capabilities->canReadDocuments,
                'analyses' => $capabilities->canReadAnalyses,
                'estimates' => $capabilities->canReadEstimates,
            ],
            'documents' => $documentFingerprints,
            'analyses' => $analysisFingerprints,
            'estimates' => $estimateFingerprints,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function resolveUnprocessableReason(Document $document): ?UnprocessableReason
    {
        $value = $document->getAttribute('unprocessable_reason');
        if ($value instanceof UnprocessableReason) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return UnprocessableReason::tryFrom($value);
        }

        return null;
    }

    /**
     * @param  list<string>  $presentStages
     * @param  list<string>  $candidates
     */
    private function firstMatchingStage(array $presentStages, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $presentStages, true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function requireInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new LogicException("Expected integer for {$field}.");
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return $value;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 't', 'true', 'y', 'yes'], true);
        }

        return false;
    }
}
