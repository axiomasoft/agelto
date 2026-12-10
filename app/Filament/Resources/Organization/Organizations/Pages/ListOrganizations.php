<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations\Pages;

use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

final class ListOrganizations extends ListRecords
{
    protected static string $resource = OrganizationResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string|Htmlable
    {
        return OrganizationResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Организации, участвующие в доступных закупках. Поиск по названию, ИНН, КПП или ОГРН.';
    }
}
