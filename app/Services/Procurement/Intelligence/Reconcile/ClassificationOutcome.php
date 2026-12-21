<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionInput;

/**
 * Итоговый результат работы `ConflictClassifier` по пакету закупки (05.3).
 */
final readonly class ClassificationOutcome
{
    /**
     * @param  list<LinkDecisionInput>  $decisions
     * @param  list<array<string, mixed>>  $reconciledItems
     * @param  list<array<string, mixed>>  $offerExamples
     * @param  list<array<string, mixed>>  $scheduleNotes
     * @param  array<string, array{dimension: string, base_si_unit: string, total_si: numeric-string, item_keys: list<string>}>  $confirmedSupplyTotals
     * @param  list<string>  $questions
     */
    public function __construct(
        public array $decisions,
        public array $reconciledItems,
        public array $offerExamples,
        public array $scheduleNotes,
        public array $confirmedSupplyTotals,
        public array $questions,
        public int $conflictsCount,
        public int $linkedCount,
        public int $unresolvedCount,
        public int $excludedDuplicatesCount,
        public int $staleOverridesCount,
    ) {}
}
