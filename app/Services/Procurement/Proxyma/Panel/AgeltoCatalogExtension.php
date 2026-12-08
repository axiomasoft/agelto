<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Override;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Filament\Contracts\CatalogExtension;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Расширение каталогов Proxyma для Agelto:
 * - показывает использование узлов в маршрутах и привязки к профилям браузера;
 * - позволяет редактировать привязку браузерного профиля и JSON-метаданные прямо в форме маршрута;
 * - синхронизирует изменения с DesktopWorkstationSyncService.
 */
final readonly class AgeltoCatalogExtension implements CatalogExtension
{
    public function __construct(
        private DesktopWorkstationSyncService $workstationSync,
    ) {}

    #[Override]
    public function extraTableColumns(string $kind): array
    {
        if ($kind === 'endpoint') {
            return [
                TextColumn::make('agelto_routes')
                    ->label('Маршруты')
                    ->placeholder('Не привязан')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('agelto_browser_profiles')
                    ->label('Профили браузера')
                    ->placeholder('—')
                    ->badge()
                    ->color('info'),
            ];
        }

        if ($kind === 'route') {
            return [
                TextColumn::make('agelto_browser_profile')
                    ->label('Профиль браузера')
                    ->placeholder('Не привязан')
                    ->description(static fn (array $record): ?string => is_string($record['agelto_workstation_name'] ?? null)
                        ? 'Станция: '.$record['agelto_workstation_name']
                        : null),
                TextColumn::make('agelto_sync_status')
                    ->label('Синхронизация')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(static fn (?string $state): ?string => match ($state) {
                        'applied' => 'Синхронизирован',
                        'pending_sync' => 'Ожидает синхронизации',
                        'pending_drain' => 'Отключение',
                        'blocked' => 'Заблокирован',
                        'unbound' => 'Отвязан',
                        'apply_failed', 'proxy_auth_failed', 'proxy_conflict' => 'Ошибка ('.$state.')',
                        default => $state,
                    })
                    ->color(static fn (?string $state): string => match ($state) {
                        'applied' => 'success',
                        'pending_sync', 'pending_drain' => 'warning',
                        'blocked', 'apply_failed', 'proxy_auth_failed', 'proxy_conflict' => 'danger',
                        default => 'gray',
                    }),
            ];
        }

        return [];
    }

    #[Override]
    public function extraFormComponents(string $kind): array
    {
        if ($kind !== 'route' || ! self::hasDesktopBindingsTables()) {
            return [];
        }

        return [
            Section::make('Привязка к профилю браузера')
                ->description('Опциональная синхронизация этого маршрута с браузерным профилем рабочей станции и динамическими JSON-метаданными.')
                ->collapsible()
                ->collapsed(fn (Get $get): bool => blank($get('browser_profile_name')))
                ->schema([
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        Select::make('browser_workstation_id')
                            ->label('Рабочая станция')
                            ->searchable()
                            ->options(fn (): array => DB::table('prc_desktop_workstations')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->helperText('Станция, на которой запущен браузерный профиль.'),
                        TextInput::make('browser_profile_name')
                            ->label('Имя профиля браузера')
                            ->placeholder('например: pxm-main-01')
                            ->maxLength(128)
                            ->helperText('При сохранении автоматически обновит или создаст привязку профиля.'),
                        TextInput::make('browser_platform_code')
                            ->label('Код площадки')
                            ->default(DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE)
                            ->maxLength(32)
                            ->regex('/^[a-z0-9_-]{1,32}$/'),
                    ]),
                    KeyValue::make('browser_metadata')
                        ->label('Метаданные профиля (JSON)')
                        ->keyLabel('Ключ')
                        ->valueLabel('Значение')
                        ->addActionLabel('Добавить параметр')
                        ->helperText('Произвольные пары ключ-значение, сохраняемые в JSON-поле metadata привязки профиля браузера.'),
                ]),
        ];
    }

    #[Override]
    public function extraRowData(string $kind, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $tables = PackageSchema::tables();

        if ($kind === 'endpoint') {
            $routes = DB::table($tables['routes'])
                ->where('tenant_key', TenantKey::SYSTEM)
                ->whereNull('retired_at')
                ->whereIn('endpoint_id', $recordIds)
                ->get(['id', 'endpoint_id', 'route_key']);

            $routeIds = $routes->pluck('id')->filter(static fn (mixed $id): bool => is_string($id))->values()->all();
            $bindingsByRoute = ($routeIds === [] || ! self::hasDesktopBindingsTables())
                ? collect()
                : DB::table('prc_desktop_profile_bindings')
                    ->whereIn('route_id', $routeIds)
                    ->get(['route_id', 'profile_name', 'apply_status'])
                    ->groupBy('route_id');

            $result = [];
            foreach ($routes->groupBy('endpoint_id') as $endpointId => $endpointRoutes) {
                $routeKeys = $endpointRoutes->pluck('route_key')->filter(static fn (mixed $key): bool => is_string($key))->values()->all();
                $profiles = [];
                foreach ($endpointRoutes as $route) {
                    if (! isset($route->id) || (! is_string($route->id) && ! is_int($route->id))) {
                        continue;
                    }
                    $routeBindings = $bindingsByRoute->get($route->id, collect());
                    if (! is_iterable($routeBindings)) {
                        continue;
                    }
                    foreach ($routeBindings as $binding) {
                        if (is_object($binding) && isset($binding->profile_name) && is_string($binding->profile_name)) {
                            $profiles[] = $binding->profile_name;
                        }
                    }
                }
                $result[(string) $endpointId] = [
                    'agelto_routes' => $routeKeys !== [] ? implode(', ', $routeKeys) : null,
                    'agelto_browser_profiles' => $profiles !== [] ? implode(', ', array_unique($profiles)) : null,
                ];
            }

            return $result;
        }

        if ($kind === 'route') {
            if (! self::hasDesktopBindingsTables()) {
                return [];
            }

            $rows = DB::table('prc_desktop_profile_bindings as b')
                ->join('prc_desktop_workstations as w', 'w.id', '=', 'b.workstation_id')
                ->whereIn('b.route_id', $recordIds)
                ->get(['b.route_id', 'b.profile_name', 'b.apply_status', 'w.name as workstation_name']);

            $result = [];
            foreach ($rows as $row) {
                $routeId = is_string($row->route_id) || is_int($row->route_id) ? (string) $row->route_id : '';
                $profileName = is_string($row->profile_name) ? $row->profile_name : '';
                $workstationName = is_string($row->workstation_name) ? $row->workstation_name : '';
                $applyStatus = is_string($row->apply_status) ? $row->apply_status : '';
                $result[$routeId] = [
                    'agelto_browser_profile' => $profileName,
                    'agelto_workstation_name' => $workstationName,
                    'agelto_sync_status' => $applyStatus,
                ];
            }

            return $result;
        }

        return [];
    }

    #[Override]
    public function defaultFormData(string $kind): array
    {
        if ($kind !== 'route') {
            return [];
        }

        return [
            'browser_workstation_id' => null,
            'browser_profile_name' => null,
            'browser_platform_code' => DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE,
            'browser_metadata' => [],
        ];
    }

    #[Override]
    public function hydrateFormData(string $kind, string $recordId): array
    {
        if ($kind !== 'route' || ! self::hasDesktopBindingsTables()) {
            return $this->defaultFormData($kind);
        }

        $binding = DB::table('prc_desktop_profile_bindings')
            ->where('route_id', $recordId)
            ->first(['workstation_id', 'profile_name', 'platform_code', 'metadata']);

        if ($binding === null) {
            return $this->defaultFormData('route');
        }

        $metadata = [];
        if (is_string($binding->metadata) && $binding->metadata !== '') {
            $decoded = json_decode($binding->metadata, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    $metadata[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        return [
            'browser_workstation_id' => is_string($binding->workstation_id) ? $binding->workstation_id : null,
            'browser_profile_name' => is_string($binding->profile_name) ? $binding->profile_name : null,
            'browser_platform_code' => is_string($binding->platform_code) ? $binding->platform_code : DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE,
            'browser_metadata' => $metadata,
        ];
    }

    #[Override]
    public function afterSave(string $kind, Endpoint|Route|RouteProfile $entity, array $formData): void
    {
        if ($kind !== 'route' || ! $entity instanceof Route || ! self::hasDesktopBindingsTables()) {
            return;
        }

        $workstationId = is_string($formData['browser_workstation_id'] ?? null) ? trim($formData['browser_workstation_id']) : '';
        $profileName = is_string($formData['browser_profile_name'] ?? null) ? trim($formData['browser_profile_name']) : '';
        if ($workstationId === '' || $profileName === '') {
            return;
        }

        $platformCode = is_string($formData['browser_platform_code'] ?? null) && trim($formData['browser_platform_code']) !== ''
            ? trim($formData['browser_platform_code'])
            : DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE;
        $metadata = null;
        if (is_array($formData['browser_metadata'] ?? null) && $formData['browser_metadata'] !== []) {
            $metadata = [];
            foreach ($formData['browser_metadata'] as $metaKey => $metaValue) {
                $metadata[(string) $metaKey] = $metaValue;
            }
        }

        $this->workstationSync->bindProfile(
            workstationId: $workstationId,
            profileName: $profileName,
            routeId: $entity->id->value,
            platformCode: $platformCode,
            metadata: $metadata,
        );
    }

    #[Override]
    public function afterRetire(string $kind, Endpoint $entity): void {}

    private static function hasDesktopBindingsTables(): bool
    {
        return Schema::hasTable('prc_desktop_profile_bindings')
            && Schema::hasTable('prc_desktop_workstations');
    }
}
