<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses;

use App\Filament\Concerns\HasOwnerVisibilityQuery;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Ai\Analyses\RelationManagers\CorrectionsRelationManager;
use App\Filament\Resources\Procurement\Ai\Analyses\Schemas\AnalysisInfolist;
use App\Filament\Resources\Procurement\Ai\Analyses\Tables\AnalysesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\AnalysisReadRepository;
use AzGuard\Filament\Authorization\FilamentGate;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * AI-анализы (screening/extraction) — read-only реестр (index + view),. Продукт пайплайна:
 * оператор ревизует (проверено/коррекция/re-run через action'ы `ViewAnalysis`), не редактирует
 * поля напрямую — create/edit-страниц нет (тот же канон, что `ProcurementResource`/`RunResource`).
 */
class AnalysisResource extends Resource implements HasOwnerVisibilityQuery
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'analysis';

    protected static ?string $model = Analysis::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Анализ документов';

    protected static ?string $modelLabel = 'результат анализа';

    protected static ?string $pluralModelLabel = 'результаты анализа';

    public static function infolist(Schema $schema): Schema
    {
        return AnalysisInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AnalysesTable::configure($table);
    }

    // Eager-load связей, показанных в таблице/инфолисте (документ + кто проверил) — против N+1.
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Analysis> $analyses */
        $analyses = $query;

        // Eloquent builder calls mutate and return the same instance, so the scoped query is $query itself.
        $analyses->publicPlatform()->with([
            'documentVersion.document.fixture',
            'documentVersion.document.parentDocument',
            'documentVersion.document.currentVersion',
            'documentVersion.document.latestVersion',
            'estimates.platform',
            'reviewedBy',
        ]);
        app(AnalysisReadRepository::class)->withProblemTelemetry($analyses);

        return $query;
    }

    /**
     * @return Builder<Analysis>
     */
    public static function ownerVisibilityQuery(): Builder
    {
        return FilamentGate::visible(static::class, app(AnalysisReadRepository::class)->publicAnalyses());
    }

    public static function getRelations(): array
    {
        return [
            CorrectionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnalyses::route('/'),
            'view' => ViewAnalysis::route('/{record}'),
        ];
    }
}
