<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages;

use App\Filament\Resources\Procurement\Network\DesktopWorkstations\DesktopWorkstationResource;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

final class ListDesktopWorkstations extends ListRecords
{
    protected static string $resource = DesktopWorkstationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('registerWorkstation')
                ->label('Зарегистрировать узел')
                ->icon(Heroicon::OutlinedPlus)
                ->color('primary')
                ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Create))
                ->schema([
                    TextInput::make('name')
                        ->label('Имя узла')
                        ->required()
                        ->maxLength(128)
                        ->placeholder('например: office-linux-01'),
                    Select::make('route_profile_key')
                        ->label('Профиль маршрутов Proxyma')
                        ->options(static fn (): array => DesktopWorkstationResource::activeRouteProfileOptions())
                        ->searchable()
                        ->nullable()
                        ->placeholder('Ручная привязка')
                        ->helperText('Необязательно. При указании профиля маршрутов прокси-профили синхронизируются автоматически.'),
                ])
                ->action(static function (array $data): void {
                    DesktopWorkstationResource::authorizePermission(ProxyPermission::Create);

                    $name = is_string($data['name'] ?? null) ? $data['name'] : '';
                    $routeProfileKey = is_string($data['route_profile_key'] ?? null) && trim($data['route_profile_key']) !== ''
                        ? trim($data['route_profile_key'])
                        : null;

                    try {
                        $created = app(DesktopWorkstationSyncService::class)->registerWorkstation($name, $routeProfileKey);
                        Notification::make()
                            ->title("Браузерный узел «{$created['name']}» зарегистрирован")
                            ->body("ID узла: {$created['workstation_id']}\nТокен (показывается один раз): {$created['token']}")
                            ->success()
                            ->persistent()
                            ->send();
                    } catch (UniqueConstraintViolationException) {
                        Notification::make()
                            ->title('Узел с таким именем уже существует')
                            ->danger()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $e) {
                        Notification::make()
                            ->title('Не удалось зарегистрировать узел')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
