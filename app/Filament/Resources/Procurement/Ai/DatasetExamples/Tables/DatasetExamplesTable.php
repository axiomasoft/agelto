<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\DatasetExamples\Tables;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\LlmPresentation;
use App\Models\Procurement\Ai\DatasetExample;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DatasetExamplesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('documentVersion.document.title')
                    ->label('Документ')
                    ->description(fn (DatasetExample $record): ?string => $record->fixture?->code)
                    ->placeholder('—')
                    ->searchable()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('task')
                    ->label('Этап')
                    ->formatStateUsing(AdminPresentation::formatter(AnalysisStep::class))
                    ->color('info')
                    ->badge(),
                TextColumn::make('document_type')
                    ->label('Тип документа')
                    ->formatStateUsing(AdminPresentation::formatter(AiDocumentType::class))
                    ->color(AdminPresentation::colorFormatter(AiDocumentType::class))
                    ->badge(),
                TextColumn::make('verified_at')
                    ->label('Проверено')
                    ->dateTime()
                    ->placeholder('—')
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('verifiedBy.name')
                    ->label('Проверил')
                    ->placeholder('—'),
                TextColumn::make('fixture.code')
                    ->label('Код образца')
                    ->placeholder('—')
                    ->searchable()
                    ->wrapHeader()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label('Источник')
                    ->badge()
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('version')
                    ->label('Версия')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Создан')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('task')
                    ->label('Этап')
                    ->options(AdminPresentation::options(AnalysisStep::class)),
                SelectFilter::make('document_type')
                    ->label('Тип документа')
                    ->options(LlmPresentation::documentTypeOptions()),
                SelectFilter::make('source')
                    ->label('Источник')
                    ->options(fn (): array => DatasetExample::query()
                        ->distinct()
                        ->orderBy('source')
                        ->pluck('source', 'source')
                        ->all()),
                SelectFilter::make('fixture_id')
                    ->label('Связан с образцом')
                    ->options(['yes' => 'Да', 'no' => 'Нет'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'yes' => $query->whereNotNull('fixture_id'),
                        'no' => $query->whereNull('fixture_id'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                // Read-only immutable snapshots: no mutation actions.
            ]);
    }
}
