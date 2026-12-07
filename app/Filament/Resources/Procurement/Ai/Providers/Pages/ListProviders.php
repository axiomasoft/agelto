<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Providers\Pages;

use App\Filament\Resources\Procurement\Ai\Providers\ProviderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListProviders extends ListRecords
{
    protected static string $resource = ProviderResource::class;

    public function getTitle(): string|Htmlable
    {
        return ProviderResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Подключения к сервисам, которые предоставляют модели ИИ.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
