<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Полярность утверждения Assertion v2 (S02, S11).
 */
enum AssertionPolarity: string
{
    case Affirmed = 'affirmed';
    case Negated = 'negated';
    case Conditional = 'conditional';
    case Uncertain = 'uncertain';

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
            self::Affirmed => 1,
            self::Negated => 2,
            self::Conditional => 3,
            self::Uncertain => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Affirmed => 'Утвердительное',
            self::Negated => 'Отрицательное',
            self::Conditional => 'Условное',
            self::Uncertain => 'Неопределённое',
        };
    }
}
