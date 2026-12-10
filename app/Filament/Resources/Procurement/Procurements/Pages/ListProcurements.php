<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Pages;

use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

class ListProcurements extends ListRecords
{
    protected static string $resource = ProcurementResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string|Htmlable
    {
        return ProcurementResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Закупки, найденные на площадках. В карточке доступны документы, сроки и история изменений.';
    }
}
