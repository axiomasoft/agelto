<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Incidents\Pages;

use App\Filament\Resources\Procurement\Process\Incidents\IncidentResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListIncidents extends ListRecords
{
    protected static string $resource = IncidentResource::class;

    public function getTitle(): string|Htmlable
    {
        return IncidentResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Ошибки обработки, которые требуют внимания оператора.';
    }
}
