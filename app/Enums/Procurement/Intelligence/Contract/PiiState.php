<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

use InvalidArgumentException;

/**
 * Статус очистки персональных данных (152-ФЗ) на результате анализа и в витринах (S02, S11).
 *
 * Строки в состоянии `unchecked` (код хранения 0) не допускаются в поисковые витрины и обзоры.
 */
enum PiiState: string
{
    case Unchecked = 'unchecked';
    case Clean = 'clean';
    case Redacted = 'redacted';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public static function fromStorageCode(int $code): self
    {
        return match ($code) {
            0 => self::Unchecked,
            1 => self::Clean,
            2 => self::Redacted,
            default => throw new InvalidArgumentException("Неизвестный код хранения PiiState: {$code}."),
        };
    }

    public function storageCode(): int
    {
        return match ($this) {
            self::Unchecked => 0,
            self::Clean => 1,
            self::Redacted => 2,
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
