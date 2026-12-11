<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Models\Procurement\Estimate\Estimate;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class EstimatesRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = EstimateResource::class;

    protected static string $relationship = 'estimates';

    protected static ?string $title = 'Сметы';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('prc_estimates.id', EstimateResource::ownerVisibilityQuery()->select('prc_estimates.id')))
            ->columns([
                TextColumn::make('title')->label('Смета'),
                TextColumn::make('source_sheet_name')->label('Лист')->visibleFrom('md'),
                TextColumn::make('total_amount')->label('Сумма')->money(fn (Estimate $record) => $record->currency),
            ])
            ->recordActions([
                Action::make('preview')->label('Посмотреть в окне')
                    ->authorize(fn (Estimate $record) => EstimateResource::canView($record))
                    ->modalHeading(fn (Estimate $record) => $record->title)
                    ->modalContent(fn (Estimate $record) => view('filament.estimates.content', ['estimate' => $record]))
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть'),
                Action::make('details')->label('Открыть карточку')
                    ->authorize(fn (Estimate $record) => EstimateResource::canView($record))
                    ->url(fn (Estimate $record) => EstimateResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
