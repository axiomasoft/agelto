<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Pages;

use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListAnalyses extends ListRecords
{
    protected static string $resource = AnalysisResource::class;

    public function getTitle(): string|Htmlable
    {
        return AnalysisResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Как система определила тип документа, какие данные извлекла и что требует проверки.';
    }
}
