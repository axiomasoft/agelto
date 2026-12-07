<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Fixtures\Pages;

use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListFixtures extends ListRecords
{
    protected static string $resource = FixtureResource::class;

    public function getTitle(): string|Htmlable
    {
        return FixtureResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Набор эталонных файлов для настройки промптов и проверки качества разбора смет.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
