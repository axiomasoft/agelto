<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

use InvalidArgumentException;

/**
 * Стабильные типы сущностей для полиморфных связей `intel_entity_tags` (S11 §3 табл. 5).
 */
enum TaxonomyEntityKindCode: int
{
    case Procurement = 1;
    case Lot = 2;
    case DocumentVersion = 3;
    case Section = 4;
    case Fact = 5;
    case Estimate = 6;

    public static function fromKey(string $key): self
    {
        return match (strtolower(trim($key))) {
            'procurement' => self::Procurement,
            'lot' => self::Lot,
            'document_version' => self::DocumentVersion,
            'section' => self::Section,
            'fact' => self::Fact,
            'estimate' => self::Estimate,
            default => throw new InvalidArgumentException("Неизвестный тип сущности тега: '{$key}'."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Procurement => 'procurement',
            self::Lot => 'lot',
            self::DocumentVersion => 'document_version',
            self::Section => 'section',
            self::Fact => 'fact',
            self::Estimate => 'estimate',
        };
    }
}
