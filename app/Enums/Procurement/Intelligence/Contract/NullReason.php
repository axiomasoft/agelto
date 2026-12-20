<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Причина отсутствия определённого значения утверждения Assertion v2 (S02, S03).
 */
enum NullReason: string
{
    case NotRead = 'not_read';
    case NotStated = 'not_stated';
    case NotApplicable = 'not_applicable';
    case Conflict = 'conflict';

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
            self::NotRead => 1,
            self::NotStated => 2,
            self::NotApplicable => 3,
            self::Conflict => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::NotRead => 'Фрагмент не прочитан',
            self::NotStated => 'Не указано в источнике',
            self::NotApplicable => 'Не применимо',
            self::Conflict => 'Противоречие в источнике',
        };
    }
}
