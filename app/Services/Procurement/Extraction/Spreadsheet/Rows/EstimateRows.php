<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;

final readonly class EstimateRows
{
    private SheetTotals $totals;

    private ItemResources $resources;

    private PricedItem $item;

    public function __construct(
        RowClassifier $classifier,
        private RimCosts $rim = new RimCosts,
        private SpecialFormItems $forms = new SpecialFormItems,
    ) {
        $this->totals = new SheetTotals($classifier);
        $this->resources = new ItemResources($classifier);
        $this->item = new PricedItem($classifier);
    }

    public function consume(EstimateRow $row, SheetState $state): void
    {
        // Grand-Smeta anomaly: ignore empty/zero-only spacer rows without any text/name/code/pos
        if ($row->rawPosNo === '' && $row->rawCode === '' && $row->displayName === '' && CellValue::isZeroOrBlankRow($row->cells)) {
            return;
        }

        // Порядок значим. РИМ закрывает позицию до итогов листа, КС-3 распознаётся до ресурсов.
        if ($this->rim->consume($row, $state)
            || $this->totals->consume($row, $state)
            || $this->totals->section($row, $state)
            || $this->resources->costElement($row, $state)
            || $this->forms->certificate($row, $state)
            || $this->resources->resource($row, $state)
            || $this->resources->continuation($row, $state)
            || $this->forms->quantities($row, $state)
            || $this->item->consume($row, $state)) {
            return;
        }

        if (! $row->inTotalsBlock) {
            $state->unparsedRowIndexes[] = $row->excelRow;
        }
    }
}
