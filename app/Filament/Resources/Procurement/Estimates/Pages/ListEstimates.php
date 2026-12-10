<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

class ListEstimates extends ListRecords
{
    protected static string $resource = EstimateResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string|Htmlable
    {
        return EstimateResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Сметы, извлечённые из документов закупок. По умолчанию показаны основные варианты.';
    }
}
