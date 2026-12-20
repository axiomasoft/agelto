<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

/**
 * Агрегированный объём совместимых по размерности (`dimension` + `baseSiUnit`) строк поставки.
 */
final readonly class DemandQuantityTotal
{
    /**
     * @param  numeric-string  $totalValueSi
     * @param  list<string>  $canonicalUnitCodes
     * @param  list<string>  $contributingLineKeys
     */
    public function __construct(
        public string $dimension,
        public string $baseSiUnit,
        public string $totalValueSi,
        public array $canonicalUnitCodes,
        public int $lineCount,
        public array $contributingLineKeys,
    ) {}

    /**
     * @return array{
     *     dimension: string,
     *     base_si_unit: string,
     *     total_value_si: string,
     *     canonical_unit_codes: list<string>,
     *     line_count: int,
     *     contributing_line_keys: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'dimension' => $this->dimension,
            'base_si_unit' => $this->baseSiUnit,
            'total_value_si' => $this->totalValueSi,
            'canonical_unit_codes' => $this->canonicalUnitCodes,
            'line_count' => $this->lineCount,
            'contributing_line_keys' => $this->contributingLineKeys,
        ];
    }
}
