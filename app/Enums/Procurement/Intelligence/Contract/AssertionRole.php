<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Семантическая роль утверждения Assertion v2 (S02, S03, S11).
 */
enum AssertionRole: string
{
    case Required = 'required';
    case Example = 'example';
    case Offer = 'offer';
    case Context = 'context';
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
            self::Required => 1,
            self::Example => 2,
            self::Offer => 3,
            self::Context => 4,
            self::Uncertain => 5,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Required => 'Обязательное требование',
            self::Example => 'Пример или аналог',
            self::Offer => 'Коммерческое предложение',
            self::Context => 'Контекстное упоминание',
            self::Uncertain => 'Неопределённая роль',
        };
    }
}
