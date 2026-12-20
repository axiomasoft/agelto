<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код состояния очистки ПДн (152-ФЗ) в `agelto_intel` (S11 §2).
 *
 * Строки с кодом `0` (`unchecked`) физически не допускаются в поисковые витрины и обзоры.
 */
enum PiiStateCode: int
{
    case Unchecked = 0;
    case Clean = 1;
    case Redacted = 2;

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
            'unchecked' => self::Unchecked,
            'clean' => self::Clean,
            'redacted' => self::Redacted,
            default => throw new InvalidArgumentException("Неизвестный ключ PiiStateCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Unchecked => 'unchecked',
            self::Clean => 'clean',
            self::Redacted => 'redacted',
        };
    }

    public function isPublishable(): bool
    {
        return $this !== self::Unchecked;
    }

    public function label(): string
    {
        return match ($this) {
            self::Unchecked => 'Не проверено',
            self::Clean => 'Персональные данные не обнаружены',
            self::Redacted => 'Персональные данные обезличены',
        };
    }
}
