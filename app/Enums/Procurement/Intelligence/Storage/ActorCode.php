<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код стороны-исполнителя утверждения в `agelto_intel` (S02, S11 §2).
 */
enum ActorCode: int
{
    case Contractor = 1;
    case Customer = 2;
    case Other = 3;
    case Unknown = 4;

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
            'contractor' => self::Contractor,
            'customer' => self::Customer,
            'other' => self::Other,
            'unknown' => self::Unknown,
            default => throw new InvalidArgumentException("Неизвестный ключ ActorCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Contractor => 'contractor',
            self::Customer => 'customer',
            self::Other => 'other',
            self::Unknown => 'unknown',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Contractor => 'Подрядчик / поставщик',
            self::Customer => 'Заказчик',
            self::Other => 'Иная сторона',
            self::Unknown => 'Сторона не указана',
        };
    }
}
