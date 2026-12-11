<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;

/**
 * Почему архив документации отклонён при проверке или распаковке.
 *
 * Раньше любая `ArchiveValidationException` превращалась в `zip_bomb`, и опасный путь,
 * повреждённые метаданные или лишняя вложенность в отчётах выглядели как архивная бомба.
 */
enum ArchiveViolation: string implements ClassifiedFailure
{
    /** Лимиты числа записей, размера или коэффициента сжатия. */
    case ResourceLimit = 'resource_limit';

    /** Путь с `..`, абсолютный, пустой или с запрещённым сегментом; коллизия путей. */
    case UnsafePath = 'unsafe_path';

    /** Ссылка, устройство или иная запись, кроме файла и каталога. */
    case SpecialEntry = 'special_entry';

    /** Метаданные противоречат содержимому: отрицательные размеры, расхождение фактических байт. */
    case CorruptMetadata = 'corrupt_metadata';

    /** Превышена допустимая глубина вложенных архивов. */
    case NestingTooDeep = 'nesting_too_deep';

    public function node(): FailureNode
    {
        return FailureNode::Archive;
    }

    public function recovery(): FailureRecovery
    {
        return FailureRecovery::Permanent;
    }

    public function unprocessableReason(): UnprocessableReason
    {
        return match ($this) {
            self::ResourceLimit => UnprocessableReason::ZipBomb,
            self::UnsafePath, self::SpecialEntry, self::CorruptMetadata => UnprocessableReason::UnreadableFormat,
            self::NestingTooDeep => UnprocessableReason::ArchiveDepthExceeded,
        };
    }
}
