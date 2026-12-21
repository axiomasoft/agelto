<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Тип изменения документа между двумя зафиксированными составами пакета (05.4, D05).
 */
enum PackageDocumentChangeKind: string
{
    case Added = 'added';
    case Removed = 'removed';
    case VersionChanged = 'version_changed';
    case Restored = 'restored';
    case RevertedRoundTrip = 'reverted_round_trip';
    case NewVersionWithoutRevision = 'new_version_without_revision';

    public function label(): string
    {
        return match ($this) {
            self::Added => 'Добавлен документ',
            self::Removed => 'Снят документ',
            self::VersionChanged => 'Обновлена версия документа',
            self::Restored => 'Восстановлен документ',
            self::RevertedRoundTrip => 'Возврат версии (A → B → A)',
            self::NewVersionWithoutRevision => 'Новая версия без смены редакции извещения',
        };
    }
}
