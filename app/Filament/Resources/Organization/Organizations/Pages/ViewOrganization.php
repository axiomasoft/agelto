<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations\Pages;

use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

final class ViewOrganization extends ViewRecord
{
    protected static string $resource = OrganizationResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getBreadcrumb(): string
    {
        $title = $this->getRecordTitle();

        return Str::limit($title instanceof Htmlable ? strip_tags($title->toHtml()) : $title, 60);
    }
}
