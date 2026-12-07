<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Registries\Pages;

use App\Filament\Resources\Procurement\Platform\Registries\RegistryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListRegistries extends ListRecords
{
    protected static string $resource = RegistryResource::class;

    public function getTitle(): string|Htmlable
    {
        return RegistryResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Источники закупок внутри площадок, например реестры по 44-ФЗ и 223-ФЗ.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
