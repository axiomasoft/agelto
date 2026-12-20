<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

/**
 * Четыре листа выгрузки ведомости потребности (05.1, phases/05-reconcile.md §3).
 */
enum DemandSheetBucket: string
{
    case Confirmed = 'confirmed';
    case NormativeResources = 'normative_resources';
    case NeedsClarification = 'needs_clarification';
    case Sources = 'sources';

    public function sheetTitle(): string
    {
        return match ($this) {
            self::Confirmed => 'Подтверждённое',
            self::NormativeResources => 'Нормативные ресурсы',
            self::NeedsClarification => 'Нужно уточнить',
            self::Sources => 'Источники',
        };
    }
}
