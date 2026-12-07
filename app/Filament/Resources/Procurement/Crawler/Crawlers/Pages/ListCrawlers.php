<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Crawler\Crawlers\Pages;

use App\Filament\Resources\Procurement\Crawler\Crawlers\CrawlerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListCrawlers extends ListRecords
{
    protected static string $resource = CrawlerResource::class;

    public function getTitle(): string|Htmlable
    {
        return CrawlerResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Какие реестры обходить, как искать закупки и когда запускать сбор.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
