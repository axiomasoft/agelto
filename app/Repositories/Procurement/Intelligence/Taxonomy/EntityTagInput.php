<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;

/**
 * Входная структура для синхронизации тега сущности в `intel.intel_entity_tags`.
 */
final readonly class EntityTagInput
{
    public function __construct(
        public int $termId,
        public TaxonomyAxisCode $axis,
        public TagRelationRoleCode $relationRole = TagRelationRoleCode::PrimaryCategory,
        public ProvenanceTierCode $provenanceTier = ProvenanceTierCode::Rule,
        public ?string $sourceRef = null,
    ) {}
}
