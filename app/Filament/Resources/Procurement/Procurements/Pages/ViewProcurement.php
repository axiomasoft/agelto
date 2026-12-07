<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Pages;

use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use Filament\Resources\Pages\ViewRecord;

class ViewProcurement extends ViewRecord
{
    protected static string $resource = ProcurementResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return 'О закупке';
    }
}
