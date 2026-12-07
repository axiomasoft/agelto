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
        return 'Файлы для проверки анализа закупок. Для каждого образца можно задать ожидаемый тип и проверенные ответы.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
