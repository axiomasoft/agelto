<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;

/**
 * Собранная детерминированная ведомость потребности по опубликованным сметам закупки (05.1, S05).
 */
final readonly class DemandLedger
{
    /**
     * @param  list<DemandEstimateRecord>  $sources
     * @param  list<EstimateDuplicateCluster>  $clusters
     * @param  list<DemandLine>  $lines
     * @param  array<string, numeric-string>  $lsrMoneyTotalsByCurrency
     * @param  array<string, numeric-string>  $summaryLevelTotalsByCurrency
     * @param  array<string, numeric-string>  $objectLevelTotalsByCurrency
     * @param  array<string, DemandQuantityTotal>  $supplyQuantityTotalsByDimension
     */
    public function __construct(
        public int $procurementId,
        public array $sources,
        public array $clusters,
        public array $lines,
        public array $lsrMoneyTotalsByCurrency,
        public array $summaryLevelTotalsByCurrency,
        public array $objectLevelTotalsByCurrency,
        public array $supplyQuantityTotalsByDimension,
    ) {}

    /**
     * @return list<DemandLine>
     */
    public function linesInBucket(DemandSheetBucket $bucket): array
    {
        return array_values(array_filter(
            $this->lines,
            static fn (DemandLine $line): bool => $line->bucket === $bucket,
        ));
    }

    /**
     * @return list<EstimateDuplicateCluster>
     */
    public function disputedClusters(): array
    {
        return array_values(array_filter(
            $this->clusters,
            static fn (EstimateDuplicateCluster $cluster): bool => $cluster->status === DuplicateClusterStatus::Disputed,
        ));
    }

    public function clusterForEstimate(int $estimateId): ?EstimateDuplicateCluster
    {
        foreach ($this->clusters as $cluster) {
            if (in_array($estimateId, $cluster->memberEstimateIds, true)) {
                return $cluster;
            }
        }

        return null;
    }

    /**
     * @return list<DemandEstimateRecord>
     */
    public function sourcesOfLevel(EstimateLevel $level): array
    {
        return array_values(array_filter(
            $this->sources,
            static fn (DemandEstimateRecord $record): bool => $record->estimateLevel === $level,
        ));
    }
}
