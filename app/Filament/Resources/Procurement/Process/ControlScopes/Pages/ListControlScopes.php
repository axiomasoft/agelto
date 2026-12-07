<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\ControlScopes\Pages;

use App\Filament\Resources\Procurement\Process\ControlScopes\ControlScopeResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

final class ListControlScopes extends ListRecords
{
    protected static string $resource = ControlScopeResource::class;

    public function getTitle(): string|Htmlable
    {
        return ControlScopeResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Приостановка и возобновление отдельных частей сбора и обработки.';
    }
}
