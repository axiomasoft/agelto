<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код состояния архивной партиции в `intel_archive_registry.state` (S11 §3).
 */
enum ArchiveStateCode: int
{
    case Exporting = 1;
    case Uploaded = 2;
    case Verified = 3;
    case Detached = 4;
    case Quarantined = 5;
    case Dropped = 6;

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
            'exporting' => self::Exporting,
            'uploaded' => self::Uploaded,
            'verified' => self::Verified,
            'detached' => self::Detached,
            'quarantined' => self::Quarantined,
            'dropped' => self::Dropped,
            default => throw new InvalidArgumentException("Неизвестный ключ ArchiveStateCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Exporting => 'exporting',
            self::Uploaded => 'uploaded',
            self::Verified => 'verified',
            self::Detached => 'detached',
            self::Quarantined => 'quarantined',
            self::Dropped => 'dropped',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Exporting => 'Экспорт в Parquet',
            self::Uploaded => 'Загружено в S3 Ice',
            self::Verified => 'Сверено (Reconciliation Gate)',
            self::Detached => 'Отцеплено от родительской таблицы',
            self::Quarantined => 'В карантине',
            self::Dropped => 'Удалено из БД',
        };
    }
}
