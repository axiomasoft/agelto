<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Providers\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ProvidersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Код провайдера')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('driver')
                    ->label('Тип подключения')
                    ->searchable(),
                TextColumn::make('base_url')
                    ->label('Адрес API')
                    ->placeholder('Стандартный адрес драйвера')
                    ->wrap()
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Включён')
                    ->boolean(),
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
                TernaryFilter::make('is_active')->label('Провайдер включён'),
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
