<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\OperationLogs\Pages;

use App\Filament\Resources\Procurement\OperationLogs\OperationLogResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListOperationLogs extends ListRecords
{
    protected static string $resource = OperationLogResource::class;

    public function getTitle(): string|Htmlable
    {
        return OperationLogResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'История изменений задач, запусков и настроек обработки.';
    }
}
