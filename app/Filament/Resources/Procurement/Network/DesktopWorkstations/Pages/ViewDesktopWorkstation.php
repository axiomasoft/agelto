<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages;

use App\Filament\Resources\Procurement\Network\DesktopWorkstations\DesktopWorkstationResource;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Models\Procurement\Network\DesktopWorkstation;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

final class ViewDesktopWorkstation extends ViewRecord
{
    protected static string $resource = DesktopWorkstationResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Сведения о браузерном узле')
                ->columns(3)
                ->schema([
                    TextEntry::make('id')
                        ->label('ID узла')
                        ->copyable(),
                    TextEntry::make('name')
                        ->label('Имя узла'),
                    TextEntry::make('route_profile_key')
                        ->label('Профиль маршрутов')
                        ->badge()
                        ->color('info')
                        ->placeholder('Ручная привязка'),
                    TextEntry::make('enabled')
                        ->label('Статус')
                        ->badge()
                        ->formatStateUsing(static fn (mixed $state): string => (bool) $state ? 'Активен' : 'Отключён')
                        ->color(static fn (mixed $state): string => (bool) $state ? 'success' : 'danger'),
                    TextEntry::make('last_seen_at')
                        ->label('Последняя связь')
                        ->dateTime()
                        ->placeholder('Не подключался'),
                    TextEntry::make('bindings_count')
                        ->label('Привязано профилей')
                        ->state(static fn (DesktopWorkstation $record): int => $record->bindings_count ?? $record->bindings()->count())
                        ->numeric(),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('startAllProfiles')
                ->label('Запустить все профили')
                ->icon(Heroicon::OutlinedPlay)
                ->color('success')
                ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                ->action(function (): void {
                    $this->updateAllProfilesDesiredRunning(true, 'Команда запуска отправлена');
                }),
            Action::make('stopAllProfiles')
                ->label('Остановить все профили')
                ->icon(Heroicon::OutlinedStop)
                ->color('warning')
                ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                ->requiresConfirmation()
                ->action(function (): void {
                    $this->updateAllProfilesDesiredRunning(false, 'Команда остановки отправлена');
                }),
            Action::make('releaseAllProfiles')
                ->label('Отпустить управление')
                ->icon(Heroicon::OutlinedHandRaised)
                ->color('gray')
                ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                ->action(function (): void {
                    $this->updateAllProfilesDesiredRunning(null, 'Профили переведены в ручной режим');
                }),
            Action::make('setAllProfilesDriver')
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
                ->action(function (array $data): void {
                    DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                    $workstation = $this->workstationRecord();
                    $driverKind = is_string($data['driver_kind'] ?? null) ? $data['driver_kind'] : '';
                    try {
                        $result = app(DesktopWorkstationSyncService::class)->setProfileDriverKind($workstation->id, $driverKind);
                        $count = count($result['updated_profiles']);
                        $label = DesktopWorkstationResource::driverKindLabel($result['driver_kind']);
                        Notification::make()
                            ->title('Драйвер профилей обновлён')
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
            Action::make('enable')
                ->label('Включить')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                ->visible(fn (): bool => ! $this->workstationRecord()->enabled)
                ->action(function (): void {
                    DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                    $workstation = $this->workstationRecord();
                    try {
                        app(DesktopWorkstationSyncService::class)->enableWorkstation($workstation->id);
                        $workstation->refresh();
                        Notification::make()
                            ->title("Узел «{$workstation->name}» включён")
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
                ->visible(fn (): bool => $this->workstationRecord()->enabled)
                ->requiresConfirmation()
                ->modalDescription('Отключённый узел перестанет проходить аутентификацию и получать задания до повторного включения.')
                ->action(function (): void {
                    DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                    $workstation = $this->workstationRecord();
                    try {
                        app(DesktopWorkstationSyncService::class)->disableWorkstation($workstation->id);
                        $workstation->refresh();
                        Notification::make()
                            ->title("Узел «{$workstation->name}» отключён")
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
                ->action(function (): void {
                    DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                    $workstation = $this->workstationRecord();
                    try {
                        $rotated = app(DesktopWorkstationSyncService::class)->rotateWorkstationToken($workstation->id);
                        Notification::make()
                            ->title("Токен узла «{$workstation->name}» обновлён")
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
        ];
    }

    private function updateAllProfilesDesiredRunning(?bool $desiredRunning, string $successTitle): void
    {
        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
        $workstation = $this->workstationRecord();
        try {
            $result = app(DesktopWorkstationSyncService::class)->setProfilesDesiredRunning($workstation->id, $desiredRunning);
            $count = count($result['updated_profiles']);
            Notification::make()
                ->title($successTitle)
                ->body("Обновлено профилей: {$count}.")
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $e) {
            Notification::make()
                ->title('Не удалось обновить состояние профилей')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function workstationRecord(): DesktopWorkstation
    {
        $record = $this->getRecord();
        assert($record instanceof DesktopWorkstation);

        return $record;
    }
}
