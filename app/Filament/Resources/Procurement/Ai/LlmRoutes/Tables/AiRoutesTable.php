<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutes\Tables;

use App\Enums\Llm\DocumentTypeScope;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Filament\Support\LlmPresentation;
use App\Models\Llm\LlmRoute;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class AiRoutesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('purpose')
                    ->label('Задача')
                    ->formatStateUsing(static function (string $state, LlmRoute $record): string {
                        $documentTypeValue = $record->getAttribute('document_type');

                        if (! is_string($documentTypeValue)) {
                            return $state;
                        }

                        $documentType = AiDocumentType::tryFrom($documentTypeValue) ?? DocumentTypeScope::tryFrom($documentTypeValue);

                        if ($documentType === null) {
                            return $state;
                        }

                        return LlmPresentation::purpose(app(DocumentAnalyzerRegistry::class)->purposeFor($documentType, $state));
                    }),
                TextColumn::make('model')
                    ->label('Модель ИИ')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('provider.code')
                    ->label('Провайдер')
                    ->searchable()
                    ->wrapHeader(),
                TextColumn::make('document_type')
                    ->label('Для документов')
                    ->formatStateUsing(static function (string $state): string {
                        $documentType = AiDocumentType::tryFrom($state) ?? DocumentTypeScope::tryFrom($state);

                        return $documentType === null ? $state : LlmPresentation::documentType($documentType);
                    }),
                IconColumn::make('is_active')->label('Включена')
                    ->boolean(),
                TextColumn::make('priority')->label('Порядок выбора')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('shadow')->label('Только для проверки')
                    ->boolean()
                    ->visibleFrom('md'),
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
                SelectFilter::make('provider_id')->label('Провайдер')->relationship('provider', 'code')->searchable(),
                TernaryFilter::make('is_active')->label('Модель включена'),
                TernaryFilter::make('shadow')->label('Только для проверки'),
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
