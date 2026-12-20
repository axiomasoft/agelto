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
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

    private const int MAX_READ_ATTEMPTS = 2;

    /**
     * @param  (Closure(int): void)|null  $afterSnapshotRead  Тестовый хук между чтением и контрольной пересъёмкой состава.
     */
    public function __construct(
        private PackageAncestorChainEvaluator $ancestors = new PackageAncestorChainEvaluator,
        private PackageWorkSignalLoader $workSignals = new PackageWorkSignalLoader,
        private PackageDocumentClassifier $classifier = new PackageDocumentClassifier,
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
                correctionFingerprints: [],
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

        $knownDocsById = $this->ancestors->loadMissingAncestors($scope->documents, $knownDocsById);
        $linksByDocId = $this->loadProcurementLinks($procurementId, array_keys($knownDocsById));

        /** @var list<PackageExclusion> $exclusions */
        $exclusions = [];
        /** @var list<Document> $activeCandidates */
        $activeCandidates = [];
        /** @var list<array{id: int, head_generation: int, current_version_id: ?int, parent_document_id: ?int, status: string, removed_at: ?string, link_removed_at: ?string, deduplicated_by_document_id: ?int}> $documentFingerprints */
        $documentFingerprints = [];

        foreach ($rawDocs as $doc) {
            $docId = $this->requireInt($doc->getKey(), 'document.id');
            $linkRemovedAt = $linksByDocId[$docId]['removed_at'] ?? null;

            $documentFingerprints[] = [
                'id' => $docId,
                'head_generation' => $doc->head_generation,
                'current_version_id' => $this->nullableInt($doc->getAttribute('current_version_id')),
                'parent_document_id' => $doc->parent_document_id,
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

        $versionsById = $this->loadVersionsAndArtifacts($this->collectCurrentVersionIds($knownDocsById));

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
                $chain = $this->ancestors->evaluate(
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

        [$screeningByVersion, $extractionByVersion, $analysisFingerprints, $activeAnalysisIds] = $scope->analyses !== null
            ? $this->loadActiveAnalyses($scope->analyses, $workingVersionIds)
            : [[], [], [], []];

        [$estimatesByVersion, $estimateFingerprints, $primaryEstimateIdsAll] = $scope->estimates !== null
            ? $this->loadPrimaryEstimates($scope->estimates, $procurementId, $platformId, $workingVersionIds)
            : [[], [], []];

        $correctionFingerprints = $this->loadAppliedCorrectionFingerprints(
            analysisIds: $activeAnalysisIds,
            estimateIds: $primaryEstimateIdsAll,
            capabilities: $capabilities,
        );

        $workSignals = $this->workSignals->load(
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
            $screeningReviewStatus = $screening?->review_status;
            $screeningResultReadable = $storedScreening !== null;
            $acceptedId = $extraction !== null ? $this->requireInt($extraction->getKey(), 'analysis.id') : null;
            $acceptedReviewStatus = $extraction?->review_status;
            $screeningPreliminary = $screeningId !== null && $acceptedId === null && $primaryEstimateCount === 0;

            $hasVersion = $version !== null;
            $hasOriginalBlob = $version !== null && $version['has_original_blob'];
            $hasTextRepresentation = $version !== null && $version['has_text_representation'];
            $hasAnyRepresentation = $version !== null && $version['has_any_representation'];

            $docSignals = $workSignals['by_document'][$docId] ?? ['active' => [], 'failed' => []];
            $verSignals = $versionId !== null
                ? ($workSignals['by_version'][$versionId] ?? ['active' => [], 'failed' => []])
                : ['active' => [], 'failed' => []];

            [$status, $reason] = $this->classifier->classify(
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
                screeningReviewStatus: $screeningReviewStatus,
                screeningResultReadable: $screeningResultReadable,
                screeningPreliminary: $screeningPreliminary,
                acceptedId: $acceptedId,
                acceptedReviewStatus: $acceptedReviewStatus,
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

        $coverage = $this->classifier->resolveCoverage($counts, $capabilities);

        $compositionKey = $this->computeCompositionKey(
            procurementId: $procurementId,
            revisionId: $revisionId,
            generation: $generation,
            capabilities: $capabilities,
            documentFingerprints: $documentFingerprints,
            analysisFingerprints: $analysisFingerprints,
            estimateFingerprints: $estimateFingerprints,
            correctionFingerprints: $correctionFingerprints,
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
                'prc_documents.last_error',
                'prc_documents.unprocessable_reason',
                'prc_documents.failed_permanently',
                'prc_documents.head_generation',
            ])
            ->get();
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
     * Загружает активные боевые успешные анализы (`superseded_at IS NULL AND is_shadow = false`,
     * совпадает с `prc_ai_analyses_active_version_step_unique`), исключая отклонённые экспертом
     * (`review_status = rejected`) из принятого состава, но сохраняя их в отпечатке согласованности.
     *
     * @param  Builder<Analysis>  $analysesScope
     * @param  list<int>  $versionIds
     * @return array{
     *     0: array<int, Analysis>,
     *     1: array<int, Analysis>,
     *     2: list<array{id: int, document_version_id: int, step: string, document_type: ?string, review_status: string, updated_at: ?string}>,
     *     3: list<int>
     * }
     */
    private function loadActiveAnalyses(Builder $analysesScope, array $versionIds): array
    {
        if ($versionIds === []) {
            return [[], [], [], []];
        }

        $analyses = (clone $analysesScope)
            ->publicPlatform()
            ->active()
            ->where('prc_ai_analyses.is_shadow', false)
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
                'prc_ai_analyses.updated_at',
            ])
            ->get();

        $screeningByVersion = [];
        $extractionByVersion = [];
        $fingerprints = [];
        $activeIds = [];

        foreach ($analyses as $analysis) {
            $id = $this->requireInt($analysis->getKey(), 'analysis.id');
            $activeIds[] = $id;
            $fingerprints[] = [
                'id' => $id,
                'document_version_id' => $analysis->document_version_id,
                'step' => $analysis->step->value,
                'document_type' => $analysis->document_type,
                'review_status' => $analysis->review_status->value,
                'updated_at' => $this->timestampString($analysis->getAttribute('updated_at')),
            ];

            if ($analysis->review_status === ReviewStatus::Rejected) {
                continue;
            }

            match ($analysis->step) {
                AnalysisStep::Screening => $screeningByVersion[$analysis->document_version_id] = $analysis,
                AnalysisStep::Extraction => $extractionByVersion[$analysis->document_version_id] = $analysis,
            };
        }

        return [$screeningByVersion, $extractionByVersion, $fingerprints, $activeIds];
    }

    /**
     * Загружает основные проекции смет по единому контракту `Estimate::scopePrimary()`
     * (совпадает с `EstimateSummaryRepository::currentEstimates()` на одинаковой видимости).
     *
     * @param  Builder<Estimate>  $estimatesScope
     * @param  list<int>  $versionIds
     * @return array{
     *     0: array<int, list<int>>,
     *     1: list<array{id: int, document_version_id: int, analysis_run_id: ?string, validation_status: string, duplicate_of_estimate_id: ?int}>,
     *     2: list<int>
     * }
     */
    private function loadPrimaryEstimates(
        Builder $estimatesScope,
        int $procurementId,
        int $platformId,
        array $versionIds,
    ): array {
        if ($versionIds === []) {
            return [[], [], []];
        }

        $estimates = (clone $estimatesScope)
            ->publicPlatform()
            ->primary()
            ->where('prc_estimates.procurement_id', $procurementId)
            ->where('prc_estimates.platform_id', $platformId)
            ->whereIn('prc_estimates.document_version_id', $versionIds)
            ->orderBy('prc_estimates.id')
            ->select([
                'prc_estimates.id',
                'prc_estimates.document_version_id',
                'prc_estimates.analysis_run_id',
                'prc_estimates.validation_status',
                'prc_estimates.duplicate_of_estimate_id',
            ])
            ->get();

        /** @var array<int, list<int>> $byVersion */
        $byVersion = [];
        $fingerprints = [];
        $estimateIds = [];

        foreach ($estimates as $estimate) {
            $id = $this->requireInt($estimate->getKey(), 'estimate.id');
            $estimateIds[] = $id;
            $byVersion[$estimate->document_version_id][] = $id;
            $fingerprints[] = [
                'id' => $id,
                'document_version_id' => $estimate->document_version_id,
                'analysis_run_id' => $estimate->analysis_run_id,
                'validation_status' => $estimate->validation_status,
                'duplicate_of_estimate_id' => $this->nullableInt($estimate->getAttribute('duplicate_of_estimate_id')),
            ];
        }

        return [$byVersion, $fingerprints, $estimateIds];
    }

    /**
     * Загружает отпечаток применённых коррекций по видимым анализам и сметам (S02).
     *
     * @param  list<int>  $analysisIds
     * @param  list<int>  $estimateIds
     * @return list<array{id: int, analysis_id: int, estimate_id: ?int, applied_at: ?string}>
     */
    private function loadAppliedCorrectionFingerprints(
        array $analysisIds,
        array $estimateIds,
        PackageReadCapabilities $capabilities,
    ): array {
        $allowedAnalysisIds = $capabilities->canReadAnalyses ? $analysisIds : [];
        $allowedEstimateIds = $capabilities->canReadEstimates ? $estimateIds : [];

        if ($allowedAnalysisIds === [] && $allowedEstimateIds === []) {
            return [];
        }

        $rows = DB::table('prc_ai_corrections')
            ->whereNotNull('applied_at')
            ->where(static function (QueryBuilder $query) use ($allowedAnalysisIds, $allowedEstimateIds): void {
                if ($allowedAnalysisIds !== [] && $allowedEstimateIds !== []) {
                    $query->whereIn('analysis_id', $allowedAnalysisIds)
                        ->orWhereIn('estimate_id', $allowedEstimateIds);
                } elseif ($allowedAnalysisIds !== []) {
                    $query->whereIn('analysis_id', $allowedAnalysisIds);
                } else {
                    $query->whereIn('estimate_id', $allowedEstimateIds);
                }
            })
            ->orderBy('id')
            ->get(['id', 'analysis_id', 'estimate_id', 'applied_at']);

        $fingerprints = [];
        foreach ($rows as $row) {
            $fingerprints[] = [
                'id' => $this->requireInt($row->id, 'prc_ai_corrections.id'),
                'analysis_id' => $this->requireInt($row->analysis_id, 'prc_ai_corrections.analysis_id'),
                'estimate_id' => $this->nullableInt($row->estimate_id),
                'applied_at' => $this->nullableString($row->applied_at),
            ];
        }

        return $fingerprints;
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
                correctionFingerprints: [],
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
                'prc_documents.parent_document_id',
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
                'parent_document_id' => $doc->parent_document_id,
                'status' => $doc->status->value,
                'removed_at' => $doc->removed_at?->toIso8601String(),
                'link_removed_at' => $linksByDocId[$docId]['removed_at'] ?? null,
                'deduplicated_by_document_id' => $doc->deduplicated_by_document_id,
            ];
        }

        $analysisFingerprints = [];
        $activeAnalysisIds = [];
        if ($scope->analyses !== null && $workingVersionIds !== []) {
            $analyses = (clone $scope->analyses)
                ->publicPlatform()
                ->active()
                ->where('prc_ai_analyses.is_shadow', false)
                ->where('prc_ai_analyses.status', AnalysisStatus::Succeeded->value)
                ->whereIn('prc_ai_analyses.step', [AnalysisStep::Screening->value, AnalysisStep::Extraction->value])
                ->whereIn('prc_ai_analyses.document_version_id', $workingVersionIds)
                ->orderBy('prc_ai_analyses.id')
                ->select([
                    'prc_ai_analyses.id',
                    'prc_ai_analyses.document_version_id',
                    'prc_ai_analyses.step',
                    'prc_ai_analyses.document_type',
                    'prc_ai_analyses.review_status',
                    'prc_ai_analyses.updated_at',
                ])
                ->get();

            foreach ($analyses as $analysis) {
                $analysisId = $this->requireInt($analysis->getKey(), 'analysis.id');
                $activeAnalysisIds[] = $analysisId;
                $analysisFingerprints[] = [
                    'id' => $analysisId,
                    'document_version_id' => $analysis->document_version_id,
                    'step' => $analysis->step->value,
                    'document_type' => $analysis->document_type,
                    'review_status' => $analysis->review_status->value,
                    'updated_at' => $this->timestampString($analysis->getAttribute('updated_at')),
                ];
            }
        }

        $estimateFingerprints = [];
        $primaryEstimateIds = [];
        if ($scope->estimates !== null && $workingVersionIds !== []) {
            $estimates = (clone $scope->estimates)
                ->publicPlatform()
                ->primary()
                ->where('prc_estimates.procurement_id', $procurementId)
                ->where('prc_estimates.platform_id', $platformId)
                ->whereIn('prc_estimates.document_version_id', $workingVersionIds)
                ->orderBy('prc_estimates.id')
                ->select([
                    'prc_estimates.id',
                    'prc_estimates.document_version_id',
                    'prc_estimates.analysis_run_id',
                    'prc_estimates.validation_status',
                    'prc_estimates.duplicate_of_estimate_id',
                ])
                ->get();

            foreach ($estimates as $estimate) {
                $estimateId = $this->requireInt($estimate->getKey(), 'estimate.id');
                $primaryEstimateIds[] = $estimateId;
                $estimateFingerprints[] = [
                    'id' => $estimateId,
                    'document_version_id' => $estimate->document_version_id,
                    'analysis_run_id' => $estimate->analysis_run_id,
                    'validation_status' => $estimate->validation_status,
                    'duplicate_of_estimate_id' => $this->nullableInt($estimate->getAttribute('duplicate_of_estimate_id')),
                ];
            }
        }

        $correctionFingerprints = $this->loadAppliedCorrectionFingerprints(
            analysisIds: $activeAnalysisIds,
            estimateIds: $primaryEstimateIds,
            capabilities: $capabilities,
        );

        return $this->computeCompositionKey(
            procurementId: $procurementId,
            revisionId: $revisionId,
            generation: $generation,
            capabilities: $capabilities,
            documentFingerprints: $documentFingerprints,
            analysisFingerprints: $analysisFingerprints,
            estimateFingerprints: $estimateFingerprints,
            correctionFingerprints: $correctionFingerprints,
        );
    }

    /**
     * @param  list<array{id: int, head_generation: int, current_version_id: ?int, parent_document_id: ?int, status: string, removed_at: ?string, link_removed_at: ?string, deduplicated_by_document_id: ?int}>  $documentFingerprints
     * @param  list<array{id: int, document_version_id: int, step: string, document_type: ?string, review_status: string, updated_at: ?string}>  $analysisFingerprints
     * @param  list<array{id: int, document_version_id: int, analysis_run_id: ?string, validation_status: string, duplicate_of_estimate_id: ?int}>  $estimateFingerprints
     * @param  list<array{id: int, analysis_id: int, estimate_id: ?int, applied_at: ?string}>  $correctionFingerprints
     */
    private function computeCompositionKey(
        int $procurementId,
        ?int $revisionId,
        int $generation,
        PackageReadCapabilities $capabilities,
        array $documentFingerprints,
        array $analysisFingerprints,
        array $estimateFingerprints,
        array $correctionFingerprints,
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
            'corrections' => $correctionFingerprints,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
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

    private function timestampString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if (is_string($value)) {
            return $value;
        }

        return null;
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
