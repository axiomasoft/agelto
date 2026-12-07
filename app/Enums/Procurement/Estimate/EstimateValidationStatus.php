<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Результат детерминированной проверки сметы, вычисляемый верификатором
 * и сохраняемый в `prc_estimates.validation_status`.
 * Valid: полнота и арифметика в допуске.
 * Suspicious: есть аномалии сумм, пропусков или дублей; данные сохраняются для проверки и re-run.
 * Invalid: существенная потеря данных; результат также сохраняется, но требует первоочередного внимания.
 * ArithmeticDiscrepancyFlagged: терминальный статус расхождения арифметики при исчерпании ReaskPolicy.
 */
enum EstimateValidationStatus: string
{
    case Valid = 'valid';
    case Suspicious = 'suspicious';
    case Invalid = 'invalid';
    case ArithmeticDiscrepancyFlagged = 'arithmetic_discrepancy_flagged';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'Пройдена',
            self::Suspicious => 'Есть замечания',
            self::Invalid => 'Есть существенные ошибки',
            self::ArithmeticDiscrepancyFlagged => 'Расхождение арифметики',
        };
    }
}
