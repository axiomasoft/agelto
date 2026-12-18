<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;

final readonly class SheetContext
{
    public function __construct(
        public string $sheetName,
        public int $sheetNumber,
        public ColumnMapperColumns $columns,
        public ?EstimateFormVariant $formVariant,
        public EstimateType $estimateType,
        public bool $rim,
        public bool $mdsCols6And7Swapped,
        public int $unitScaleRub,
    ) {}

    public function anchor(int $excelRow): string
    {
        return "sheet:{$this->sheetNumber}:row:{$excelRow}";
    }
}
