<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

/** Kind of a control authority row; equals the `prc_control_scopes.scope_kind` CHECK. */
enum ScopeKind: string
{
    case System = 'system';
    case Acquisition = 'acquisition';
    case Documents = 'documents';
    case Platform = 'platform';
    case Provider = 'provider';
    case Cohort = 'cohort';
    case Stage = 'stage';

    public function label(): string
    {
        return match ($this) {
            self::System => 'Вся система',
            self::Acquisition => 'Сбор закупок',
            self::Documents => 'Обработка документов',
            self::Platform => 'Площадка',
            self::Provider => 'Провайдер',
            self::Cohort => 'Группа задач',
            self::Stage => 'Этап обработки',
        };
    }
}
