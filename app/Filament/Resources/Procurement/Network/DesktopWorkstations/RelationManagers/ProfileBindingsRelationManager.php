<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Network\DesktopWorkstations\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\DesktopWorkstationResource;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Models\Procurement\Network\DesktopProfileBinding;
use App\Models\Procurement\Network\DesktopWorkstation;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Привязки браузерных профилей узла (`prc_desktop_profile_bindings`) к маршрутам Proxyma.
 * Все мутации идут через {@see DesktopWorkstationSyncService}.
 */
final class ProfileBindingsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = DesktopWorkstationResource::class;

    protected static string $relationship = 'bindings';

    protected static ?string $title = 'Привязки профилей браузера';

    /** @var array<string, string>|null */
    private ?array $routeLabelsCache = null;

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('profile_name')
            ->defaultSort('profile_name')
            ->columns([
                TextColumn::make('profile_name')
                    ->label('Профиль')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('driver_kind')
                    ->label('Драйвер')
                    ->state(static fn (DesktopProfileBinding $record): string => $record->driverKind())
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => DesktopWorkstationResource::driverKindLabel($state))
                    ->color(static fn (string $state): string => DesktopWorkstationResource::driverKindColor($state)),
                TextColumn::make('route_id')
                    ->label('Маршрут Proxyma')
                    ->formatStateUsing(function (?string $state, DesktopProfileBinding $record): ?string {
                        if ($state === null) {
                            return $record->allowDirect() ? 'Direct (без прокси)' : null;
                        }

                        return $this->resolveRouteLabel($state);
                    })
                    ->placeholder('Не привязан / Direct')
                    ->tooltip(static fn (?string $state): ?string => $state),
                TextColumn::make('apply_status')
                    ->label('Статус синхронизации')
                    ->badge()
                    ->formatStateUsing(static fn (?string $state): string => match ($state) {
                        'applied' => 'Синхронизирован',
                        'pending_sync' => 'Ожидает синхронизации',
                        'pending_drain' => 'Отключение',
                        'blocked' => 'Заблокирован',
                        'browser_disconnected' => 'Браузер отключён',
                        'proxy_auth_failed' => 'Ошибка авторизации прокси',
                        'proxy_conflict' => 'Конфликт прокси',
                        'apply_failed' => 'Ошибка применения',
                        'unbound' => 'Отвязан',
                        default => $state ?? '—',
                    })
                    ->color(static fn (?string $state): string => match ($state) {
                        'applied' => 'success',
                        'pending_sync', 'pending_drain' => 'warning',
                        'blocked', 'browser_disconnected', 'proxy_auth_failed', 'proxy_conflict', 'apply_failed' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('desired_running')
                    ->label('Запуск')
                    ->state(static fn (DesktopProfileBinding $record): string => match ($record->desiredRunning()) {
                        true => 'start',
                        false => 'stop',
                        null => 'auto',
                    })
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => match ($state) {
                        'start' => 'Старт',
                        'stop' => 'Стоп',
                        default => 'Авто',
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        'start' => 'success',
                        'stop' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('desired_generation')
                    ->label('Желаемая ревизия')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('applied_generation')
                    ->label('Применённая ревизия')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('apply_error')
                    ->label('Ошибка')
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(static fn (?string $state): ?string => $state)
                    ->visibleFrom('md'),
            ])
            ->headerActions([
                Action::make('bindProfile')
                    ->label('Привязать профиль к прокси')
                    ->icon(Heroicon::OutlinedLink)
                    ->color('primary')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->schema([
                        TextInput::make('profile_name')
                            ->label('Имя профиля браузера')
                            ->required()
                            ->maxLength(48)
                            ->regex('/^[a-z0-9-]{1,48}$/')
                            ->placeholder('например: pxm-main-01'),
                        Select::make('driver_kind')
                            ->label('Драйвер браузера')
                            ->options(DesktopWorkstationResource::driverKindOptions())
                            ->default(DesktopWorkstationSyncService::DEFAULT_DRIVER_KIND)
                            ->required(),
                        Toggle::make('allow_direct')
                            ->label('Разрешить прямой выход (Direct без прокси)')
                            ->default(false)
                            ->live(),
                        Select::make('route_id')
                            ->label('Свободный маршрут Proxyma')
                            ->options(fn (): array => $this->availableRouteOptions())
                            ->searchable()
                            ->nullable()
                            ->required(static fn (Get $get): bool => ! (bool) $get('allow_direct'))
                            ->disabled(static fn (Get $get): bool => (bool) $get('allow_direct'))
                            ->helperText('Доступны активные маршруты Proxyma, не занятые другими профилями этого узла.'),
                    ])
                    ->action(function (array $data): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        $owner = $this->ownerWorkstation();

                        $profileName = is_string($data['profile_name'] ?? null) ? trim($data['profile_name']) : '';
                        $driverKind = is_string($data['driver_kind'] ?? null)
                            ? $data['driver_kind']
                            : DesktopWorkstationSyncService::DEFAULT_DRIVER_KIND;
                        $allowDirect = (bool) ($data['allow_direct'] ?? false);
                        $routeId = ! $allowDirect && is_string($data['route_id'] ?? null) && $data['route_id'] !== ''
                            ? $data['route_id']
                            : null;

                        $metadata = ['driver_kind' => $driverKind];
                        if ($allowDirect) {
                            $metadata['allow_direct'] = true;
                        }

                        try {
                            app(DesktopWorkstationSyncService::class)->bindProfile(
                                workstationId: $owner->id,
                                profileName: $profileName,
                                routeId: $routeId,
                                platformCode: DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE,
                                metadata: $metadata,
                            );
                            $this->routeLabelsCache = null;

                            Notification::make()
                                ->title("Профиль «{$profileName}» привязан")
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось привязать профиль')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->recordActions([
                Action::make('setDriver')
                    ->label('Сменить драйвер')
                    ->icon(Heroicon::OutlinedCpuChip)
                    ->color('info')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->fillForm(static fn (DesktopProfileBinding $record): array => [
                        'driver_kind' => $record->driverKind(),
                    ])
                    ->schema([
                        Select::make('driver_kind')
                            ->label('Драйвер браузера')
                            ->options(DesktopWorkstationResource::driverKindOptions())
                            ->required(),
                    ])
                    ->action(function (DesktopProfileBinding $record, array $data): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        $owner = $this->ownerWorkstation();
                        $driverKind = is_string($data['driver_kind'] ?? null) ? $data['driver_kind'] : '';
                        try {
                            $result = app(DesktopWorkstationSyncService::class)->setProfileDriverKind(
                                $owner->id,
                                $driverKind,
                                $record->profile_name,
                            );
                            $label = DesktopWorkstationResource::driverKindLabel($result['driver_kind']);
                            Notification::make()
                                ->title("Драйвер профиля «{$record->profile_name}» изменён")
                                ->body("Новый драйвер: {$label}.")
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось сменить драйвер профиля')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('startProfile')
                    ->label('Старт')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('success')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopProfileBinding $record): bool => $record->desiredRunning() !== true)
                    ->action(function (DesktopProfileBinding $record): void {
                        $this->setBindingDesiredRunning($record, true, "Запуск профиля «{$record->profile_name}» запрошен");
                    }),
                Action::make('stopProfile')
                    ->label('Стоп')
                    ->icon(Heroicon::OutlinedStop)
                    ->color('warning')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopProfileBinding $record): bool => $record->desiredRunning() !== false)
                    ->action(function (DesktopProfileBinding $record): void {
                        $this->setBindingDesiredRunning($record, false, "Остановка профиля «{$record->profile_name}» запрошена");
                    }),
                Action::make('releaseProfile')
                    ->label('Снять управление')
                    ->icon(Heroicon::OutlinedHandRaised)
                    ->color('gray')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopProfileBinding $record): bool => $record->desiredRunning() !== null)
                    ->action(function (DesktopProfileBinding $record): void {
                        $this->setBindingDesiredRunning($record, null, "Профиль «{$record->profile_name}» переведён в авторежим");
                    }),
                Action::make('unbindProfile')
                    ->label('Отвязать прокси')
                    ->icon(Heroicon::OutlinedLinkSlash)
                    ->color('danger')
                    ->authorize(static fn (): bool => DesktopWorkstationResource::canPerform(ProxyPermission::Update))
                    ->visible(static fn (DesktopProfileBinding $record): bool => $record->route_id !== null)
                    ->requiresConfirmation()
                    ->modalDescription('Маршрут Proxyma будет отвязан от профиля; до новой привязки профиль перейдёт в fail-closed (если не включён allow_direct).')
                    ->action(function (DesktopProfileBinding $record): void {
                        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
                        $owner = $this->ownerWorkstation();
                        try {
                            app(DesktopWorkstationSyncService::class)->bindProfile($owner->id, $record->profile_name, null);
                            $this->routeLabelsCache = null;

                            Notification::make()
                                ->title("Прокси отвязан от профиля «{$record->profile_name}»")
                                ->warning()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Не удалось отвязать прокси')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ]);
    }

    private function setBindingDesiredRunning(DesktopProfileBinding $record, ?bool $desiredRunning, string $successTitle): void
    {
        DesktopWorkstationResource::authorizePermission(ProxyPermission::Update);
        $owner = $this->ownerWorkstation();
        try {
            app(DesktopWorkstationSyncService::class)->setProfilesDesiredRunning($owner->id, $desiredRunning, $record->profile_name);
            Notification::make()
                ->title($successTitle)
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $e) {
            Notification::make()
                ->title('Не удалось обновить состояние профиля')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function resolveRouteLabel(string $routeId): string
    {
        if ($this->routeLabelsCache === null) {
            $this->routeLabelsCache = $this->loadOwnerRouteLabels();
        }

        return $this->routeLabelsCache[$routeId] ?? $routeId;
    }

    /** @return array<string, string> */
    private function loadOwnerRouteLabels(): array
    {
        $owner = $this->getOwnerRecord();
        if (! $owner instanceof DesktopWorkstation) {
            return [];
        }

        $routeIds = DB::table('prc_desktop_profile_bindings')
            ->where('workstation_id', $owner->id)
            ->whereNotNull('route_id')
            ->distinct()
            ->pluck('route_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();

        if ($routeIds === []) {
            return [];
        }

        $tables = PackageSchema::tables();
        $rows = DB::table($tables['routes'].' as r')
            ->leftJoin($tables['endpoints'].' as e', static function (JoinClause $join): void {
                $join->on('e.id', '=', 'r.endpoint_id')
                    ->on('e.tenant_key', '=', 'r.tenant_key');
            })
            ->where('r.tenant_key', TenantKey::SYSTEM)
            ->whereIn('r.id', $routeIds)
            ->get(['r.id', 'r.route_key', 'r.kind', 'e.protocol', 'e.host', 'e.port']);

        $labels = [];
        foreach ($rows as $row) {
            $id = is_string($row->id ?? null) ? $row->id : null;
            if ($id === null) {
                continue;
            }

            $labels[$id] = self::formatRouteRow($row, $id);
        }

        return $labels;
    }

    /** @return array<string, string> */
    private function availableRouteOptions(): array
    {
        $owner = $this->getOwnerRecord();
        if (! $owner instanceof DesktopWorkstation) {
            return [];
        }

        $usedRouteIds = DB::table('prc_desktop_profile_bindings')
            ->where('workstation_id', $owner->id)
            ->whereNotNull('route_id')
            ->pluck('route_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();

        $tables = PackageSchema::tables();
        $query = DB::table($tables['routes'].' as r')
            ->leftJoin($tables['endpoints'].' as e', static function (JoinClause $join): void {
                $join->on('e.id', '=', 'r.endpoint_id')
                    ->on('e.tenant_key', '=', 'r.tenant_key');
            })
            ->where('r.tenant_key', TenantKey::SYSTEM)
            ->whereNull('r.retired_at')
            ->where('r.enabled', true)
            ->where('r.kind', RouteKind::Proxy->value)
            ->whereNull('e.retired_at')
            ->orderBy('r.route_key');

        if ($usedRouteIds !== []) {
            $query->whereNotIn('r.id', $usedRouteIds);
        }

        $options = [];
        foreach ($query->get(['r.id', 'r.route_key', 'r.kind', 'e.protocol', 'e.host', 'e.port']) as $row) {
            $id = is_string($row->id ?? null) ? $row->id : null;
            if ($id === null) {
                continue;
            }

            $options[$id] = self::formatRouteRow($row, $id);
        }

        return $options;
    }

    private static function formatRouteRow(\stdClass $row, string $fallbackId): string
    {
        $routeKey = is_string($row->route_key ?? null) && $row->route_key !== ''
            ? $row->route_key
            : $fallbackId;

        $host = is_string($row->host ?? null) && $row->host !== '' ? $row->host : null;
        $port = is_numeric($row->port ?? null) ? (int) $row->port : null;
        $protocol = is_string($row->protocol ?? null) && $row->protocol !== '' ? $row->protocol : null;

        if ($host !== null && $port !== null) {
            $endpoint = $protocol !== null ? "{$protocol}://{$host}:{$port}" : "{$host}:{$port}";

            return "{$routeKey} ({$endpoint})";
        }

        return $routeKey;
    }

    private function ownerWorkstation(): DesktopWorkstation
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof DesktopWorkstation);

        return $owner;
    }
}
