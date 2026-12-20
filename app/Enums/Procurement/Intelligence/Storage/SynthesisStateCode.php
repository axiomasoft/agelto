<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код жизненного цикла синтеза в `intel_document_syntheses.state` (S11 §3).
 */
enum SynthesisStateCode: int
{
    case Candidate = 1;
    case Active = 2;
    case Superseded = 3;
    case Redacted = 4;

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
            'candidate' => self::Candidate,
            'active' => self::Active,
            'superseded' => self::Superseded,
            'redacted' => self::Redacted,
            default => throw new InvalidArgumentException("Неизвестный ключ SynthesisStateCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Candidate => 'candidate',
            self::Active => 'active',
            self::Superseded => 'superseded',
            self::Redacted => 'redacted',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Candidate => 'Кандидат',
            self::Active => 'Активный',
            self::Superseded => 'Замещён новым синтезом',
            self::Redacted => 'Отозван / обезличен',
        };
    }
}
