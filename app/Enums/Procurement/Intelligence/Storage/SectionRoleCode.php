<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код роли секции мульти-ролевого документа в `intel_document_sections` (S11 §3).
 */
enum SectionRoleCode: int
{
    case TechSpec = 1;
    case Specification = 2;
    case Vor = 3;
    case ContractDraft = 4;
    case Schedule = 5;
    case Kac = 6;
    case MarketplaceOffer = 7;
    case EstimateRef = 8;
    case PsdStamp = 9;
    case Other = 10;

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
            'tech_spec' => self::TechSpec,
            'specification' => self::Specification,
            'vor' => self::Vor,
            'contract_draft' => self::ContractDraft,
            'schedule' => self::Schedule,
            'kac' => self::Kac,
            'marketplace_offer' => self::MarketplaceOffer,
            'estimate_ref' => self::EstimateRef,
            'psd_stamp' => self::PsdStamp,
            'other' => self::Other,
            default => throw new InvalidArgumentException("Неизвестный ключ SectionRoleCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::TechSpec => 'tech_spec',
            self::Specification => 'specification',
            self::Vor => 'vor',
            self::ContractDraft => 'contract_draft',
            self::Schedule => 'schedule',
            self::Kac => 'kac',
            self::MarketplaceOffer => 'marketplace_offer',
            self::EstimateRef => 'estimate_ref',
            self::PsdStamp => 'psd_stamp',
            self::Other => 'other',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::TechSpec => 'Техническое задание',
            self::Specification => 'Спецификация',
            self::Vor => 'Ведомость объёмов работ',
            self::ContractDraft => 'Проект контракта',
            self::Schedule => 'График работ / поставок',
            self::Kac => 'Конъюнктурный анализ цен / КП',
            self::MarketplaceOffer => 'Предложение маркетплейса',
            self::EstimateRef => 'Ссылка на смету',
            self::PsdStamp => 'Штамп ПСД',
            self::Other => 'Прочая секция',
        };
    }
}
