<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

/** Page coverage is independent of the number of estimate rows on each original page. */
final class PageExtractionOutput extends Data
{
    /**
     * @param  AnchoredEstimateRow[]  $rows
     * @param  FlatTotalNode[]  $totals
     * @param  int[]  $covered_pages
     */
    public function __construct(
        #[Description('извлечённые строки сметы с якорями страниц.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $rows,
        #[Description('плоское дерево итогов концевика.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $totals,
        #[Description('0-based индексы полностью обработанных страниц окна.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $covered_pages,
    ) {}
}
