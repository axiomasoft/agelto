<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use App\Attributes\Ai\Description;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Llm\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

final class AnchoredEstimateRow extends Data
{
    public function __construct(
        #[Description('1-based порядковый номер сметы.')]
        #[SchemaConstraints(['minimum' => 1])]
        public int $estimate_ordinal,
        #[Description('строковый якорь строки на странице.')]
        #[SchemaConstraints(['minLength' => 1, 'maxLength' => 256])]
        public string $source_anchor,
        #[Description('0-based индекс страницы документа.')]
        #[SchemaConstraints(['minimum' => 0])]
        public int $page_index,
        #[Description('содержимое строки сметы.')]
        public EstimateRow $row,
    ) {}

    public function isLineItem(): bool
    {
        return $this->row->row_type === RowType::Item;
    }
}
