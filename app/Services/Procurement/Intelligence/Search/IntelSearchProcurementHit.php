<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Search;

use App\Repositories\Procurement\Intelligence\Search\IntelSearchHitRow;

/**
 * Сгруппированный по закупке результат поиска из витрины `intel_searchable_facts`.
 */
final readonly class IntelSearchProcurementHit
{
    /**
     * @param  list<IntelSearchHitRow>  $facts
     * @param  list<array{
     *     id: string,
     *     epoch_month: string,
     *     procurement_id: int,
     *     subject_id: int,
     *     level_id: int,
     *     mode_id: int,
     *     sentence_ordinal: int,
     *     text: string,
     *     fact_refs: list<string>,
     *     issue_refs: list<string>
     * }>  $reviewSentences
     */
    public function __construct(
        public int $procurementId,
        public string $title,
        public float $topScore,
        public array $facts,
        public array $reviewSentences = [],
    ) {}
}
