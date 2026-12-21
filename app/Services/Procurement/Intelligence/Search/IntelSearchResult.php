<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Search;

use App\Repositories\Procurement\Intelligence\Search\CompiledIntelSearchQuery;

/**
 * Итоговый ответ `IntelSearchService::search()`.
 */
final readonly class IntelSearchResult
{
    /**
     * @param  'bm25'|'fallback'  $engine
     * @param  list<IntelSearchProcurementHit>  $hits
     * @param  list<int>  $resolvedAliasTermIds
     * @param  array<string, list<int>>  $expandedFacets
     */
    public function __construct(
        public string $engine,
        public int $totalProcurements,
        public int $totalFacts,
        public array $hits,
        public array $resolvedAliasTermIds = [],
        public array $expandedFacets = [],
        public ?CompiledIntelSearchQuery $compiledQuery = null,
        public float $elapsedMs = 0.0,
        public bool $isPartial = false,
        public ?string $partialReason = null,
        public bool $completeTotalAvailable = true,
        public int $staleFactsExcluded = 0,
    ) {}

    /**
     * @return list<int>
     */
    public function procurementIds(): array
    {
        return array_map(
            static fn (IntelSearchProcurementHit $hit): int => $hit->procurementId,
            $this->hits,
        );
    }
}
