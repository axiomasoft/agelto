<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

/**
 * Запись узла таксономии из `intel.intel_taxonomy_terms`.
 */
final readonly class TaxonomyTermRecord
{
    /**
     * @param  list<string>  $aliases
     * @param  array<string, mixed>  $externalCodes
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public int $id,
        public string $slug,
        public TaxonomyAxisCode $axis,
        public string $kind,
        public string $code,
        public ?int $parentId,
        public string $label,
        public array $aliases,
        public int $statusId,
        public ?int $mergedIntoId,
        public int $originId,
        public array $externalCodes = [],
        public array $attributes = [],
    ) {}
}
