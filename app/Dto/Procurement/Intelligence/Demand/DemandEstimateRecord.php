<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;

/**
 * Пакетно прочитанная смета из `DemandEstimateReadRepository` с выведенными
 * форматом источника и уровнем сметы (без несуществующих колонок `source_format`/`estimate_level`).
 */
final readonly class DemandEstimateRecord
{
    /**
     * @param  numeric-string|null  $totalAmount
     * @param  array<string, mixed>  $passport
     * @param  array<string, mixed>  $analysisProvenance
     * @param  array<string, mixed>  $screeningResult
     * @param  list<DemandEstimateItemRecord>  $items
     */
    public function __construct(
        public int $id,
        public int $procurementId,
        public ?int $documentId,
        public int $documentVersionId,
        public ?string $documentTitle,
        public ?string $documentExtension,
        public ?string $estimateNumber,
        public string $title,
        public ?string $totalAmount,
        public string $currency,
        public string $validationStatus,
        public ?int $duplicateOfEstimateId,
        public EstimateLevel $estimateLevel,
        public EstimateSourceFormat $sourceFormat,
        public ?string $representationKind,
        public ?float $ocrPageRatio,
        public ?string $analysisTrack,
        public int $rowsExtracted,
        public array $passport = [],
        public array $analysisProvenance = [],
        public array $screeningResult = [],
        public array $items = [],
    ) {}

    public function effectiveItemCount(): int
    {
        return $this->items !== [] ? count($this->items) : max(0, $this->rowsExtracted);
    }

    public function totalResourceCount(): int
    {
        $count = 0;
        foreach ($this->items as $item) {
            $count += count($item->resources);
        }

        return $count;
    }
}
