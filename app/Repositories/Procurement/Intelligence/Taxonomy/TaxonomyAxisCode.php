<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

use InvalidArgumentException;

/**
 * Стабильные оси справочника `intel_taxonomy_terms` (S04 §6, S11 §3 табл. 7).
 */
enum TaxonomyAxisCode: int
{
    case IndustryCategory = 1;
    case Equipment = 2;
    case Material = 3;
    case WorkType = 4;
    case Brand = 5;
    case DocumentKind = 6;
    case MarketplaceChannel = 7;
    case RequirementTag = 8;

    public static function fromKey(string $key): self
    {
        return match (strtolower(trim($key))) {
            'industry_category' => self::IndustryCategory,
            'equipment' => self::Equipment,
            'material' => self::Material,
            'work_type' => self::WorkType,
            'brand' => self::Brand,
            'document_kind' => self::DocumentKind,
            'marketplace_channel' => self::MarketplaceChannel,
            'requirement_tag' => self::RequirementTag,
            default => throw new InvalidArgumentException("Неизвестная ось таксономии: '{$key}'."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::IndustryCategory => 'industry_category',
            self::Equipment => 'equipment',
            self::Material => 'material',
            self::WorkType => 'work_type',
            self::Brand => 'brand',
            self::DocumentKind => 'document_kind',
            self::MarketplaceChannel => 'marketplace_channel',
            self::RequirementTag => 'requirement_tag',
        };
    }
}
