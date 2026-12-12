<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use App\Dto\Procurement\Analyzers\Estimate\EstimatePassport;
use ControLlm\Application\Schema\SchemaConstraints;
use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

/** Canonical v2 paged extraction output carrying optional estimate_number and passport metadata. */
final class PageExtractionOutputV2 extends Data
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
        #[Description('номер/идентификатор сметы из шапки документа, если указан.')]
        public ?string $estimate_number = null,
        #[Description('паспорт и реквизиты сметы (тип, форма, налоговый режим, основание и т.п.), если обнаружены.')]
        public ?EstimatePassport $passport = null,
    ) {}
}
