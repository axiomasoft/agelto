<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код уровня происхождения факта в `agelto_intel` (S02, S11 §2).
 */
enum ProvenanceTierCode: int
{
    case Structured = 1;
    case Text = 2;
    case Ocr = 3;
    case Inferred = 4;
    case Rule = 5;
    case HumanVerified = 6;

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
            'structured' => self::Structured,
            'text' => self::Text,
            'ocr' => self::Ocr,
            'inferred' => self::Inferred,
            'rule' => self::Rule,
            'human_verified' => self::HumanVerified,
            default => throw new InvalidArgumentException("Неизвестный ключ ProvenanceTierCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Structured => 'structured',
            self::Text => 'text',
            self::Ocr => 'ocr',
            self::Inferred => 'inferred',
            self::Rule => 'rule',
            self::HumanVerified => 'human_verified',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Structured => 'Структурированный источник',
            self::Text => 'Текстовый слой',
            self::Ocr => 'Распознавание (OCR)',
            self::Inferred => 'Выведено по контексту',
            self::Rule => 'Детерминированное правило',
            self::HumanVerified => 'Подтверждено человеком',
        };
    }
}
