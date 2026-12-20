<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;

/**
 * Детерминированный кластер дублей форматов одной сметы одного уровня (05.1, S05).
 */
final readonly class EstimateDuplicateCluster
{
    /**
     * @param  non-empty-list<int>  $memberEstimateIds
     * @param  list<int>  $duplicateEstimateIds
     * @param  array<int, DuplicateClusterStatus>  $memberStatuses
     */
    public function __construct(
        public string $clusterKey,
        public EstimateLevel $estimateLevel,
        public DuplicateClusterStatus $status,
        public ?int $canonicalEstimateId,
        public ?EstimateSourceFormat $canonicalFormat,
        public array $memberEstimateIds,
        public array $duplicateEstimateIds,
        public array $memberStatuses,
        public ?string $disputeReason,
        public ?string $normalizedEstimateNumber,
        public string $currency,
    ) {}

    public function statusFor(int $estimateId): DuplicateClusterStatus
    {
        return $this->memberStatuses[$estimateId] ?? $this->status;
    }

    /**
     * @return array{
     *     cluster_key: string,
     *     estimate_level: string,
     *     status: string,
     *     canonical_estimate_id: ?int,
     *     canonical_format: ?string,
     *     member_estimate_ids: list<int>,
     *     duplicate_estimate_ids: list<int>,
     *     member_statuses: array<int, string>,
     *     dispute_reason: ?string,
     *     normalized_estimate_number: ?string,
     *     currency: string,
     * }
     */
    public function toArray(): array
    {
        $statuses = [];
        foreach ($this->memberStatuses as $estimateId => $memberStatus) {
            $statuses[$estimateId] = $memberStatus->value;
        }

        return [
            'cluster_key' => $this->clusterKey,
            'estimate_level' => $this->estimateLevel->value,
            'status' => $this->status->value,
            'canonical_estimate_id' => $this->canonicalEstimateId,
            'canonical_format' => $this->canonicalFormat?->value,
            'member_estimate_ids' => $this->memberEstimateIds,
            'duplicate_estimate_ids' => $this->duplicateEstimateIds,
            'member_statuses' => $statuses,
            'dispute_reason' => $this->disputeReason,
            'normalized_estimate_number' => $this->normalizedEstimateNumber,
            'currency' => $this->currency,
        ];
    }
}
