<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Reuse;

use App\Repositories\Procurement\Process\Support\LedgerRow;

/** Заголовок и строки одной сметы в исходном порядке. */
final readonly class EstimateSourceRows
{
    /**
     * @param  list<LedgerRow>  $sections
     * @param  list<LedgerRow>  $workTypes
     * @param  list<LedgerRow>  $items
     * @param  list<LedgerRow>  $resources
     * @param  list<LedgerRow>  $totals
     */
    public function __construct(
        public LedgerRow $header,
        public array $sections,
        public array $workTypes,
        public array $items,
        public array $resources,
        public array $totals,
    ) {}
}
