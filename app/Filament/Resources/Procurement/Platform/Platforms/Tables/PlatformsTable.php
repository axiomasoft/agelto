<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Platforms\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PlatformsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Название площадки')
                    ->searchable()
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                IconColumn::make('is_active')->label('Включена')
                    ->boolean(),
                TextColumn::make('base_url')->label('Адрес площадки')
                    ->searchable()
                    ->wrapHeader()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->visibleFrom('md'),
                TextColumn::make('code')->label('Код площадки')
                    ->searchable()
                    ->wrapHeader(),
                TextColumn::make('uuid')
                    ->label('Внутренний идентификатор')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Добавлена')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->label('Изменена')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Сбор с площадки включён'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
