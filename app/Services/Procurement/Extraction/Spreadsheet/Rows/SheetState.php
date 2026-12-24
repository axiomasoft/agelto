<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

/**
 * Состояние одного листа. Индексы становятся общими только при сборке книги.
 *
 * @phpstan-type ParsedEstimateItem array{
 *     sheet: string,
 *     row: int,
 *     source_location: string,
 *     row_type: string,
 *     section_index: ?int,
 *     subsection_index: ?int,
 *     num: string,
 *     estimate_position_no?: ?string,
 *     code: string,
 *     name: string,
 *     unit: string,
 *     quantity: ?numeric-string,
 *     unit_price: ?string,
 *     unit_price_base: ?numeric-string,
 *     unit_price_curr: ?numeric-string,
 *     total_price_base: ?numeric-string,
 *     total_price_curr: ?numeric-string,
 *     amount: ?string,
 *     index_code: string,
 *     index_value: ?numeric-string,
 *     cost_coefficients: ?numeric-string,
 *     cost_coefficients_raw?: ?string,
 *     labor_hours: ?string,
 *     is_deductible: bool,
 *     vor_formula: ?string,
 *     quantity_formula_anchor?: string,
 *     notes?: list<array{source_location: string, text: string}>,
 *     vor_project_link: ?string,
 *     ks3_amounts: array{since_start: ?string, since_year_start: ?string, reporting_period: ?string}|null,
 *     mds_source_name?: string,
 *     mds_breakdown?: array{
 *         unit_labor: ?string,
 *         unit_machines: ?string,
 *         unit_machinist_salary: ?string,
 *         total_labor: ?string,
 *         total_machines: ?string,
 *         total_machinist_salary: ?string
 *     }|null,
 *     resources: list<array<string, mixed>>,
 *     cost_elements: list<array<string, mixed>>,
 *     total_anchor?: string, direct_costs_curr?: ?numeric-string, direct_costs_base?: ?numeric-string,
 *     fot_curr?: ?numeric-string, nr_amount?: ?numeric-string, sp_amount?: ?numeric-string,
 *     nr_rate_base?: ?numeric-string, nr_coeff?: ?numeric-string, nr_rate_applied?: ?numeric-string,
 *     sp_rate_base?: ?numeric-string, sp_coeff?: ?numeric-string, sp_rate_applied?: ?numeric-string
 * }
 */
final class SheetState
{
    public bool $rimSummary = false;

    /** @var array<int, numeric-string> Стоимость ресурсов после строки ПЗ по номеру строки работы. */
    public array $resourcesAfterDirectCosts = [];

    public ?int $currentSection = null;

    public ?int $currentSubsection = null;

    private ?int $currentItem = null;

    public ?int $currentChapterNumber = null;

    /** @var list<array<string, mixed>> */
    public array $sections = [];

    /** @var list<array<string, mixed>> */
    public array $subsections = [];

    /** @var list<ParsedEstimateItem> */
    public private(set) array $items = [];

    /** @var list<array<string, mixed>> */
    public array $totals = [];

    /** @var list<int> */
    public array $anomalousRanges = [];

    /** @var list<int> */
    public array $unparsedRowIndexes = [];

    /** @var list<array<string, mixed>> */
    public array $rowDiagnostics = [];

    /** @var list<int> */
    public array $layoutShiftRows = [];

    /** @param ParsedEstimateItem $item */
    public function appendItem(array $item): void
    {
        $this->currentItem = count($this->items);
        $this->items[] = $item;
    }

    public function hasActiveItem(): bool
    {
        return $this->currentItem !== null;
    }

    public function closeItem(): void
    {
        $this->currentItem = null;
    }

    /** @return ParsedEstimateItem */
    public function activeItem(): array
    {
        $index = $this->currentItem ?? throw new \LogicException('Missing current item index.');

        return $this->items[$index] ?? throw new \LogicException('Missing current estimate item.');
    }

    /** @param ParsedEstimateItem $item */
    public function updateItem(array $item): void
    {
        $index = $this->currentItem ?? throw new \LogicException('Missing current item index.');
        $this->items[$index] = $item;
    }

    public function reportAnomaly(EstimateRow $row, string $reason): void
    {
        $this->anomalousRanges[] = $row->excelRow;
        $this->rowDiagnostics[] = [
            'sheet' => $row->sheet->sheetName,
            'row' => $row->excelRow,
            'source_location' => $row->anchor,
            'reason' => $reason,
        ];
    }
}
