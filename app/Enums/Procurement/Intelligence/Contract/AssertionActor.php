<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Сторона-исполнитель действия в утверждении Assertion v2 (S02, S03, S11).
 */
enum AssertionActor: string
{
    case Contractor = 'contractor';
    case Customer = 'customer';
    case Other = 'other';
    case Unknown = 'unknown';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function storageCode(): int
    {
        return match ($this) {
            self::Contractor => 1,
            self::Customer => 2,
            self::Other => 3,
            self::Unknown => 4,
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
