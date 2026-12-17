<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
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

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unparsedAnalyses')
                ->label('Нераспарсенные анализы')
                ->color('warning')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->authorize(fn (): bool => AnalysisResource::canViewAny())
                ->visible(fn (): bool => AnalysisResource::canViewAny())
                ->url(fn (): string => AnalysisResource::getUrl('index', [
                    'filters' => ['problematic' => ['isActive' => true]],
                ])),
            Action::make('unparsedDocuments')
                ->label('Нераспарсенные документы')
                ->color('gray')
                ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                ->authorize(fn (): bool => DocumentResource::canViewAny())
                ->visible(fn (): bool => DocumentResource::canViewAny())
                ->url(fn (): string => DocumentResource::getUrl('index', [
                    'filters' => ['problematic' => ['isActive' => true]],
                ])),
        ];
    }
}
