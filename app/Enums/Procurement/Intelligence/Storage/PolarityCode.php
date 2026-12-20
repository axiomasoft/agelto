<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код полярности утверждения в `agelto_intel` (S02, S11 §2).
 */
enum PolarityCode: int
{
    case Affirmed = 1;
    case Negated = 2;
    case Conditional = 3;
    case Uncertain = 4;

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
            'affirmed' => self::Affirmed,
            'negated' => self::Negated,
            'conditional' => self::Conditional,
            'uncertain' => self::Uncertain,
            default => throw new InvalidArgumentException("Неизвестный ключ PolarityCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Affirmed => 'affirmed',
            self::Negated => 'negated',
            self::Conditional => 'conditional',
            self::Uncertain => 'uncertain',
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
