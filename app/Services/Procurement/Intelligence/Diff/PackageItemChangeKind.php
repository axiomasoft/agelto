<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Тип изменения позиции потребности/требования между двумя зафиксированными составами (05.4, S05).
 */
enum PackageItemChangeKind: string
{
    case Added = 'added';
    case Removed = 'removed';
    case ActorChanged = 'actor_changed';
    case UnitChanged = 'unit_changed';
    case QuantityChanged = 'quantity_changed';
    case FieldsChanged = 'fields_changed';
    case Split = 'split';
    case Merged = 'merged';
    case Reordered = 'reordered';
    case Unresolved = 'unresolved';
    case OperatorCorrection = 'operator_correction';

    public function label(): string
    {
        return match ($this) {
            self::Added => 'Добавлена позиция',
            self::Removed => 'Снята позиция',
            self::ActorChanged => 'Изменена сторона поставки',
            self::UnitChanged => 'Изменена единица измерения',
            self::QuantityChanged => 'Изменено количество',
            self::FieldsChanged => 'Изменены параметры позиции',
            self::Split => 'Разделение позиции',
            self::Merged => 'Объединение позиций',
            self::Reordered => 'Перестановка строк',
            self::Unresolved => 'Не удалось сопоставить (неполное покрытие)',
            self::OperatorCorrection => 'Корректировка разметки без изменения исходника',
        };
    }
}
