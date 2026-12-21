<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Причина операторской коррекции результата AI-анализа.
 */
enum CorrectionReason: string
{
    case WrongValue = 'wrong_value';
    case MissedRow = 'missed_row';
    case ExtraRow = 'extra_row';
    case WrongType = 'wrong_type';
    case SplitError = 'split_error';
    case SourceError = 'source_error';
    case UnitError = 'unit_error';
    case WrongProduct = 'wrong_product';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::WrongValue => 'Неверное значение',
            self::MissedRow => 'Пропущена позиция',
            self::ExtraRow => 'Лишняя позиция',
            self::WrongType => 'Неверный тип',
            self::SplitError => 'Ошибка разделения',
            self::SourceError => 'Ошибка источника',
            self::UnitError => 'Ошибка единицы измерения',
            self::WrongProduct => 'Не тот товар',
            self::Other => 'Другая причина',
        };
    }

    /**
     * Замечания по источнику, единице измерения и идентификации товара фиксируются
     * как версионированные замечания конкретного анализа и не создают общий синоним одним кликом.
     */
    public function forbidsReusableSynonym(): bool
    {
        return match ($this) {
            self::SourceError, self::UnitError, self::WrongProduct => true,
            default => false,
        };
    }
}
