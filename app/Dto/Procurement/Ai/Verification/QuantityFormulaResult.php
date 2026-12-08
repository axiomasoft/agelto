<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

/**
 * Результат безопасного вычисления формулы объёмов ВОР (`QuantityFormula`) в PHP 8.6 BCMath.
 */
final readonly class QuantityFormulaResult
{
    /**
     * @param  numeric-string|null  $value  Итог, округлённый до 7 знаков (`RoundingMode::HalfAwayFromZero`) по 421/пр.
     * @param  numeric-string|null  $rawValue  Промежуточное значение (scale = 16) до финального округления.
     */
    public function __construct(
        public bool $valid,
        public ?string $value = null,
        public ?string $rawValue = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}

    /**
     * @param  numeric-string  $value
     * @param  numeric-string  $rawValue
     */
    public static function ok(string $value, string $rawValue): self
    {
        return new self(valid: true, value: $value, rawValue: $rawValue);
    }

    public static function error(string $code, string $message): self
    {
        return new self(valid: false, errorCode: $code, errorMessage: $message);
    }
}
