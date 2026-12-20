<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код семантической роли утверждения в `agelto_intel` (S02, S11 §2).
 */
enum RoleCode: int
{
    case Required = 1;
    case Example = 2;
    case Offer = 3;
    case Context = 4;
    case Uncertain = 5;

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
            'required' => self::Required,
            'example' => self::Example,
            'offer' => self::Offer,
            'context' => self::Context,
            'uncertain' => self::Uncertain,
            default => throw new InvalidArgumentException("Неизвестный ключ RoleCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Required => 'required',
            self::Example => 'example',
            self::Offer => 'offer',
            self::Context => 'context',
            self::Uncertain => 'uncertain',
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
