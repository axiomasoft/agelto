<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Tables;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Estimate\Estimate;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EstimatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Название сметы')
                    ->state(fn (Estimate $record): string => EstimateResource::displayName($record))
                    ->description(fn (Estimate $record): ?string => EstimateResource::displayName($record) === $record->title ? null : $record->title)
                    ->searchable(query: static fn (Builder $query, string $search): Builder => $query
                        ->whereLike('estimate_number', '%'.$search.'%')
                        ->orWhereLike('source_sheet_name', '%'.$search.'%')
                        ->orWhereHas('documentVersion.document', fn (Builder $query): Builder => $query->whereLike('title', '%'.$search.'%')))
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('is_primary')->label('Вариант сметы')->badge()
                    ->state(fn (Estimate $record): string => $record->is_primary ? 'Основная' : 'Кандидат')
                    ->color(fn (Estimate $record): string => $record->is_primary ? 'success' : 'gray')
                    ->tooltip('Основная смета выбрана из результатов разбора документа'),
                TextColumn::make('procurement.title')
                    ->label('Закупка')
                    ->placeholder('-')
                    ->url(fn (Estimate $record): ?string => $record->procurement?->registry?->platform?->is_public === true
                        ? ProcurementResource::getUrl('view', ['record' => $record->procurement])
                        : null)
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('documentVersion.document.title')
                    ->label('Документ')
                    ->placeholder('-')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_amount')
                    ->label('Сумма сметы')
                    ->money(fn (Estimate $record): ?string => $record->currency)
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('analysis.id')
                    ->label('Результат анализа')
                    ->placeholder('-')
                    ->formatStateUsing(static fn (int $state): string => "Анализ #{$state}")
                    ->url(fn (Estimate $record): ?string => $record->analysis === null ? null : AnalysisResource::getUrl('view', ['record' => $record->analysis]))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('validation_status')
                    ->label('Проверка сметы')
                    ->formatStateUsing(fn (string $state): string => AdminPresentation::label(EstimateValidationStatus::class, $state))
                    ->color(fn (string $state): string => AdminPresentation::color(EstimateValidationStatus::class, $state))
                    ->badge()
                    ->sortable(),
                // Агрегат withCount из getEloquentQuery() сохраняет постоянное число запросов списка.
                TextColumn::make('marked_items_count')
                    ->label('Позиции с замечаниями')
                    ->state(fn (Estimate $record): string => "{$record->marked_items_count} из {$record->items_count}")
                    ->visibleFrom('md'),
                TextColumn::make('model')->label('Модель разбора')
                    ->state(fn (Estimate $record): mixed => data_get($record->analysisRun?->recipe_json, 'llm.model') ?? $record->analysis?->model)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Добавлена')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('validation_status')->label('Проверка сметы')->multiple()
                    ->options(AdminPresentation::options(EstimateValidationStatus::class)),
                AdminDateFilter::make('prc_estimates.created_at', 'Дата добавления', 'created_at'),
                SelectFilter::make('primary')->label('Какие сметы показать')
                    ->options(['primary' => 'Только основные', 'all' => 'Все варианты разборов'])->default('primary')
                    ->selectablePlaceholder(false)
                    ->query(static function (Builder $query, array $data): void {
                        if (($data['value'] ?? 'primary') === 'primary') {
                            /** @var Builder<Estimate> $query */
                            $query->primary();
                        }
                    }),
            ])
            // Read-only: только просмотр.
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
