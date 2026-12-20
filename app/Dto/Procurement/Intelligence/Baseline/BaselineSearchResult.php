<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Baseline;

/**
 * Результат контрольного baseline-поиска (01.3, S04).
 */
final readonly class BaselineSearchResult
{
    /**
     * @param  list<int>  $allProcurementIds
     * @param  list<int>  $topFiveProcurementIds
     * @param  list<BaselineSearchHit>  $hits
     */
    public function __construct(
        public BaselineSearchMode $mode,
        public int $total,
        public int $page,
        public int $perPage,
        public array $allProcurementIds,
        public array $topFiveProcurementIds,
        public array $hits,
        public float $elapsedMs,
        public bool $unsupportedFilter = false,
    ) {}
}
