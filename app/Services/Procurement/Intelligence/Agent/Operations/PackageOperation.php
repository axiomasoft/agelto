<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Dto\Procurement\Intelligence\Package\PackageDocument;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchQueryRepository;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationName;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;

/**
 * Read-only операция `package`: снимок состава пакета закупки, сметы, подтверждённые требования
 * и спорные позиции с побитовой идентичностью прав Filament/AzGuard (06.1a, S06, D01, I9).
 */
final readonly class PackageOperation implements AgentOperationInterface
{
    public const int MAX_DOCUMENTS_PER_PAGE = 30;

    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'procurement_id',
        'selection_id',
        'snapshot_id',
        'scope',
        'offset',
        'limit',
        'tenant_id',
    ];

    /** @var list<string> */
    private const array ALLOWED_SCOPES = [
        'full',
        'summary',
        'documents',
        'estimates',
        'requirements',
    ];

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private PackageReviewRepository $reviews = new PackageReviewRepository,
        private LinkDecisionRepository $linkDecisions = new LinkDecisionRepository,
        private IntelSearchQueryRepository $searchQuery = new IntelSearchQueryRepository,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Package->value;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     */
    public function execute(User $actor, array $input): AgentOperationResponse
    {
        $callId = (string) Str::uuid7();
        $this->gate->assertNoMutationOrRawSql($input);
        $this->gate->assertAllowedKeys($input, self::ALLOWED_KEYS, 'package');

        $procurementId = $input['procurement_id'] ?? null;
        if (! is_int($procurementId) || $procurementId <= 0) {
            throw new AgentInvalidRequestException('Parameter procurement_id must be a positive integer.', 'invalid_procurement_id');
        }

        $requestedScope = $input['scope'] ?? 'full';
        if (! is_string($requestedScope) || ! in_array($requestedScope, self::ALLOWED_SCOPES, true)) {
            throw new AgentInvalidRequestException('Invalid package scope.', 'invalid_scope');
        }

        $offset = $input['offset'] ?? 0;
        if (! is_int($offset) || $offset < 0) {
            throw new AgentInvalidRequestException('Parameter offset must be a non-negative integer.', 'invalid_offset');
        }

        $limit = $input['limit'] ?? self::MAX_DOCUMENTS_PER_PAGE;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_DOCUMENTS_PER_PAGE) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter limit must be between 1 and %d.', self::MAX_DOCUMENTS_PER_PAGE),
                'invalid_limit',
            );
        }

        $selectionId = $input['selection_id'] ?? null;
        if ($selectionId !== null && ! is_string($selectionId)) {
            throw new AgentInvalidRequestException('Parameter selection_id must be a string or null.', 'invalid_selection_id');
        }

        $warnings = [];
        if ($selectionId !== null && $selectionId !== '') {
            $resolved = $this->gate->resolveOwnedSelection($actor, $selectionId);
            if (! in_array($procurementId, $resolved['visible_procurement_ids'], true)) {
                throw new AuthorizationException('Procurement is not accessible within the specified selection.');
            }
            if ($resolved['permissions_changed']) {
                $warnings[] = 'permissions_changed_since_selection';
            }
        }

        $capabilities = $this->gate->capabilitiesFor($actor);
        $scope = $this->gate->scopeFor($actor, $input['tenant_id'] ?? null);

        // Проверяем видимость закупки и отсутствие 152-ФЗ takedown.
        $procurement = $this->gate->assertProcurementVisible($actor, $procurementId, $scope);
        $snapshot = $this->gate->readPackageSnapshot($actor, $procurementId, $scope);

        $redactedVersionIds = $this->gate->redactedVersionIdsForProcurements([$procurementId]);
        $removed = $this->gate->removedDocumentAndVersionIds($procurementId);

        // 1. Рабочие документы пакета (СТРОГО при DocumentPermission::View, без 152-ФЗ и removed_at).
        $visibleDocuments = [];
        if ($capabilities->canViewDocuments) {
            foreach ($snapshot->documents as $doc) {
                if (isset($removed['document_ids'][$doc->documentId])) {
                    continue;
                }
                if ($doc->versionId !== null && (isset($redactedVersionIds[$doc->versionId]) || isset($removed['version_ids'][$doc->versionId]))) {
                    continue;
                }
                $visibleDocuments[] = $this->serializeDocument($doc, $capabilities->canViewAnalyses, $capabilities->canViewEstimates);
            }
        }

        $totalVisibleDocs = count($visibleDocuments);
        $pagedDocuments = in_array($requestedScope, ['full', 'documents'], true)
            ? array_slice($visibleDocuments, $offset, $limit)
            : [];

        // 2. Видимые сметы (СТРОГО при EstimatePermission::View; заголовки скрыты при !DocumentPermission::View).
        $estimates = ($capabilities->canViewEstimates && in_array($requestedScope, ['full', 'estimates', 'summary'], true))
            ? $this->gate->visibilityRepository()->loadVisibleEstimatesForProcurement(
                actor: $actor,
                procurementId: $procurementId,
                includeDocumentTitle: $capabilities->canViewDocuments,
                redactedVersionIds: $redactedVersionIds,
                scope: $scope,
            )
            : [];

        // 3. Сводка сверки (`intel_package_reviews`), конфликты и фразы обзора.
        $requirements = [];
        $conflicts = [];
        $reviewSentences = [];
        $reviewId = null;

        if (in_array($requestedScope, ['full', 'requirements', 'summary'], true) && ($capabilities->canViewAnalyses || $capabilities->canViewEstimates)) {
            try {
                $activeReview = $this->reviews->findActiveBySubject(
                    subjectKind: SubjectKindCode::Procurement,
                    subjectId: $procurementId,
                    includeDemandLines: false,
                );

                if ($activeReview !== null) {
                    $reviewId = $activeReview->id;
                    $reconciledRaw = $activeReview->summaryJson['reconciled_items'] ?? [];
                    if (is_array($reconciledRaw)) {
                        foreach ($reconciledRaw as $raw) {
                            if (! is_array($raw)) {
                                continue;
                            }
                            if ($this->referencesBlockedVersion($raw, $redactedVersionIds, $removed['version_ids'])) {
                                continue;
                            }

                            $linkKey = is_string($raw['link_key'] ?? null) ? trim($raw['link_key']) : '';
                            $origin = str_starts_with($linkKey, 'est:') ? 'estimate' : 'analysis';

                            if ($origin === 'analysis' && ! $capabilities->canViewAnalyses) {
                                continue;
                            }
                            if ($origin === 'estimate' && ! $capabilities->canViewEstimates) {
                                continue;
                            }

                            $requirements[] = [
                                'link_key' => $linkKey,
                                'origin' => $origin,
                                'name' => is_string($raw['name'] ?? null) ? $raw['name'] : '',
                                'object_ref' => is_string($raw['object_ref'] ?? null) ? $raw['object_ref'] : null,
                                'effective_actor' => is_string($raw['effective_actor'] ?? null) ? $raw['effective_actor'] : null,
                                'resolved_quantity' => $raw['resolved_quantity'] ?? ($raw['quantity'] ?? null),
                                'resolved_unit' => is_string($raw['resolved_unit'] ?? null) ? $raw['resolved_unit'] : null,
                                'status' => is_string($raw['status'] ?? null) ? $raw['status'] : 'linked',
                                'evidence_refs' => $capabilities->canViewDocuments && is_array($raw['evidence_refs'] ?? null)
                                    ? array_values(array_filter($raw['evidence_refs'], 'is_string'))
                                    : [],
                            ];
                        }
                    }

                    if ($capabilities->canViewAnalyses) {
                        foreach ($this->linkDecisions->findForReview($activeReview->id) as $decision) {
                            $effectiveStatus = ($decision->hasOperatorOverride() && ! $decision->overrideIsStale && $decision->operatorOverrideStatus !== null)
                                ? $decision->operatorOverrideStatus
                                : $decision->status;
                            if ($effectiveStatus->value !== 'conflict') {
                                continue;
                            }
                            if ($this->evidenceRefBlocked($decision->leftEvidenceRef, $redactedVersionIds, $removed['version_ids'])) {
                                continue;
                            }
                            if ($decision->rightEvidenceRef !== null && $this->evidenceRefBlocked($decision->rightEvidenceRef, $redactedVersionIds, $removed['version_ids'])) {
                                continue;
                            }

                            $conflicts[] = [
                                'link_key' => $decision->linkKey,
                                'conflict_kind' => $decision->conflictKind,
                                'status' => $effectiveStatus->value,
                                'question_text' => $decision->questionText,
                                'left_evidence_ref' => $decision->leftEvidenceRef,
                                'right_evidence_ref' => $decision->rightEvidenceRef,
                            ];
                        }
                    }
                }

                if ($capabilities->canViewAnalyses) {
                    $rawSentences = $this->searchQuery->findReviewSentencesForProcurements([$procurementId]);
                    foreach ($rawSentences as $sentence) {
                        if ($sentence['level_id'] === 1 && (isset($redactedVersionIds[$sentence['subject_id']]) || isset($removed['version_ids'][$sentence['subject_id']]))) {
                            continue;
                        }
                        $reviewSentences[] = [
                            'id' => $sentence['id'],
                            'evidence_id' => 'review_sentence:'.$sentence['id'],
                            'level_id' => $sentence['level_id'],
                            'mode_id' => $sentence['mode_id'],
                            'text' => $sentence['text'],
                            'fact_refs' => $sentence['fact_refs'],
                            'issue_refs' => $sentence['issue_refs'],
                        ];
                    }
                }
            } catch (QueryException|PDOException) {
                $warnings[] = 'intel_review_unavailable';
            }
        }

        // Агрегированная статистика исключений без раскрытия ID/заголовков снятых связей или 152-ФЗ документов.
        $exclusionCountsByReason = [];
        if ($capabilities->canViewDocuments) {
            foreach ($snapshot->exclusions as $excl) {
                $reasonKey = $excl->reason->value;
                $exclusionCountsByReason[$reasonKey] = ($exclusionCountsByReason[$reasonKey] ?? 0) + 1;
            }
        }

        $isPartial = $snapshot->isStale()
            || ! $capabilities->canViewDocuments
            || ! $capabilities->canViewAnalyses
            || ! $capabilities->canViewEstimates
            || $warnings !== [];

        if ($snapshot->isStale()) {
            $warnings[] = $snapshot->staleReason ?? 'composition_stale';
        }

        $nextOffset = $offset + count($pagedDocuments);
        $cursor = $nextOffset < $totalVisibleDocs ? (string) $nextOffset : null;

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: $isPartial ? AgentOperationStatus::Partial : AgentOperationStatus::Ok,
            snapshotId: $snapshot->id,
            selectionId: $selectionId,
            asOf: $snapshot->asOf->toIso8601String(),
            filters: [
                'procurement_id' => $procurementId,
                'scope' => $requestedScope,
                'offset' => $offset,
                'limit' => $limit,
            ],
            coverage: [
                'coverage_state' => $snapshot->coverage->value,
                'total_docs' => $totalVisibleDocs,
                'analyzed' => $capabilities->canViewDocuments ? $snapshot->counts->analyzed : 0,
                'classified_skip' => $capabilities->canViewDocuments ? $snapshot->counts->classifiedSkip : 0,
                'pending' => $capabilities->canViewDocuments ? $snapshot->counts->pending : 0,
                'tool_failure' => $capabilities->canViewDocuments ? $snapshot->counts->toolFailure : 0,
                'source_unavailable' => $capabilities->canViewDocuments ? $snapshot->counts->sourceUnavailable : 0,
                'exclusions_by_reason' => $exclusionCountsByReason,
            ],
            data: [
                'procurement' => [
                    'id' => $procurementId,
                    'title' => is_string($procurement->getAttribute('title')) ? $procurement->getAttribute('title') : '',
                    'revision_ref' => $snapshot->revisionRef,
                    'head_generation' => $snapshot->generation,
                ],
                'composition_key' => $snapshot->compositionKey,
                'review_id' => $reviewId,
                'documents' => $pagedDocuments,
                'total_documents' => $totalVisibleDocs,
                'estimates' => $estimates,
                'requirements' => $requirements,
                'conflicts' => $conflicts,
                'review_sentences' => $reviewSentences,
                'capabilities' => $capabilities->toArray(),
            ],
            warnings: array_values(array_unique($warnings)),
            cursor: $cursor,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDocument(
        PackageDocument $doc,
        bool $canViewAnalyses,
        bool $canViewEstimates,
    ): array {
        return [
            'document_id' => $doc->documentId,
            'title' => $doc->title,
            'extension' => $doc->extension,
            'document_status' => $doc->documentStatus->value,
            'version_id' => $doc->versionId,
            'parent_document_id' => $doc->parentDocumentId,
            'parent_title' => $doc->parentTitle,
            'archive_entry_path' => $doc->archiveEntryPath,
            'status' => $doc->status->value,
            'reason' => $doc->reason,
            'has_version' => $doc->hasVersion,
            'has_original_blob' => $doc->hasOriginalBlob,
            'has_text_representation' => $doc->hasTextRepresentation,
            'screening_id' => $canViewAnalyses ? $doc->screeningId : null,
            'screening_document_type' => $canViewAnalyses ? $doc->screeningDocumentType?->value : null,
            'screening_summary' => $canViewAnalyses ? $doc->screeningSummary : null,
            'accepted_id' => $canViewAnalyses ? $doc->acceptedId : null,
            'primary_estimate_ids' => $canViewEstimates ? $doc->primaryEstimateIds : [],
            'primary_estimate_count' => $canViewEstimates ? $doc->primaryEstimateCount : 0,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @param  array<int, true>  $redactedVersionIds
     * @param  array<int, true>  $removedVersionIds
     */
    private function referencesBlockedVersion(array $item, array $redactedVersionIds, array $removedVersionIds): bool
    {
        $docVerIds = $item['document_version_ids'] ?? [];
        if (is_array($docVerIds)) {
            foreach ($docVerIds as $vid) {
                if (is_int($vid) && (isset($redactedVersionIds[$vid]) || isset($removedVersionIds[$vid]))) {
                    return true;
                }
            }
        }

        $singleVer = $item['document_version_id'] ?? null;
        if (is_int($singleVer) && (isset($redactedVersionIds[$singleVer]) || isset($removedVersionIds[$singleVer]))) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $ref
     * @param  array<int, true>  $redactedVersionIds
     * @param  array<int, true>  $removedVersionIds
     */
    private function evidenceRefBlocked(array $ref, array $redactedVersionIds, array $removedVersionIds): bool
    {
        $verId = $ref['document_version_id'] ?? ($ref['version_id'] ?? null);

        return is_int($verId) && (isset($redactedVersionIds[$verId]) || isset($removedVersionIds[$verId]));
    }
}
