<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код статуса секции в `intel_document_sections` (S11 §3).
 */
enum SectionStatusCode: int
{
    case Accepted = 1;
    case Partial = 2;
    case Empty = 3;
    case Failed = 4;
    case RefOnly = 5;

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
            'accepted' => self::Accepted,
            'partial' => self::Partial,
            'empty' => self::Empty,
            'failed' => self::Failed,
            'ref_only' => self::RefOnly,
            default => throw new InvalidArgumentException("Неизвестный ключ SectionStatusCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Accepted => 'accepted',
            self::Partial => 'partial',
            self::Empty => 'empty',
            self::Failed => 'failed',
            self::RefOnly => 'ref_only',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Accepted => 'Принята',
            self::Partial => 'Частично извлечена',
            self::Empty => 'Пустая',
            self::Failed => 'Ошибка извлечения',
            self::RefOnly => 'Только ссылка',
        };
    }
}
