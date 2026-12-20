<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

/**
 * Верхнеуровневый вид спроса строки ведомости потребности (05.1, S05).
 */
enum DemandKind: string
{
    case Supply = 'supply';
    case WorkWithMaterials = 'work_with_materials';
    case WorkOnly = 'work_only';
    case SummaryTotal = 'summary_total';
    case OfferExample = 'offer_example';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function isSupplyEligible(): bool
    {
        return $this === self::Supply;
    }

    public function isOfferExample(): bool
    {
        return $this === self::OfferExample;
    }

    public function isSummaryTotal(): bool
    {
        return $this === self::SummaryTotal;
    }

    public function label(): string
    {
        return match ($this) {
            self::Supply => 'Поставка',
            self::WorkWithMaterials => 'Работы с материалами',
            self::WorkOnly => 'Только работы / услуги',
            self::SummaryTotal => 'Сводный / накопительный итог',
            self::OfferExample => 'Коммерческое предложение / пример',
        };
    }
}
