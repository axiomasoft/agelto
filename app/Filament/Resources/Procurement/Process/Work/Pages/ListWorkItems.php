<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Work\Pages;

use App\Filament\Resources\Procurement\Process\Work\WorkItemResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListWorkItems extends ListRecords
{
    protected static string $resource = WorkItemResource::class;

    public function getTitle(): string|Htmlable
    {
        return WorkItemResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Отдельные задачи сбора и обработки, включая ожидающие повтора.';
    }
}
