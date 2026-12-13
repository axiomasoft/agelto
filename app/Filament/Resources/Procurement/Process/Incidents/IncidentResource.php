<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Incidents;

use App\Filament\Resources\Procurement\Process\Incidents\Pages\ListIncidents;
use App\Filament\Resources\Procurement\Process\Incidents\Tables\IncidentsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Process\Incident;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Инциденты Process-ядра (handler hold, исчерпанный fault budget и т.п.). Только чтение;
 * «Принято» идёт через ProcessOperatorCommands и пишет audit transition.
 */
final class IncidentResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'incident';

    protected static ?string $model = Incident::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Сбои';

    protected static ?string $modelLabel = 'инцидент процессов';

    protected static ?string $pluralModelLabel = 'инциденты процессов';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    public static function table(Table $table): Table
    {
        return IncidentsTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->with('acknowledgedBy');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canViewAny()) {
            return null;
        }

        $compute = static fn (): int => app(ProcessLedgerReadRepository::class)
            ->visibleOpenIncidents(self::getEloquentQuery());

        $userId = Auth::id();
        if (! is_int($userId) && ! is_string($userId)) {
            $open = $compute();

            return $open > 0 ? (string) $open : null;
        }

        $cacheKey = self::badgeCacheKey($userId);

        try {
            $open = Cache::remember($cacheKey, 15, $compute);
        } catch (Throwable) {
            $open = $compute();
        }

        return $open > 0 ? (string) $open : null;
    }

    public static function forgetNavigationBadgeCache(int|string $userId): void
    {
        try {
            Cache::forget(self::badgeCacheKey($userId));
        } catch (Throwable) {
            // недоступность кэша не должна мешать операторской команде
        }
    }

    private static function badgeCacheKey(int|string $userId): string
    {
        return 'filament:incident_nav_badge:'.$userId;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListIncidents::route('/')];
    }
}
