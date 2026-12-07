<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Health\PlatformChecks\Tables;

use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Filament\Support\AdminPresentation;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PlatformChecksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('platform.name')->label('Площадка')->searchable()->wrapHeader(),
                TextColumn::make('check_kind')->label('Проверка')->formatStateUsing(AdminPresentation::formatter(PlatformCheckKind::class))->badge(),
                TextColumn::make('verdict')
                    ->label('Результат')->formatStateUsing(AdminPresentation::formatter(PlatformCheckVerdict::class))
                    ->badge()
                    ->color(static fn (PlatformCheckVerdict $state): string => $state->color()),
                TextColumn::make('sample_size')->label('Проверено записей')->numeric()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('requests_used')->label('Отправлено запросов')->numeric()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('window_from')->label('Начало периода')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('window_to')->label('Конец периода')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('checked_at')->label('Проверено')->dateTime()->sortable(),
            ])
            ->defaultSort('checked_at', 'desc')
            ->filters([
                SelectFilter::make('platform_id')->label('Площадка')->relationship('platform', 'name'),
                SelectFilter::make('check_kind')->label('Проверка')->options(AdminPresentation::options(PlatformCheckKind::class)),
                SelectFilter::make('verdict')->label('Результат')->options(AdminPresentation::options(PlatformCheckVerdict::class)),
                self::checkedAtRangeFilter(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    private static function checkedAtRangeFilter(): Filter
    {
        return Filter::make('checked_at')
            ->label('Время проверки')
            ->schema([
                DatePicker::make('from')->native(false)->displayFormat('d.m.Y')->label('С'),
                DatePicker::make('until')->native(false)->displayFormat('d.m.Y')->label('По'),
            ])
            ->query(static fn (Builder $query, array $data): Builder => $query
                ->when($data['from'] ?? null, static fn (Builder $query, mixed $date): Builder => is_string($date) ? $query->whereDate('checked_at', '>=', $date) : $query)
                ->when($data['until'] ?? null, static fn (Builder $query, mixed $date): Builder => is_string($date) ? $query->whereDate('checked_at', '<=', $date) : $query));
    }
}
