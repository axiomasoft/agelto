<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код места хранения полезной нагрузки синтеза в `agelto_intel` (S11 §2).
 */
enum PayloadStorageCode: int
{
    case Inline = 1;
    case S3 = 2;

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
            'inline' => self::Inline,
            's3' => self::S3,
            default => throw new InvalidArgumentException("Неизвестный ключ PayloadStorageCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Inline => 'inline',
            self::S3 => 's3',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Inline => 'Внутри БД (JSONB TOAST LZ4)',
            self::S3 => 'Внешнее S3-хранилище',
        };
    }
}
