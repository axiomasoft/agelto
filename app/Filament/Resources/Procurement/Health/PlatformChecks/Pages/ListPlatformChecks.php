<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Health\PlatformChecks\Pages;

use App\Filament\Resources\Procurement\Health\PlatformChecks\PlatformCheckResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListPlatformChecks extends ListRecords
{
    protected static string $resource = PlatformCheckResource::class;

    public function getTitle(): string|Htmlable
    {
        return PlatformCheckResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Результаты проверок поиска, чтения карточек и данных о сметах на площадках.';
    }
}
