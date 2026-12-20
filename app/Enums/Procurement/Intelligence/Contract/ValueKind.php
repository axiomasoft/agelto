<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Contract;

/**
 * Полиморфный вид значения утверждения Assertion v2 (S02, S03, S11).
 *
 * В фазе 02 валидатор принимает только `quantity` и `numeric_range`;
 * остальные 5 значений каркаса отклоняются с кодом `unsupported_kind` до фаз 05.2/E05.
 */
enum ValueKind: string
{
    case Quantity = 'quantity';
    case NumericRange = 'numeric_range';
    case Categorical = 'categorical';
    case DimensionTuple = 'dimension_tuple';
    case Schedule = 'schedule';
    case MoneyPrice = 'money_price';
    case Regulatory = 'regulatory';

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
            self::Quantity => 1,
            self::NumericRange => 2,
            self::Categorical => 3,
            self::DimensionTuple => 4,
            self::Schedule => 5,
            self::MoneyPrice => 6,
            self::Regulatory => 7,
        };
    }

    public function isSupportedInPhase02(): bool
    {
        return $this === self::Quantity || $this === self::NumericRange;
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
