<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Network\DesktopWorkstations;

use App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages\ListDesktopWorkstations;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages\ViewDesktopWorkstation;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\RelationManagers\ProfileBindingsRelationManager;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\Tables\DesktopWorkstationsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Models\Procurement\Network\DesktopWorkstation;
use App\Models\User;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use UnitEnum;

/**
 * Управление браузерными узлами (`prc_desktop_workstations`) и привязками профилей к Proxyma.
 * Все мутации делегируются в {@see DesktopWorkstationSyncService}.
 */
final class DesktopWorkstationResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'proxy';

    protected static ?string $model = DesktopWorkstation::class;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Proxy;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Браузерные узлы';

    protected static ?string $modelLabel = 'браузерный узел';

    protected static ?string $pluralModelLabel = 'браузерные узлы';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    public static function table(Table $table): Table
    {
        return DesktopWorkstationsTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->withCount('bindings');
    }

    public static function getRelations(): array
    {
        return [
            ProfileBindingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDesktopWorkstations::route('/'),
            'view' => ViewDesktopWorkstation::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canPerform(ProxyPermission $permission): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission($permission, panelId: 'admin');
    }

    public static function authorizePermission(ProxyPermission $permission): void
    {
        abort_unless(self::canPerform($permission), 403);
    }

    /** @return array<string, string> */
    public static function driverKindOptions(): array
    {
        return [
            'yandex_mv3' => 'Яндекс Браузер (MV3)',
            'chromium_cdp' => 'Chromium CDP (виртуальный)',
        ];
    }

    public static function driverKindLabel(string $driverKind): string
    {
        return self::driverKindOptions()[$driverKind] ?? $driverKind;
    }

    public static function driverKindColor(string $driverKind): string
    {
        return match ($driverKind) {
            'chromium_cdp' => 'info',
            default => 'gray',
        };
    }

    /** @return array<string, string> */
    public static function activeRouteProfileOptions(): array
    {
        $rows = DB::table(PackageSchema::table('route_profiles'))
            ->where('tenant_key', TenantKey::SYSTEM)
            ->whereNull('retired_at')
            ->orderBy('profile_key')
            ->pluck('profile_key')
            ->all();

        $options = [];
        foreach ($rows as $profileKey) {
            if (is_string($profileKey) && $profileKey !== '') {
                $options[$profileKey] = $profileKey;
            }
        }

        return $options;
    }
}
