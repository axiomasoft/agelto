<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код семейства источника факта в `agelto_intel` (S11 §2).
 */
enum SourceFamilyCode: int
{
    case CardItem = 1;
    case Estimate = 2;
    case TechSpec = 3;
    case Specification = 4;
    case Vor = 5;
    case ContractDraft = 6;
    case Schedule = 7;
    case Kac = 8;
    case MarketplaceOffer = 9;

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): int => $case->value, self::cases());
    }

    public static function fromKey(string $key): self
    {
        return match ($key) {
            'card_item' => self::CardItem,
            'estimate' => self::Estimate,
            'tech_spec' => self::TechSpec,
            'specification' => self::Specification,
            'vor' => self::Vor,
            'contract_draft' => self::ContractDraft,
            'schedule' => self::Schedule,
            'kac' => self::Kac,
            'marketplace_offer' => self::MarketplaceOffer,
            default => throw new InvalidArgumentException("Неизвестный ключ SourceFamilyCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::CardItem => 'card_item',
            self::Estimate => 'estimate',
            self::TechSpec => 'tech_spec',
            self::Specification => 'specification',
            self::Vor => 'vor',
            self::ContractDraft => 'contract_draft',
            self::Schedule => 'schedule',
            self::Kac => 'kac',
            self::MarketplaceOffer => 'marketplace_offer',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CardItem => 'Позиция карточки закупки',
            self::Estimate => 'Смета',
            self::TechSpec => 'Техническое задание',
            self::Specification => 'Спецификация',
            self::Vor => 'Ведомость объёмов работ',
            self::ContractDraft => 'Проект контракта',
            self::Schedule => 'График работ / поставок',
            self::Kac => 'Конъюнктурный анализ цен / КП',
            self::MarketplaceOffer => 'Предложение маркетплейса',
        };
    }
}
