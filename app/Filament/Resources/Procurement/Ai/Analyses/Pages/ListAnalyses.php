<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Pages;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Process\Work\WorkItemResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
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

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unparsedDocuments')
                ->label('Нераспарсенные документы')
                ->color('gray')
                ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                ->authorize(fn (): bool => DocumentResource::canViewAny())
                ->visible(fn (): bool => DocumentResource::canViewAny())
                ->url(fn (): string => DocumentResource::getUrl('index', [
                    'filters' => ['problematic' => ['isActive' => true]],
                ])),
            Action::make('blockedWorkItems')
                ->label('Заблокированные задачи')
                ->color('gray')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->authorize(fn (): bool => WorkItemResource::canViewAny())
                ->visible(fn (): bool => WorkItemResource::canViewAny())
                ->url(fn (): string => WorkItemResource::getUrl('index', [
                    'filters' => ['state' => ['value' => WorkState::Blocked->value]],
                ])),
        ];
    }
}
