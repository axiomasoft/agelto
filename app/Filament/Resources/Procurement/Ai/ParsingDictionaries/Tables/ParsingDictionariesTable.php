<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Tables;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Actions\ParsingDictionaryActions;
use App\Models\Llm\ParsingDictionary;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ParsingDictionariesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('code')
                    ->label('Код')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('title')
                    ->label('Название')
                    ->searchable()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(static fn (?string $state): ?string => $state),
                TextColumn::make('kind')
                    ->label('Назначение')
                    ->formatStateUsing(static fn (?string $state): ?string => $state === null ? null : (ParsingDictionary::KINDS[$state] ?? $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('document_type')
                    ->label('Документ')
                    ->badge()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('applies_to_steps')
                    ->label('Шаги промпта')
                    ->badge()
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('entries_count')
                    ->counts('entries')
                    ->label('Записей')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('Порядок')
                    ->numeric()
                    ->sortable()
                    ->visibleFrom('md'),
                IconColumn::make('is_active')
                    ->label('Активен')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('Изменён')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label('Назначение')
                    ->options(ParsingDictionary::KINDS),
                SelectFilter::make('document_type')
                    ->label('Для документов')
                    ->options(static fn (): array => ParsingDictionary::query()
                        ->distinct()
                        ->orderBy('document_type')
                        ->pluck('document_type', 'document_type')
                        ->all()),
                TernaryFilter::make('is_active')
                    ->label('Активность'),
            ])
            ->recordActions([
                ParsingDictionaryActions::previewPromptBlock(),
                GoldenEvalGateAction::make(defaultBackground: true),
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }
}
