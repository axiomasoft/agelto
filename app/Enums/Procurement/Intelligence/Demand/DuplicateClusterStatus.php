<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

/**
 * Статус сметы в кластере дублей форматов (05.1, S05).
 *
 * Сиротский `duplicate_of_estimate_id` или недоказанный дубль получает статус `Disputed`
 * («Нужно уточнить») и НИКОГДА не включается молча в канонический итог.
 */
enum DuplicateClusterStatus: string
{
    case Canonical = 'canonical';
    case Duplicate = 'duplicate';
    case Disputed = 'disputed';

    public function isCanonical(): bool
    {
        return $this === self::Canonical;
    }

    public function isDuplicate(): bool
    {
        return $this === self::Duplicate;
    }

    public function isDisputed(): bool
    {
        return $this === self::Disputed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Canonical => 'Канон',
            self::Duplicate => 'Дубль формата',
            self::Disputed => 'Нужно уточнить',
        };
    }
}
