<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\ParsingRuleSets\Tables;

use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Filament\Support\AdminPresentation;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ParsingRuleSetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('platform.name')
                    ->label('Площадка')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('stage')
                    ->label('Что читаем')->formatStateUsing(AdminPresentation::formatter(StageCode::class))
                    ->badge()
                    ->sortable(),
                TextColumn::make('registry_code')
                    ->label('Реестр')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('scope_key')
                    ->label('Область применения')
                    ->searchable(),
                TextColumn::make('activeVersion.version')
                    ->label('Действующая версия')
                    ->formatStateUsing(static fn (mixed $state): string => is_int($state) || is_string($state) ? 'v'.(string) $state : '—')
                    ->placeholder('—'),
                TextColumn::make('current_version_number')
                    ->label('Номер последней версии')
                    ->sortable(),
                TextColumn::make('auto_heal_mode')
                    ->label('Автоисправление')->formatStateUsing(AdminPresentation::formatter(AutoHealMode::class))
                    ->badge(),
                IconColumn::make('is_enabled')
                    ->label('Включено')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('Обновлён')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('stage')
                    ->label('Что читаем')
                    ->options([
                        StageCode::Listing->value => AdminPresentation::label(StageCode::class, StageCode::Listing),
                        StageCode::Detail->value => AdminPresentation::label(StageCode::class, StageCode::Detail),
                        StageCode::StatusRefresh->value => AdminPresentation::label(StageCode::class, StageCode::StatusRefresh),
                    ]),
                SelectFilter::make('auto_heal_mode')
                    ->label('Автоисправление')
                    ->options(AdminPresentation::options(AutoHealMode::class)),
                TernaryFilter::make('is_enabled')
                    ->label('Включено'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
