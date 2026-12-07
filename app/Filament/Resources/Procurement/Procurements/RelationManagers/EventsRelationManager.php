<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\RelationManagers;

use App\Dto\Procurement\History\RevisionDiff;
use App\Enums\Procurement\ProcurementEventType;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Procurements\Related\ProcurementEventResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Procurement;
use AzGuard\Filament\Authorization\FilamentGate;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only лента канонических событий закупки. Она существует отдельной вкладкой,
 * потому что оператору нужен фильтруемый журнал, а не неизменяемая секция карточки; мутации
 * принадлежат конвейеру и намеренно не представлены здесь.
 */
class EventsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = ProcurementEventResource::class;

    protected static string $relationship = 'events';

    protected static ?string $title = 'События';

    public static function getBadge(Model $ownerRecord, string $pageClass): string
    {
        assert($ownerRecord instanceof Procurement);

        return (string) FilamentGate::visible(ProcurementEventResource::class, $ownerRecord->events()->getQuery())->count();
    }

    public static function getBadgeTooltip(Model $ownerRecord, string $pageClass): string
    {
        return 'Записей за всё время';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('occurred_at')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('revision')->reorder())
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Когда')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('event_type')
                    ->label('Событие')
                    ->badge()
                    ->formatStateUsing(fn (ProcurementEventType $state): string => AdminPresentation::label(ProcurementEventType::class, $state)),
                TextColumn::make('field')
                    ->label('Что изменилось')
                    ->formatStateUsing(fn (string $state): string => RevisionDiff::labelFor($state))
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('old_value')
                    ->label('Было')
                    ->formatStateUsing(fn (string $state): string => self::eventValue($state))
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->visibleFrom('md'),
                TextColumn::make('new_value')
                    ->label('Стало')
                    ->formatStateUsing(fn (string $state): string => self::eventValue($state))
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('revision.revision_number')
                    ->label('Редакция')
                    ->placeholder('—')
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('event_type')
                    ->label('Тип события')
                    ->options(AdminPresentation::options(ProcurementEventType::class)),
                self::historyPeriodFilter('occurred_at'),
                Filter::make('occurred_at')
                    ->label('Окно дат')
                    ->schema([
                        DatePicker::make('from')->native(false)->displayFormat('d.m.Y')->label('С'),
                        DatePicker::make('until')->native(false)->displayFormat('d.m.Y')->label('По'),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, static fn (Builder $query, mixed $date): Builder => is_string($date) ? $query->whereDate('occurred_at', '>=', $date) : $query)
                        ->when($data['until'] ?? null, static fn (Builder $query, mixed $date): Builder => is_string($date) ? $query->whereDate('occurred_at', '<=', $date) : $query)),
            ])
            ->defaultSort('occurred_at', 'desc');
    }

    private static function eventValue(string $state): string
    {
        return ProcurementStatus::tryFrom($state)?->getLabel() ?? $state;
    }

    private static function historyPeriodFilter(string $column): TernaryFilter
    {
        return TernaryFilter::make('all_time')
            ->label('Период')
            ->trueLabel('За всё время')
            ->falseLabel('Последние 90 дней')
            ->default(false)
            ->queries(
                true: static fn (Builder $query): Builder => $query,
                false: static fn (Builder $query): Builder => $query->where($column, '>=', now()->subDays(90)),
            );
    }
}
