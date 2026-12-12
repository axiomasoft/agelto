<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use BrowseHub\Filament\Widgets\WorkstationsOverviewWidget;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Widgets\WidgetConfiguration;
use Override;

final class Dashboard extends BaseDashboard
{
    use AuthorizesPage;

    protected static ?string $azguardKey = 'dashboard';

    protected static ?int $navigationSort = -100;

    protected static ?string $navigationLabel = 'Обзор';

    #[Override]
    #[Unexposed]
    public function getWidgets(): array
    {
        return array_values(array_filter(parent::getWidgets(), fn (string|WidgetConfiguration $widget): bool => $this->normalizeWidgetClass($widget) !== WorkstationsOverviewWidget::class || WorkstationResource::canViewAny()));
    }
}
