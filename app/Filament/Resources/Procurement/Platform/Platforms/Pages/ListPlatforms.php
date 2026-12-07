<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Platforms\Pages;

use App\Filament\Resources\Procurement\Platform\Platforms\PlatformResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListPlatforms extends ListRecords
{
    protected static string $resource = PlatformResource::class;

    public function getTitle(): string|Htmlable
    {
        return PlatformResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Электронные площадки, с которых Agelto получает закупки.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
