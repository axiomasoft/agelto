<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Models\User;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationName;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use App\Services\Procurement\Intelligence\Diff\PackageDiffService;
use App\Services\Procurement\Intelligence\Diff\PackageDocumentChange;
use App\Services\Procurement\Intelligence\Diff\PackageEstimateChange;
use App\Services\Procurement\Intelligence\Diff\PackageHistoryStatus;
use App\Services\Procurement\Intelligence\Diff\PackageItemChange;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only операция `compare`: сравнение редакций или зафиксированных срезов пакета закупки
 * поверх `PackageDiffService` с единой авторизацией AzGuard, 152-ФЗ takedown и фильтрацией `removed_at`
 * (06.1a, S05, S06, D01, I9).
 */
final readonly class CompareOperation implements AgentOperationInterface
{
    public const int MAX_CHANGES_PER_PAGE = 30;

    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'procurement_id',
        'selection_id',
        'before_revision',
        'after_revision',
        'before_as_of',
        'after_as_of',
        'scope',
        'fields',
        'offset',
        'limit',
        'tenant_id',
    ];

    /** @var list<string> */
    private const array ALLOWED_SCOPES = [
        'full',
        'card',
        'documents',
        'estimates',
        'items',
    ];

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private PackageDiffService $diffService = new PackageDiffService,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Compare->value;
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
        $this->gate->assertAllowedKeys($input, self::ALLOWED_KEYS, 'compare');

        $procurementId = $input['procurement_id'] ?? null;
        if (! is_int($procurementId) || $procurementId <= 0) {
            throw new AgentInvalidRequestException('Parameter procurement_id must be a positive integer.', 'invalid_procurement_id');
        }

        $requestedScope = $input['scope'] ?? 'full';
        if (! is_string($requestedScope) || ! in_array($requestedScope, self::ALLOWED_SCOPES, true)) {
            throw new AgentInvalidRequestException('Invalid compare scope.', 'invalid_scope');
        }

        $offset = $input['offset'] ?? 0;
        if (! is_int($offset) || $offset < 0) {
            throw new AgentInvalidRequestException('Parameter offset must be a non-negative integer.', 'invalid_offset');
        }

        $limit = $input['limit'] ?? self::MAX_CHANGES_PER_PAGE;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_CHANGES_PER_PAGE) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter limit must be between 1 and %d.', self::MAX_CHANGES_PER_PAGE),
                'invalid_limit',
            );
        }

        $fieldsFilter = $this->parseFieldsFilter($input['fields'] ?? []);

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
        $procurement = $this->gate->assertProcurementVisible($actor, $procurementId, $scope);

        $beforeRevisionNum = $this->optionalPositiveInt($input['before_revision'] ?? null, 'before_revision');
        $afterRevisionNum = $this->optionalPositiveInt($input['after_revision'] ?? null, 'after_revision');
        $beforeAsOfRaw = $input['before_as_of'] ?? null;
        $afterAsOfRaw = $input['after_as_of'] ?? null;

        if (($beforeAsOfRaw !== null || $afterAsOfRaw !== null) && ($beforeRevisionNum !== null || $afterRevisionNum !== null)) {
            throw new AgentInvalidRequestException('Specify either revision numbers or as_of timestamps, not both.', 'invalid_compare_bounds');
        }

        if ($beforeAsOfRaw !== null || $afterAsOfRaw !== null) {
            if (! is_string($beforeAsOfRaw) || ! is_string($afterAsOfRaw)) {
                throw new AgentInvalidRequestException('Both before_as_of and after_as_of must be ISO-8601 strings.', 'invalid_compare_bounds');
            }
            try {
                $beforeAsOf = CarbonImmutable::parse($beforeAsOfRaw, 'UTC')->utc()->toDateTimeImmutable();
                $afterAsOf = CarbonImmutable::parse($afterAsOfRaw, 'UTC')->utc()->toDateTimeImmutable();
            } catch (Throwable) {
                throw new AgentInvalidRequestException('Invalid ISO-8601 timestamp in compare bounds.', 'invalid_compare_bounds');
            }

            $diff = $this->diffService->diffTimestamps(
                procurementId: $procurementId,
                oldAsOf: $beforeAsOf,
                newAsOf: $afterAsOf,
                actor: $actor,
                scope: $scope,
            );
        } elseif ($beforeRevisionNum !== null && $afterRevisionNum !== null) {
            $oldRevision = $this->gate->visibilityRepository()->loadRevisionByNumber($procurementId, $beforeRevisionNum);
            $newRevision = $this->gate->visibilityRepository()->loadRevisionByNumber($procurementId, $afterRevisionNum);
            if ($oldRevision === null || $newRevision === null) {
                throw new AgentInvalidRequestException('Requested procurement revisions were not found.', 'revision_not_found');
            }

            $diff = $this->diffService->diffRevisions($procurement, $oldRevision, $newRevision, $actor, $scope);
        } else {
            $targetRevision = $afterRevisionNum !== null
                ? $this->gate->visibilityRepository()->loadRevisionByNumber($procurementId, $afterRevisionNum)
                : $this->gate->visibilityRepository()->loadLatestRevision($procurementId);

            if ($targetRevision === null) {
                throw new AgentInvalidRequestException('No procurement revision available for comparison.', 'revision_not_found');
            }

            $diff = $this->diffService->diffWithPreviousRevision($procurement, $targetRevision, $actor, $scope);
        }

        $redactedVersionIds = $this->gate->redactedVersionIdsForProcurements([$procurementId]);
        $removed = $this->gate->removedDocumentAndVersionIds($procurementId);

        // 1. Diff карточки закупки (доступен при ProcurementPermission::View).
        $cardChanges = [];
        if (in_array($requestedScope, ['full', 'card'], true)) {
            foreach ($diff->cardChanges as $change) {
                if ($fieldsFilter !== [] && ! in_array($change['key'], $fieldsFilter, true)) {
                    continue;
                }
                $cardChanges[] = $change;
            }
        }

        // 2. Diff документов (СТРОГО при DocumentPermission::View, без 152-ФЗ и removed_at).
        $documentChanges = [];
        if ($capabilities->canViewDocuments && in_array($requestedScope, ['full', 'documents'], true)) {
            foreach ($diff->documentChanges as $docChange) {
                if ($this->isDocumentChangeBlocked($docChange, $redactedVersionIds, $removed['document_ids'], $removed['version_ids'])) {
                    continue;
                }
                $documentChanges[] = [
                    'kind' => $docChange->kind->value,
                    'document_id' => $docChange->documentId,
                    'title' => $docChange->title,
                    'old_version_id' => $docChange->oldVersionId,
                    'new_version_id' => $docChange->newVersionId,
                    'old_content_hash' => $docChange->oldContentHash,
                    'new_content_hash' => $docChange->newContentHash,
                    'source_revision_ref' => $docChange->sourceRevisionRef,
                    'bytes_changed' => $docChange->bytesChanged,
                    'had_intermediate_round_trip' => $docChange->hadIntermediateRoundTrip,
                    'note' => $docChange->note,
                ];
            }
        }

        // 3. Diff смет (СТРОГО при EstimatePermission::View; без заголовков/document_id при !DocumentPermission::View, без removed_at).
        $estimateChanges = [];
        if ($capabilities->canViewEstimates && in_array($requestedScope, ['full', 'estimates'], true)) {
            foreach ($diff->estimateChanges as $estChange) {
                if ($this->isEstimateChangeBlocked($estChange, $removed['document_ids'])) {
                    continue;
                }
                $estimateChanges[] = [
                    'document_id' => $capabilities->canViewDocuments ? $estChange->documentId : null,
                    'document_title' => $capabilities->canViewDocuments ? $estChange->documentTitle : null,
                    'estimate_number' => $estChange->estimateNumber,
                    'currency' => $estChange->currency,
                    'old_amount' => $estChange->oldAmount,
                    'new_amount' => $estChange->newAmount,
                    'delta_amount' => $estChange->deltaAmount,
                    'old_estimate_id' => $estChange->oldEstimateId,
                    'new_estimate_id' => $estChange->newEstimateId,
                ];
            }
        }

        // 4. Diff позиций и операторских коррекций (строго по правам, без 152-ФЗ и removed_at).
        $itemChanges = [];
        $operatorCorrections = [];
        if (in_array($requestedScope, ['full', 'items'], true)) {
            foreach ($diff->itemChanges as $itemChange) {
                if (! $this->isItemChangeAllowed($itemChange, $capabilities->canViewAnalyses, $capabilities->canViewEstimates, $redactedVersionIds, $removed['version_ids'])) {
                    continue;
                }
                $itemChanges[] = $this->serializeItemChange($itemChange, $capabilities->canViewDocuments);
            }

            foreach ($diff->operatorCorrections as $correction) {
                if (! $this->isItemChangeAllowed($correction, $capabilities->canViewAnalyses, $capabilities->canViewEstimates, $redactedVersionIds, $removed['version_ids'])) {
                    continue;
                }
                $operatorCorrections[] = $this->serializeItemChange($correction, $capabilities->canViewDocuments);
            }
        }

        $totalItemChanges = count($itemChanges);
        $pagedItemChanges = array_slice($itemChanges, $offset, $limit);
        $nextOffset = $offset + count($pagedItemChanges);
        $cursor = $nextOffset < $totalItemChanges ? (string) $nextOffset : null;

        $status = match ($diff->historyStatus) {
            PackageHistoryStatus::Available => AgentOperationStatus::Ok,
            PackageHistoryStatus::IntelUnavailable => AgentOperationStatus::Unavailable,
            PackageHistoryStatus::TakedownBlocked => AgentOperationStatus::Denied,
            PackageHistoryStatus::UnavailableBeforeH3Min,
            PackageHistoryStatus::NoPreviousRevision,
            PackageHistoryStatus::RestrictedByPermissions => AgentOperationStatus::Partial,
        };

        if ($diff->historyStatus !== PackageHistoryStatus::Available) {
            $warnings[] = $diff->historyStatus->value;
        }

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: $status,
            snapshotId: (string) Str::uuid7(),
            selectionId: $selectionId,
            asOf: CarbonImmutable::instance($diff->newAsOf)->utc()->toIso8601String(),
            filters: [
                'procurement_id' => $procurementId,
                'before_revision' => $diff->oldRevisionNumber,
                'after_revision' => $diff->newRevisionNumber,
                'scope' => $requestedScope,
                'fields' => $fieldsFilter,
            ],
            coverage: [
                'history_status' => $diff->historyStatus->value,
                'old_history_available' => $diff->oldHistoryAvailable,
                'new_history_available' => $diff->newHistoryAvailable,
                'card_changes_count' => count($cardChanges),
                'document_changes_count' => count($documentChanges),
                'estimate_changes_count' => count($estimateChanges),
                'item_changes_count' => $totalItemChanges,
                'operator_corrections_count' => count($operatorCorrections),
            ],
            data: [
                'procurement_id' => $procurementId,
                'old_revision_number' => $diff->oldRevisionNumber,
                'new_revision_number' => $diff->newRevisionNumber,
                'old_as_of' => $diff->oldAsOf !== null ? CarbonImmutable::instance($diff->oldAsOf)->utc()->toIso8601String() : null,
                'new_as_of' => CarbonImmutable::instance($diff->newAsOf)->utc()->toIso8601String(),
                'history_status' => $diff->historyStatus->value,
                'history_notice' => $diff->historyNotice,
                'has_byte_changes' => $diff->hasByteChanges,
                'has_round_trip_revert' => $diff->hasRoundTripRevert,
                'has_new_version_without_revision' => $diff->hasNewVersionWithoutRevision,
                'card_changes' => $cardChanges,
                'document_changes' => $documentChanges,
                'estimate_changes' => $estimateChanges,
                'item_changes' => $pagedItemChanges,
                'operator_corrections' => $operatorCorrections,
                'capabilities' => $capabilities->toArray(),
            ],
            warnings: array_values(array_unique($warnings)),
            cursor: $cursor,
        );
    }

    /**
     * @param  array<int, true>  $redactedVersionIds
     * @param  array<int, true>  $removedDocumentIds
     * @param  array<int, true>  $removedVersionIds
     */
    private function isDocumentChangeBlocked(
        PackageDocumentChange $change,
        array $redactedVersionIds,
        array $removedDocumentIds,
        array $removedVersionIds,
    ): bool {
        if (isset($removedDocumentIds[$change->documentId])) {
            return true;
        }
        if ($change->oldVersionId !== null && (isset($redactedVersionIds[$change->oldVersionId]) || isset($removedVersionIds[$change->oldVersionId]))) {
            return true;
        }
        if ($change->newVersionId !== null && (isset($redactedVersionIds[$change->newVersionId]) || isset($removedVersionIds[$change->newVersionId]))) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<int, true>  $removedDocumentIds
     */
    private function isEstimateChangeBlocked(PackageEstimateChange $change, array $removedDocumentIds): bool
    {
        return $change->documentId > 0 && isset($removedDocumentIds[$change->documentId]);
    }

    /**
     * @param  array<int, true>  $redactedVersionIds
     * @param  array<int, true>  $removedVersionIds
     */
    private function isItemChangeAllowed(
        PackageItemChange $change,
        bool $canViewAnalyses,
        bool $canViewEstimates,
        array $redactedVersionIds,
        array $removedVersionIds,
    ): bool {
        if ($change->origin === 'analysis' && ! $canViewAnalyses) {
            return false;
        }
        if ($change->origin === 'estimate' && ! $canViewEstimates) {
            return false;
        }

        foreach ([$change->oldRef, $change->newRef] as $ref) {
            if (is_string($ref) && preg_match('/^version:(\d+)$/D', $ref, $matches) === 1) {
                $vid = (int) $matches[1];
                if (isset($redactedVersionIds[$vid]) || isset($removedVersionIds[$vid])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeItemChange(PackageItemChange $change, bool $canViewDocuments): array
    {
        return [
            'kind' => $change->kind->value,
            'item_key' => $change->itemKey,
            'name' => $change->name,
            'origin' => $change->origin,
            'old_ref' => $canViewDocuments ? $change->oldRef : null,
            'new_ref' => $canViewDocuments ? $change->newRef : null,
            'old_actor' => $change->oldActor,
            'new_actor' => $change->newActor,
            'old_unit' => $change->oldUnit,
            'new_unit' => $change->newUnit,
            'old_quantity' => $change->oldQuantity,
            'new_quantity' => $change->newQuantity,
            'quantity_delta' => $change->quantityDelta,
            'changed_fields' => $change->changedFields,
            'filter_impact' => $change->filterImpact,
            'review_reason' => $change->reviewReason,
            'is_customer_change' => $change->isCustomerChange,
        ];
    }

    /**
     * @return list<string>
     */
    private function parseFieldsFilter(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw)) {
            throw new AgentInvalidRequestException('Parameter fields must be a list of field names.', 'invalid_fields');
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new AgentInvalidRequestException('Every item in fields must be a non-empty string.', 'invalid_fields');
            }
            $out[] = trim($item);
        }

        return $out;
    }

    private function optionalPositiveInt(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_int($value) || $value <= 0) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a positive integer.", 'invalid_revision');
        }

        return $value;
    }
}
