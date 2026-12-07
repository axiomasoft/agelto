<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Runs\Pages;

use App\Filament\Resources\Procurement\Process\Runs\ProcessRunResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListProcessRuns extends ListRecords
{
    protected static string $resource = ProcessRunResource::class;

    public function getTitle(): string|Htmlable
    {
        return ProcessRunResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Запуски сбора и обработки с итогами обязательных задач.';
    }
}
