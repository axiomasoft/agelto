<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Уровень происхождения утверждения Assertion v2 (S02, S03).
 *
 * Заменяет некалиброванный числовой `confidence` LLM (в v1 числовой confidence запрещён).
 */
enum ProvenanceTier: string
{
    case Structured = 'structured';
    case Text = 'text';
    case Ocr = 'ocr';
    case Inferred = 'inferred';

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
            self::Structured => 1,
            self::Text => 2,
            self::Ocr => 3,
            self::Inferred => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Structured => 'Структурированный источник',
            self::Text => 'Текстовый слой',
            self::Ocr => 'Распознавание (OCR)',
            self::Inferred => 'Выведено по контексту',
        };
    }
}
