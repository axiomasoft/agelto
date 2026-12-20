<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код вида значения утверждения Assertion v2 в `agelto_intel` (S02, S11 §2).
 */
enum ValueKindCode: int
{
    case Quantity = 1;
    case NumericRange = 2;
    case Categorical = 3;
    case DimensionTuple = 4;
    case Schedule = 5;
    case MoneyPrice = 6;
    case Regulatory = 7;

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
            'quantity' => self::Quantity,
            'numeric_range' => self::NumericRange,
            'categorical' => self::Categorical,
            'dimension_tuple' => self::DimensionTuple,
            'schedule' => self::Schedule,
            'money_price' => self::MoneyPrice,
            'regulatory' => self::Regulatory,
            default => throw new InvalidArgumentException("Неизвестный ключ ValueKindCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Quantity => 'quantity',
            self::NumericRange => 'numeric_range',
            self::Categorical => 'categorical',
            self::DimensionTuple => 'dimension_tuple',
            self::Schedule => 'schedule',
            self::MoneyPrice => 'money_price',
            self::Regulatory => 'regulatory',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Quantity => 'Количество',
            self::NumericRange => 'Числовой предел или диапазон',
            self::Categorical => 'Категориальная характеристика',
            self::DimensionTuple => 'Размерный кортеж',
            self::Schedule => 'Срок или график',
            self::MoneyPrice => 'Денежная сумма или цена',
            self::Regulatory => 'Нормативное требование',
        };
    }
}
