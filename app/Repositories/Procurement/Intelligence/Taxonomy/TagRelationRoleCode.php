<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

use InvalidArgumentException;

/**
 * Роли связи тега с сущностью в `intel_entity_tags.relation_role_id` (S04 §6, S11 §3 табл. 5).
 */
enum TagRelationRoleCode: int
{
    case PrimaryCategory = 1;
    case RequiredEquipment = 2;
    case MentionedEquipment = 3;
    case MarketplaceExample = 4;
    case WorkScope = 5;
    case DocumentRole = 6;
    case RiskTag = 7;

    public static function fromKey(string $key): self
    {
        return match (strtolower(trim($key))) {
            'primary_category' => self::PrimaryCategory,
            'required_equipment' => self::RequiredEquipment,
            'mentioned_equipment' => self::MentionedEquipment,
            'marketplace_example' => self::MarketplaceExample,
            'work_scope' => self::WorkScope,
            'document_role' => self::DocumentRole,
            'risk_tag' => self::RiskTag,
            default => throw new InvalidArgumentException("Неизвестная роль связи тега: '{$key}'."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::PrimaryCategory => 'primary_category',
            self::RequiredEquipment => 'required_equipment',
            self::MentionedEquipment => 'mentioned_equipment',
            self::MarketplaceExample => 'marketplace_example',
            self::WorkScope => 'work_scope',
            self::DocumentRole => 'document_role',
            self::RiskTag => 'risk_tag',
        };
    }
}
