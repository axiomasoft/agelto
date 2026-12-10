<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Network\DesktopWorkstations\Tables;

use App\Filament\Resources\Procurement\Network\DesktopWorkstations\DesktopWorkstationResource;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Models\Procurement\Network\DesktopWorkstation;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use InvalidArgumentException;

final class DesktopWorkstationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Узел')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('route_profile_key')
                    ->label('Профиль маршрутов')
                    ->badge()
                    ->color('info')
                    ->placeholder('Ручная привязка')
                    ->sortable(),
                TextColumn::make('enabled')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(static fn (mixed $state): string => (bool) $state ? 'Активен' : 'Отключён')
                    ->color(static fn (mixed $state): string => (bool) $state ? 'success' : 'danger')
                    ->sortable(),
                TextColumn::make('bindings_count')
                    ->label('Профилей')
                    ->counts('bindings')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('last_seen_at')
                    ->label('Последняя связь')
                    ->dateTime()
                    ->placeholder('Не подключался')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                TernaryFilter::make('enabled')
                    ->label('Статус')
                    ->trueLabel('Активные')
                    ->falseLabel('Отключённые'),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('enable')
                    ->label('Включить')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopWorkstation $record): bool => ! $record->enabled)
                    ->action(static function (DesktopWorkstation $record): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        try {
                            app(DesktopWorkstationSyncService::class)->enableWorkstation($record->id);
                            Notification::make()
                                ->title("Узел «{$record->name}» включён")
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось включить узел')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('disable')
                    ->label('Отключить')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopWorkstation $record): bool => $record->enabled)
                    ->requiresConfirmation()
                    ->modalDescription('Отключённый узел перестанет проходить аутентификацию и получать задания до повторного включения.')
                    ->action(static function (DesktopWorkstation $record): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        try {
                            app(DesktopWorkstationSyncService::class)->disableWorkstation($record->id);
                            Notification::make()
                                ->title("Узел «{$record->name}» отключён")
                                ->warning()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось отключить узел')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('rotateToken')
                    ->label('Ротировать токен')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('warning')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->requiresConfirmation()
                    ->modalDescription('Текущий bearer-токен узла станет недействительным сразу после ротации. Новый токен будет показан один раз.')
                    ->action(static function (DesktopWorkstation $record): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        try {
                            $rotated = app(DesktopWorkstationSyncService::class)->rotateWorkstationToken($record->id);
                            Notification::make()
                                ->title("Токен узла «{$record->name}» обновлён")
                                ->body("ID узла: {$rotated['workstation_id']}\nНовый токен (показывается один раз): {$rotated['token']}")
                                ->warning()
                                ->persistent()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось ротировать токен')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('setDriver')
                    ->label('Сменить драйвер всех профилей')
                    ->icon(Heroicon::OutlinedCpuChip)
                    ->color('info')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->schema([
                        Select::make('driver_kind')
                            ->label('Драйвер браузера')
                            ->options(DesktopWorkstationResource::driverKindOptions())
                            ->default(DesktopWorkstationSyncService::DEFAULT_DRIVER_KIND)
                            ->required(),
                    ])
                    ->action(static function (DesktopWorkstation $record, array $data): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        $driverKind = is_string($data['driver_kind'] ?? null) ? $data['driver_kind'] : '';
                        try {
                            $result = app(DesktopWorkstationSyncService::class)->setProfileDriverKind($record->id, $driverKind);
                            $count = count($result['updated_profiles']);
                            $label = DesktopWorkstationResource::driverKindLabel($result['driver_kind']);
                            Notification::make()
                                ->title("Драйвер узла «{$record->name}» изменён")
                                ->body("Установлен «{$label}» для профилей: {$count}.")
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось сменить драйвер')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->defaultSort('name');
    }
}
