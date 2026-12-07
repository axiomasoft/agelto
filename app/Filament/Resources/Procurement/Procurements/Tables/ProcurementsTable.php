<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Tables;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProcurementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Название закупки')
                    ->placeholder('Без названия')
                    ->description(fn (Procurement $record): string => $record->source_identity_value)
                    ->searchable(['title', 'source_identity_value'])
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('status')->label('Статус закупки')->badge(),
                TextColumn::make('initial_price')
                    ->label('Начальная цена')
                    ->money(fn (Procurement $record): ?string => $record->currency)
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('published_at')
                    ->label('Опубликована')
                    ->date('d.m.Y')
                    ->sortable(),
                TextColumn::make('detail_work_state')
                    ->label('Получение карточки')
                    ->formatStateUsing(fn (string $state): string => AdminPresentation::label(WorkState::class, $state))
                    ->placeholder('Не запланировано')
                    ->badge(),
                TextColumn::make('registry.name')
                    ->label('Реестр площадки')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('uuid')
                    ->label('Внутренний идентификатор')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersFormColumns(2)
            ->filtersFormWidth(Width::TwoExtraLarge)
            ->filters([
                SelectFilter::make('registry_id')->label('Закон / реестр')->multiple()->searchable()
                    ->options(fn (): array => Registry::query()
                        ->whereHas('platform', fn (Builder $query): Builder => $query->where('is_public', true))
                        ->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('platform_id')->label('Площадка')->multiple()->searchable()
                    ->options(fn (): array => Platform::query()->where('is_public', true)->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->label('Статус закупки')->multiple()->options(ProcurementStatus::class)->columnSpanFull(),
                AdminDateFilter::make('prc_procurements.published_at', 'Дата публикации', 'published_at')->columnSpanFull()->columns(2),
                self::priceFilter(),
            ])
            ->defaultSort('published_at', 'desc')
            // The resource query already filters viewable rows; the destination rechecks access.
            ->recordUrl(fn (Procurement $record): string => ProcurementResource::getUrl('view', ['record' => $record]));
    }

    private static function priceFilter(): Filter
    {
        return Filter::make('initial_price')->label('Начальная цена')->columnSpanFull()->columns(2)
            ->schema([
                TextInput::make('min')->label('Начальная цена от')->numeric()->minValue(0),
                TextInput::make('max')->label('Начальная цена до')->numeric()->minValue(0),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $min = self::amount($data['min'] ?? null);
                $max = self::amount($data['max'] ?? null);

                return $query
                    ->when($min !== null, fn (Builder $query): Builder => $query->where('initial_price', '>=', $min))
                    ->when($max !== null, fn (Builder $query): Builder => $query->where('initial_price', '<=', $max));
            })
            ->indicateUsing(function (array $data): array {
                $min = self::amount($data['min'] ?? null);
                $max = self::amount($data['max'] ?? null);

                return array_values(array_filter([
                    $min === null ? null : Indicator::make('Начальная цена от '.$min)->removeField('min'),
                    $max === null ? null : Indicator::make('Начальная цена до '.$max)->removeField('max'),
                ]));
            });
    }

    private static function amount(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $amount = (string) $value;

        return preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount) === 1 ? $amount : null;
    }
}
