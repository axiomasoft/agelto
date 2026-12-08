<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements;

use App\Contracts\Procurement\Platform\ResolvesExternalCardUrl;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Filament\Concerns\HasOwnerVisibilityQuery;
use App\Filament\Resources\Procurement\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\Procurement\Procurements\Schemas\ProcurementInfolist;
use App\Filament\Resources\Procurement\Procurements\Tables\ProcurementsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Procurement;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Platform\PlatformUiResolver;
use AzGuard\Filament\Authorization\FilamentGate;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Реестр закупок — read-only (index + view). Продукт пайплайна: оператор
 * просматривает сведения, документы и историю.
 */
class ProcurementResource extends Resource implements HasOwnerVisibilityQuery
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'procurement';

    protected static ?string $model = Procurement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Список закупок';

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'закупка';

    protected static ?string $pluralModelLabel = 'закупки';

    public static function infolist(Schema $schema): Schema
    {
        return ProcurementInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProcurementsTable::configure($table);
    }

    // Eager-load связи, показанной в таблице (registry.name) — против N+1 в реестре.
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Procurement> $baseQuery */
        $baseQuery = $query;

        $latestDetailWork = DB::table('prc_process_work')
            ->select(['state as detail_work_state', 'reason_code as detail_work_reason_code', 'due_at as detail_work_due_at'])
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'stage', operator: '=', value: StageCode::Detail->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        $latestPublishedSnapshot = DB::table('prc_detail_snapshots')
            ->select('created_at as detail_fetched_at')
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'part_key', operator: 'like', value: '%:published')
            ->where(column: 'completeness', operator: '=', value: 'complete')
            ->orderByDesc('created_at')
            ->limit(1);

        // Eloquent builder calls mutate and return the same instance, so the scoped query is $query itself.
        $baseQuery->publicPlatform()->with('registry.platform')
            ->withCount([
                'documents' => fn (Builder $query): Builder => $query->whereNull('removed_at'),
                'estimates',
            ])
            ->addSelect(['prc_procurements.*', 'detail_work.*', 'published_snapshot.detail_fetched_at'])
            ->leftJoinLateral(query: $latestDetailWork, as: 'detail_work')
            ->leftJoinLateral(query: $latestPublishedSnapshot, as: 'published_snapshot')
            ->withCasts(['detail_fetched_at' => 'datetime', 'detail_work_due_at' => 'datetime']);

        return $query;
    }

    /**
     * @return Builder<Procurement>
     */
    public static function ownerVisibilityQuery(): Builder
    {
        return FilamentGate::visible(static::class, Procurement::query()->publicPlatform());
    }

    public static function externalCardUrl(Procurement $record): ?string
    {
        if (is_string($record->detail_url) && $record->detail_url !== '') {
            return self::validateSafeUrl($record->detail_url);
        }

        $code = $record->registry?->platform?->getAttribute('code');
        if (! is_string($code) || $code === '') {
            return null;
        }

        foreach (app(PlatformRegistry::class)->all() as $definition) {
            if ($definition->code->value === $code) {
                $extension = app(PlatformUiResolver::class)->resolve($definition->code);
                if ($extension instanceof ResolvesExternalCardUrl) {
                    return self::validateSafeUrl($extension->procurementExternalCardUrl($record));
                }

                return self::validateSafeUrl($extension?->procurementExternalCardUrl($record));
            }
        }

        return null;
    }

    private static function validateSafeUrl(?string $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        try {
            new SafeUrl($url);

            return $url;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProcurements::route('/'),
            'view' => ViewProcurement::route('/{record}'),
        ];
    }

    /** @return array<class-string> */
    public static function getRelations(): array
    {
        return [
            DocumentsRelationManager::class,
            EventsRelationManager::class,
            RevisionsRelationManager::class,
        ];
    }
}
