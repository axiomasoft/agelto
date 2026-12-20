<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Demand;

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\EstimateDuplicateCluster;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Services\Procurement\Document\Dedup\EstimateComparisonGroup;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;

/**
 * Детерминированный построитель кластеров дублей форматов смет (05.1, S05).
 *
 * Правила:
 * - Приоритет выбора канона: `gge/xml (1) > gsfx (2) > arps (3) > xlsx (4) > pdf_text (5) > pdf_ocr (6) > docx (7) > unknown (99)`.
 * - Осиротевший `duplicate_of_estimate_id` (self-ref, удалённый/скрытый/non-primary канон, цепочка
 *   или несовпадение уровня сметы) переводится в статус `DuplicateClusterStatus::Disputed` («Нужно уточнить»)
 *   и НИКОГДА не включается молча в канонический итог.
 * - Разные уровни смет (`Summary` ССР, `Object` ОС, `Local` ЛСР, `Vor`, `DefectList`, `OfferExample`)
 *   никогда не объединяются в один кластер.
 */
final readonly class EstimateDuplicateClusterBuilder
{
    /**
     * @param  list<DemandEstimateRecord>  $estimates
     * @return list<EstimateDuplicateCluster>
     */
    public function build(array $estimates): array
    {
        if ($estimates === []) {
            return [];
        }

        /** @var array<int, DemandEstimateRecord> $byId */
        $byId = [];
        foreach ($estimates as $estimate) {
            $byId[$estimate->id] = $estimate;
        }
        ksort($byId, SORT_NUMERIC);

        /** @var array<int, string> $disputedReasons */
        $disputedReasons = [];
        /** @var array<int, list<int>> $explicitChildrenByAnchor */
        $explicitChildrenByAnchor = [];

        foreach ($byId as $id => $estimate) {
            $targetId = $estimate->duplicateOfEstimateId;
            if ($targetId === null) {
                continue;
            }

            if ($targetId === $id) {
                $disputedReasons[$id] = 'orphaned_duplicate_self_reference';

                continue;
            }

            if (! isset($byId[$targetId])) {
                $disputedReasons[$id] = 'orphaned_duplicate_target_missing';

                continue;
            }

            $target = $byId[$targetId];
            if ($target->duplicateOfEstimateId !== null) {
                $disputedReasons[$id] = 'orphaned_duplicate_chained_target';

                continue;
            }

            if ($target->estimateLevel !== $estimate->estimateLevel) {
                $disputedReasons[$id] = 'orphaned_duplicate_level_mismatch';

                continue;
            }

            $explicitChildrenByAnchor[$targetId][] = $id;
        }

        /** @var array<int, true> $assigned */
        $assigned = [];
        /** @var list<EstimateDuplicateCluster> $clusters */
        $clusters = [];

        // 1. Осиротевшие duplicate_of_estimate_id -> строго Disputed («Нужно уточнить»).
        foreach ($disputedReasons as $estimateId => $reason) {
            $estimate = $byId[$estimateId];
            $assigned[$estimateId] = true;
            $normalizedNumber = ProcurementSiblingDeduplicator::normalizeEstimateNumber($estimate->estimateNumber);

            $clusters[] = new EstimateDuplicateCluster(
                clusterKey: $estimate->estimateLevel->value.':disputed:'.$estimateId,
                estimateLevel: $estimate->estimateLevel,
                status: DuplicateClusterStatus::Disputed,
                canonicalEstimateId: null,
                canonicalFormat: null,
                memberEstimateIds: [$estimateId],
                duplicateEstimateIds: [],
                memberStatuses: [$estimateId => DuplicateClusterStatus::Disputed],
                disputeReason: $reason,
                normalizedEstimateNumber: $normalizedNumber !== '' ? $normalizedNumber : null,
                currency: $estimate->currency,
            );
        }

        // 2. Собираем валидные явные группы (по duplicate_of_estimate_id) и свободные сметы,
        //    затем объединяем кросс-форматные дубли одного номера ЛСР независимо от того,
        //    часть ли из них уже связана через duplicate_of_estimate_id.
        /** @var list<non-empty-list<DemandEstimateRecord>> $units */
        $units = [];

        foreach ($explicitChildrenByAnchor as $anchorId => $childIds) {
            /** @var non-empty-list<DemandEstimateRecord> $memberRecords */
            $memberRecords = [$byId[$anchorId]];
            $assigned[$anchorId] = true;
            foreach ($childIds as $childId) {
                $memberRecords[] = $byId[$childId];
                $assigned[$childId] = true;
            }
            $units[] = $memberRecords;
        }

        foreach ($byId as $id => $estimate) {
            if (! isset($assigned[$id])) {
                $units[] = [$estimate];
            }
        }

        /** @var array<string, non-empty-list<non-empty-list<DemandEstimateRecord>>> $implicitGroups */
        $implicitGroups = [];
        /** @var list<non-empty-list<DemandEstimateRecord>> $passthroughUnits */
        $passthroughUnits = [];

        foreach ($units as $unit) {
            $representative = $this->selectCanonicalMember($unit);
            $normalizedNumber = ProcurementSiblingDeduplicator::normalizeEstimateNumber($representative->estimateNumber);

            if ($representative->estimateLevel === EstimateLevel::Local && $normalizedNumber !== '') {
                $groupKey = $representative->estimateLevel->value.'|'.$representative->currency.'|'.$normalizedNumber;
                if (! isset($implicitGroups[$groupKey])) {
                    $implicitGroups[$groupKey] = [$unit];
                } else {
                    $implicitGroups[$groupKey][] = $unit;
                }
            } else {
                $passthroughUnits[] = $unit;
            }
        }

        foreach ($implicitGroups as $groupUnits) {
            if (count($groupUnits) === 1) {
                $passthroughUnits[] = $groupUnits[0];

                continue;
            }

            $representatives = array_map(
                fn (array $unit): DemandEstimateRecord => $this->selectCanonicalMember($unit),
                $groupUnits,
            );

            if (! $this->hasMultipleDocuments($representatives)) {
                foreach ($groupUnits as $unit) {
                    $passthroughUnits[] = $unit;
                }

                continue;
            }

            /** @var non-empty-list<DemandEstimateRecord> $mergedMembers */
            $mergedMembers = $groupUnits[0];
            for ($i = 1, $count = count($groupUnits); $i < $count; $i++) {
                foreach ($groupUnits[$i] as $member) {
                    $mergedMembers[] = $member;
                }
            }

            if ($this->isProvenCrossFormatDuplicateGroup($representatives)) {
                $clusters[] = $this->buildCanonicalCluster($mergedMembers);
            } else {
                $clusters[] = $this->buildDisputedGroup($mergedMembers, 'conflicting_duplicate_number_mismatch');
            }
        }

        foreach ($passthroughUnits as $unit) {
            $clusters[] = $this->buildCanonicalCluster($unit);
        }

        usort(
            $clusters,
            static fn (EstimateDuplicateCluster $left, EstimateDuplicateCluster $right): int => (min($left->memberEstimateIds) <=> min($right->memberEstimateIds))
                ?: ($left->clusterKey <=> $right->clusterKey),
        );

        return $clusters;
    }

    /**
     * @param  non-empty-list<DemandEstimateRecord>  $members
     */
    private function selectCanonicalMember(array $members): DemandEstimateRecord
    {
        $sorted = $this->sortMembersByPriority($members);

        return $sorted[0];
    }

    /**
     * @param  non-empty-list<DemandEstimateRecord>  $members
     * @return non-empty-list<DemandEstimateRecord>
     */
    private function sortMembersByPriority(array $members): array
    {
        usort($members, static function (DemandEstimateRecord $left, DemandEstimateRecord $right): int {
            return ($left->sourceFormat->priority() <=> $right->sourceFormat->priority())
                ?: (($left->duplicateOfEstimateId === null ? 0 : 1) <=> ($right->duplicateOfEstimateId === null ? 0 : 1))
                ?: ($right->effectiveItemCount() <=> $left->effectiveItemCount())
                ?: ($left->id <=> $right->id);
        });

        return $members;
    }

    /**
     * @param  non-empty-list<DemandEstimateRecord>  $members
     */
    private function buildCanonicalCluster(array $members): EstimateDuplicateCluster
    {
        $sorted = $this->sortMembersByPriority($members);

        $canonical = $sorted[0];
        /** @var non-empty-list<int> $memberIds */
        $memberIds = [$canonical->id];
        $duplicateIds = [];
        $memberStatuses = [$canonical->id => DuplicateClusterStatus::Canonical];

        for ($index = 1, $count = count($sorted); $index < $count; $index++) {
            $member = $sorted[$index];
            $memberIds[] = $member->id;
            $duplicateIds[] = $member->id;
            $memberStatuses[$member->id] = DuplicateClusterStatus::Duplicate;
        }

        $normalizedNumber = ProcurementSiblingDeduplicator::normalizeEstimateNumber($canonical->estimateNumber);

        return new EstimateDuplicateCluster(
            clusterKey: $canonical->estimateLevel->value.':canonical:'.$canonical->id,
            estimateLevel: $canonical->estimateLevel,
            status: DuplicateClusterStatus::Canonical,
            canonicalEstimateId: $canonical->id,
            canonicalFormat: $canonical->sourceFormat,
            memberEstimateIds: $memberIds,
            duplicateEstimateIds: $duplicateIds,
            memberStatuses: $memberStatuses,
            disputeReason: null,
            normalizedEstimateNumber: $normalizedNumber !== '' ? $normalizedNumber : null,
            currency: $canonical->currency,
        );
    }

    /**
     * @param  non-empty-list<DemandEstimateRecord>  $members
     */
    private function buildDisputedGroup(array $members, string $reason): EstimateDuplicateCluster
    {
        usort($members, static fn (DemandEstimateRecord $left, DemandEstimateRecord $right): int => ($left->sourceFormat->priority() <=> $right->sourceFormat->priority())
            ?: ($left->id <=> $right->id));

        $first = $members[0];
        /** @var non-empty-list<int> $memberIds */
        $memberIds = [$first->id];
        $memberStatuses = [$first->id => DuplicateClusterStatus::Disputed];

        for ($index = 1, $count = count($members); $index < $count; $index++) {
            $member = $members[$index];
            $memberIds[] = $member->id;
            $memberStatuses[$member->id] = DuplicateClusterStatus::Disputed;
        }

        $normalizedNumber = ProcurementSiblingDeduplicator::normalizeEstimateNumber($first->estimateNumber);
        $anchorId = min($memberIds);

        return new EstimateDuplicateCluster(
            clusterKey: $first->estimateLevel->value.':disputed:'.$anchorId,
            estimateLevel: $first->estimateLevel,
            status: DuplicateClusterStatus::Disputed,
            canonicalEstimateId: null,
            canonicalFormat: null,
            memberEstimateIds: $memberIds,
            duplicateEstimateIds: [],
            memberStatuses: $memberStatuses,
            disputeReason: $reason,
            normalizedEstimateNumber: $normalizedNumber !== '' ? $normalizedNumber : null,
            currency: $first->currency,
        );
    }

    /**
     * @param  list<DemandEstimateRecord>  $group
     */
    private function hasMultipleDocuments(array $group): bool
    {
        $docIds = [];
        foreach ($group as $record) {
            $docIds[$record->documentId ?? -$record->id] = true;
        }

        return count($docIds) > 1;
    }

    /**
     * @param  non-empty-list<DemandEstimateRecord>  $group
     */
    private function isProvenCrossFormatDuplicateGroup(array $group): bool
    {
        $candidates = [];
        foreach ($group as $record) {
            if ($record->totalAmount === null) {
                return false;
            }

            $candidates[] = [
                'id' => $record->id,
                'document_id' => $record->documentId ?? -$record->id,
                'total_amount' => $record->totalAmount,
                'rows' => $record->effectiveItemCount(),
                'priority' => $record->sourceFormat->priority(),
            ];
        }

        $first = $candidates[0];
        for ($i = 1, $count = count($candidates); $i < $count; $i++) {
            $other = $candidates[$i];
            if (! EstimateComparisonGroup::amountsMatch($first, $other)) {
                return false;
            }
            if (! EstimateComparisonGroup::rowsMatch($first, $other)) {
                return false;
            }
        }

        return true;
    }
}
