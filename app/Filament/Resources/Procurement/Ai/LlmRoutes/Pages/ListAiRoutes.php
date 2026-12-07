<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutes\Pages;

use App\Filament\Resources\Procurement\Ai\LlmRoutes\LlmRouteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListAiRoutes extends ListRecords
{
    protected static string $resource = LlmRouteResource::class;

    public function getTitle(): string|Htmlable
    {
        return LlmRouteResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Какая модель используется для каждого типа документа и задачи.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
