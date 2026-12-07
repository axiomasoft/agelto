<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Registries\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class RegistriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Название реестра')
                    ->searchable()
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('platform.name')
                    ->searchable()
                    ->label('Площадка')
                    ->wrapHeader()
                    ->visibleFrom('md'),
                TextColumn::make('code')->label('Код реестра')
                    ->searchable()
                    ->wrapHeader(),
                TextColumn::make('uuid')
                    ->label('Внутренний идентификатор')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Добавлен')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->label('Изменён')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('platform_id')->label('Площадка')->relationship('platform', 'name')->searchable(),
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
