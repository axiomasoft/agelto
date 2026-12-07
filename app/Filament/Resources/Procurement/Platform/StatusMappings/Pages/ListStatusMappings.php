<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\StatusMappings\Pages;

use App\Filament\Resources\Procurement\Platform\StatusMappings\StatusMappingResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListStatusMappings extends ListRecords
{
    protected static string $resource = StatusMappingResource::class;

    public function getTitle(): string|Htmlable
    {
        return StatusMappingResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Как статусы площадок переводятся в единые статусы реестра закупок.';
    }
}
