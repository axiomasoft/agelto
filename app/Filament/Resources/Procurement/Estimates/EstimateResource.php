<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates;

use App\Filament\Concerns\HasOwnerVisibilityQuery;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\Pages\CompareEstimateRunsPage;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\CandidateRunsRelationManager;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\SiblingDocumentsRelationManager;
use App\Filament\Resources\Procurement\Estimates\Schemas\EstimateInfolist;
use App\Filament\Resources\Procurement\Estimates\Tables\EstimatesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Estimate\EstimateTableRepository;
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
 * Read-only витрина смет с причинами неопределённости позиций. Доступны index и view;
 * create, edit и delete отсутствуют.
 */
class EstimateResource extends Resource implements HasOwnerVisibilityQuery
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'estimate';

    protected static ?string $model = Estimate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Сметы';

    protected static ?string $modelLabel = 'смета';

    protected static ?string $pluralModelLabel = 'сметы';

    public static function getRecordTitle(?Model $record): ?string
    {
        if (! $record instanceof Estimate) {
            return null;
        }

        return static::displayName($record);
    }

    public static function displayName(Estimate $record): string
    {
        return $record->source_sheet_name ?: ($record->documentVersion?->document?->title ?: $record->title);
    }

    /** @return array{url: string, archive: bool, filename: string}|null */
    public static function sourceDownload(Estimate $estimate): ?array
    {
        if (! DocumentResource::canViewAny()) {
            return null;
        }

        $documentId = $estimate->documentVersion?->document_id;
        $visited = [];
        while ($documentId !== null && ! isset($visited[$documentId])) {
            $document = DocumentResource::ownerVisibilityQuery()
                ->with(['parentDocument.parentDocument'])
                ->find($documentId);
            if ($document === null || ! DocumentResource::canView($document)) {
                return null;
            }
            // sourceDownloadUrl() already inherits the parent archive URL; walk the chain here instead,
            // so every ancestor passes the visibility check and the archive label stays truthful.
            $ownUrl = DocumentResource::ownSourceDownloadUrl($document);
            if ($ownUrl !== null) {
                return ['url' => $ownUrl, 'archive' => $visited !== [], 'filename' => $document->title];
            }

            $visited[$documentId] = true;
            $documentId = $document->parent_document_id;
        }

        return null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return EstimateInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EstimatesTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Estimate> $baseQuery */
        $baseQuery = $query;

        // Eloquent builder calls mutate and return the same instance, so the scoped query is $query itself.
        $baseQuery
            ->publicPlatform()
            ->with(['procurement.registry.platform', 'documentVersion.document', 'analysis', 'analysisRun']);

        return $query;
    }

    /**
     * @return Builder<Estimate>
     */
    public static function ownerVisibilityQuery(): Builder
    {
        return FilamentGate::visible(static::class, app(EstimateTableRepository::class)->publicEstimates());
    }

    public static function getRelations(): array
    {
        return [
            CandidateRunsRelationManager::class,
            SiblingDocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEstimates::route('/'),
            'compare' => CompareEstimateRunsPage::route('/{record}/compare'),
            'view' => ViewEstimate::route('/{record}'),
        ];
    }
}
