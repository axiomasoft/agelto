<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\QuantityDecimal;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Validation\SemanticValidator;
use Spatie\LaravelData\Data;

/** @implements SemanticValidator<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> */
final readonly class ExtractionSemanticValidator implements SemanticValidator
{
    /**
     * @param  array<string,int>  $sourceAnchors  Immutable representation anchor => original page.
     * @param  list<int>  $blankPages
     */
    public function __construct(
        private RowRange|PageRange|PositionRange $expected,
        private int $estimateOrdinal,
        private array $sourceAnchors,
        private array $blankPages = [],
        private bool $checkPositionTotals = true,
        private ?ExtractionArithmeticPolicy $arithmetic = null,
        private bool $allowEmptySubslice = false,
        private bool $validateTotalParents = true,
        private EstimateArithmeticVerifier $verifier = new EstimateArithmeticVerifier,
        private ?PositionManifest $positions = null,
    ) {}

    public static function configuredArithmetic(): ExtractionArithmeticPolicy
    {
        return new ExtractionArithmeticPolicy(
            roundingTolerance: config()->string('ai.extraction.rounding_tolerance'),
            coefficientTolerance: config()->string('ai.extraction.coefficient_tolerance'),
            verifierVersion: EstimateArithmeticVerifier::VERSION,
        );
    }

    /** @return list<string> */
    public function errors(object $data): array
    {
        $positionRange = $this->expected instanceof PositionRange;
        if ($positionRange) {
            // Контекст шапки не является результатом извлечения. Только явно
            // помеченные ссылки можно отбросить, чужая координата остаётся ошибкой.
            $owned = static fn (AnchoredEstimateRow|FlatTotalNode $entry): bool => ! preg_match('/^read_only:page:\d+:line:\d+$/D', $entry->source_anchor);
            $data->rows = array_values(array_filter($data->rows, $owned));
            $data->totals = array_values(array_filter($data->totals, $owned));
        }
        $grid = $this->expected instanceof RowRange && $this->positions !== null;
        $pageRange = $this->expected instanceof PageRange;
        $expectedPages = $pageRange ? range($this->expected->start, $this->expected->end - 1) : [];
        if ($pageRange && ((! $data instanceof PageExtractionOutput && ! $data instanceof PageExtractionOutputV2) || $data->covered_pages !== $expectedPages)) {
            return ['coverage_gap'];
        }
        if ($data->rows === [] && $data->totals === [] && ! $this->allowEmptySubslice && (! $pageRange || array_diff($expectedPages, $this->blankPages) !== [])) {
            return ['empty_required_output'];
        }
        if ($positionRange || $grid) {
            $pages = array_values(array_unique($this->sourceAnchors));
            sort($pages, SORT_NUMERIC);
            if ((! $data instanceof PageExtractionOutput && ! $data instanceof PageExtractionOutputV2)
                || array_diff($data->covered_pages, $pages) !== []) {
                return ['coverage_gap'];
            }
        }
        $errors = [];
        $indices = [];
        $anchors = [];
        $rounding = $this->arithmetic->roundingTolerance ?? '0.00';
        $coefficient = $this->arithmetic?->coefficientTolerance;
        foreach ($data->rows as $anchored) {
            $row = $anchored->row;
            if ($anchored->estimate_ordinal !== $this->estimateOrdinal
                || ($this->sourceAnchors[$anchored->source_anchor] ?? null) !== $anchored->page_index) {
                $errors[] = 'invalid_source_anchor';
            }
            if (isset($indices[$row->row_index]) || isset($anchors[$anchored->source_anchor])) {
                $errors[] = 'duplicate_row';
            }
            $indices[$row->row_index] = true;
            $anchors[$anchored->source_anchor] = true;
            if (! $grid && $this->expected instanceof RowRange && ($row->row_index < $this->expected->start || $row->row_index >= $this->expected->end)) {
                $errors[] = 'row_out_of_range';
            }
            if (($pageRange || $positionRange || $grid) && (($pageRange && ($anchored->page_index < $this->expected->start || $anchored->page_index >= $this->expected->end))
                || preg_match('/^page:([0-9]+):line:([0-9]+)$/D', $anchored->source_anchor, $position) !== 1
                || $row->row_index !== (int) $position[1] * 100000 + (int) $position[2])) {
                $errors[] = 'row_out_of_range';
            }
            if ($row->quantity !== null && ($row->unit === null || trim($row->unit) === '')) {
                $errors[] = 'missing_unit';
            }
            if ($row->quality !== null && (! $row->quality->reason->isModelOrigin() || $row->quality->fields === [])) {
                $errors[] = 'invalid_model_quality';
            }
        }
        if (! $grid && $this->expected instanceof RowRange && count($indices) !== $this->expected->end - $this->expected->start) {
            $errors[] = 'coverage_gap';
        }
        if ($positionRange && ! array_any($data->rows, static fn (AnchoredEstimateRow $row): bool => $row->isLineItem())) {
            $errors[] = 'coverage_gap';
        }
        if ($this->expected instanceof PositionRange && $this->positions?->confidence === 'exact') {
            try {
                $batch = self::positions($this->positions, $this->expected, $data->rows);
                if (($this->validateTotalParents && $batch->missing !== []) || $batch->accepted === []) {
                    $errors[] = 'coverage_gap';
                }
            } catch (\InvalidArgumentException) {
                $errors[] = 'invalid_position_anchor';
            }
        }
        $errors = [...$errors, ...$this->totalsErrors($data->totals)];

        return array_values(array_unique($errors));
    }

    /** @param array<AnchoredEstimateRow> $rows */
    public static function positions(PositionManifest $manifest, PositionRange $range, array $rows): PositionBatch
    {
        $coordinates = [];
        foreach ($rows as $anchored) {
            // Проверенный source_anchor может указывать на шифр или на название.
            // Обе строки внутри source_span дают один ID, независимо от модели.
            if ($anchored->isLineItem()) {
                $coordinates[] = $anchored->row->row_index;
            }
        }

        return PositionBatch::partition($manifest, $range, $coordinates);
    }

    /**
     * Collects non-blocking arithmetic & unit warnings (`totals_arithmetic`, `unit_multiplier_mismatch`)
     * so structurally valid rows pass through to the 4-level verifier and `ReaskPolicy`.
     *
     * @param  ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2  $data
     * @return list<string>
     */
    public function warnings(Data $data): array
    {
        $warnings = [];
        $rounding = $this->arithmetic->roundingTolerance ?? '0.00';
        $coefficient = $this->arithmetic?->coefficientTolerance;

        foreach ($data->rows as $anchored) {
            if ($this->rowHasUnitMultiplierMismatch($anchored, $rounding, $coefficient)) {
                $warnings[] = 'unit_multiplier_mismatch';
            } elseif (! $this->rowAmountsMatch(anchored: $anchored, rounding: $rounding, coefficient: $coefficient)) {
                $warnings[] = 'totals_arithmetic';
            }
        }

        if ($this->arithmetic !== null && $this->checkPositionTotals
            && ! $this->positionTotalMatches(rows: $data->rows, totals: $data->totals, tolerance: $rounding)) {
            $warnings[] = 'totals_arithmetic';
        }

        return array_values(array_unique($warnings));
    }

    /**
     * @param  numeric-string  $rounding
     * @param  numeric-string|null  $coefficient
     */
    private function rowAmountsMatch(AnchoredEstimateRow $anchored, string $rounding, ?string $coefficient): bool
    {
        $row = $anchored->row;
        if ($row->quantity === null) {
            return true;
        }
        $quantity = (new QuantityDecimal($row->quantity))->numeric();
        $factors = $this->costFactors($anchored, $coefficient);
        $indexed = $coefficient !== null && $row->index_value !== null && $row->total_price_base !== null
            ? self::multiply(left: (new MoneyDecimal($row->total_price_base))->numeric(), right: (new MoneyDecimal($row->index_value))->numeric())
            : null;

        return $this->amountMatches(quantity: $quantity, price: $row->unit_price_base, total: $row->total_price_base, factors: $factors,
            indexed: null, rounding: $rounding, coefficient: $coefficient, unit: $row->unit)
            && $this->amountMatches(quantity: $quantity, price: $row->unit_price_curr, total: $row->total_price_curr, factors: $factors,
                indexed: $indexed, rounding: $rounding, coefficient: $coefficient, unit: $row->unit);
    }

    /**
     * @param  numeric-string  $rounding
     * @param  numeric-string|null  $coefficient
     */
    private function rowHasUnitMultiplierMismatch(AnchoredEstimateRow $anchored, string $rounding, ?string $coefficient): bool
    {
        $row = $anchored->row;
        if ($row->quantity === null) {
            return false;
        }
        $quantity = (new QuantityDecimal($row->quantity))->numeric();
        $factors = $this->costFactors($anchored, $coefficient);
        $indexed = $coefficient !== null && $row->index_value !== null && $row->total_price_base !== null
            ? self::multiply(left: (new MoneyDecimal($row->total_price_base))->numeric(), right: (new MoneyDecimal($row->index_value))->numeric())
            : null;

        foreach ([
            [$row->unit_price_base, $row->total_price_base, null],
            [$row->unit_price_curr, $row->total_price_curr, $indexed],
        ] as [$price, $total, $idx]) {
            if ($price === null || $total === null) {
                continue;
            }
            $outcome = $this->verifier->checkDualRoundingEquation(
                quantity: $quantity,
                price: (new MoneyDecimal($price))->numeric(),
                actualTotal: (new MoneyDecimal($total))->numeric(),
                factors: $coefficient === null ? [] : $factors,
                unit: $row->unit,
                lineToleranceRub: $rounding,
                lineTolerancePct: '0',
                indexedExpected: $coefficient === null ? null : $idx,
                coeffToleranceOverride: $coefficient,
                allowDirectWithoutAddon: true,
            );
            if ($outcome['unit_multiplier_mismatch']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<numeric-string>
     */
    private function costFactors(AnchoredEstimateRow $anchored, ?string $coefficient): array
    {
        $factors = [];
        foreach ($coefficient === null ? [] : ($anchored->row->attributes->modifiers ?? []) as $modifier) {
            if ($modifier->value !== null && $modifier->kind !== ModifierKind::Qty) {
                $factors[] = (new MoneyDecimal($modifier->value))->numeric();
            }
        }

        return $factors;
    }

    /**
     * @param  numeric-string  $quantity
     * @param  list<numeric-string>  $factors
     * @param  numeric-string|null  $indexed
     * @param  numeric-string  $rounding
     * @param  numeric-string|null  $coefficient
     */
    private function amountMatches(
        string $quantity,
        ?string $price,
        ?string $total,
        array $factors,
        ?string $indexed,
        string $rounding,
        ?string $coefficient,
        ?string $unit = null,
    ): bool {
        if ($price === null || $total === null) {
            return true;
        }
        $actual = (new MoneyDecimal($total))->numeric();
        $priceNormalized = (new MoneyDecimal($price))->numeric();

        $outcome = $this->verifier->checkDualRoundingEquation(
            quantity: $quantity,
            price: $priceNormalized,
            actualTotal: $actual,
            factors: $coefficient === null ? [] : $factors,
            unit: $unit,
            lineToleranceRub: $rounding,
            lineTolerancePct: '0',
            indexedExpected: $coefficient === null ? null : $indexed,
            coeffToleranceOverride: $coefficient,
            allowDirectWithoutAddon: true,
        );

        // Preserve unit_multiplier_mismatch as non-reaskable warning instead of rejecting as totals_arithmetic.
        return $outcome['matched'] || $outcome['unit_multiplier_mismatch'];
    }

    /**
     * @param  array<AnchoredEstimateRow>  $rows
     * @param  array<FlatTotalNode>  $totals
     * @param  numeric-string  $tolerance
     */
    private function positionTotalMatches(array $rows, array $totals, string $tolerance): bool
    {
        $sum = '0.00';
        $hasItems = false;
        foreach ($rows as $anchored) {
            if (! $anchored->isLineItem()) {
                continue;
            }
            $row = $anchored->row;
            if ($row->total_price_curr === null) {
                return true;
            }
            $hasItems = true;
            $sum = bcadd($sum, self::roundHalfUpCents((new MoneyDecimal($row->total_price_curr))->numeric()), 2);
        }
        if (! $hasItems) {
            return true;
        }

        // Only a root that explicitly sums line items is comparable: other totals may include taxes or uplifts.
        foreach ($totals as $node) {
            if ($node->parent_id === null && $node->value !== null
                && in_array(mb_strtolower(trim($node->label)), ['итого по позициям', 'сумма позиций'], true)
                && ! self::withinTolerance(expected: $sum, actual: (new MoneyDecimal($node->value))->numeric(), tolerance: $tolerance)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function multiply(string $left, string $right): string
    {
        return bcmul($left, $right, max(16, self::fractionLength($left) + self::fractionLength($right)));
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     * @param  numeric-string  $tolerance
     */
    public static function withinTolerance(string $expected, string $actual, string $tolerance): bool
    {
        $difference = bcsub(self::roundHalfUpCents($expected), self::roundHalfUpCents($actual), 2);

        $absoluteDifference = bccomp($difference, '0', 2) < 0 ? bcsub('0', $difference, 2) : $difference;

        return bccomp($absoluteDifference, $tolerance, 2) <= 0;
    }

    /**
     * @param  array<FlatTotalNode>  $nodes
     * @return list<string>
     */
    private function totalsErrors(array $nodes): array
    {
        $byId = [];
        foreach ($nodes as $node) {
            if ($node->estimate_ordinal !== $this->estimateOrdinal || ! array_key_exists($node->source_anchor, $this->sourceAnchors)) {
                return ['invalid_total_anchor'];
            }
            if (isset($byId[$node->node_id])) {
                return ['duplicate_total_node'];
            }
            $byId[$node->node_id] = $node;
        }
        $resolved = [];
        $steps = 0;
        foreach ($nodes as $node) {
            $seen = [];
            $cursor = $node;
            while (true) {
                if (++$steps > 8192) {
                    return ['totals_traversal_limit'];
                }
                if (isset($resolved[$cursor->node_id])) {
                    break;
                }
                if (isset($seen[$cursor->node_id])) {
                    return ['total_cycle'];
                }
                $seen[$cursor->node_id] = true;
                if ($cursor->parent_id === null) {
                    break;
                }
                if (! isset($byId[$cursor->parent_id])) {
                    if ($this->validateTotalParents) {
                        return ['missing_total_parent'];
                    }

                    break;
                }
                $cursor = $byId[$cursor->parent_id];
            }
            foreach (array_keys($seen) as $id) {
                $resolved[$id] = true;
            }
        }

        return [];
    }

    private static function fractionLength(string $decimal): int
    {
        $dot = strpos($decimal, '.');

        return $dot === false ? 0 : strlen($decimal) - $dot - 1;
    }

    /**
     * @param  numeric-string  $decimal
     * @return numeric-string
     */
    private static function roundHalfUpCents(string $decimal): string
    {
        return self::roundHalfUp($decimal, 2);
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function roundHalfUp(string $value, int $precision): string
    {
        return EstimateBcMath::round($value, $precision);
    }
}
