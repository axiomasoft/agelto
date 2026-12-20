<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код канала предложения в `intel_document_sections.source_channel_id` (S11 §3).
 */
enum SourceChannelCode: int
{
    case Ozon = 1;
    case Wildberries = 2;
    case VendorKp = 3;
    case PriceList = 4;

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
            'ozon' => self::Ozon,
            'wildberries' => self::Wildberries,
            'vendor_kp' => self::VendorKp,
            'price_list' => self::PriceList,
            default => throw new InvalidArgumentException("Неизвестный ключ SourceChannelCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Ozon => 'ozon',
            self::Wildberries => 'wildberries',
            self::VendorKp => 'vendor_kp',
            self::PriceList => 'price_list',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Ozon => 'Ozon',
            self::Wildberries => 'Wildberries',
            self::VendorKp => 'Коммерческое предложение поставщика',
            self::PriceList => 'Прайс-лист',
        };
    }
}
