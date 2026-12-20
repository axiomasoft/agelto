<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

/**
 * Стабильный SMALLINT-код типа события членства документа в пакете (`intel_package_membership_events`, S11 §3).
 */
enum MembershipEventKind: int
{
    case Added = 1;
    case Removed = 2;
    case HashChanged = 3;
    case Restored = 4;

    public function key(): string
    {
        return match ($this) {
            self::Added => 'added',
            self::Removed => 'removed',
            self::HashChanged => 'hash_changed',
            self::Restored => 'restored',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Added => 'Добавлен',
            self::Removed => 'Снят',
            self::HashChanged => 'Изменён хеш',
            self::Restored => 'Восстановлен',
        };
    }
}
