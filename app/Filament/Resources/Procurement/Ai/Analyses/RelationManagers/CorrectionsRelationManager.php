<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\RelationManagers;

use App\Enums\Procurement\Ai\CorrectionReason;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Ai\Analyses\Related\CorrectionResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\Correction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Список коррекций документа («не строить отдельный UI списка hints,
 * relation manager на ресурсе анализа») — read-only: коррекции создаются ТОЛЬКО через action
 * «Отклонить с коррекцией» (`ViewAnalysis`), которая уже привязывает `analysis_id`/`created_by`.
 */
class CorrectionsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = CorrectionResource::class;

    protected static string $relationship = 'corrections';

    protected static ?string $title = 'Исправления анализа';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('createdBy'))
            ->recordTitleAttribute('content')
            ->emptyStateHeading('Исправлений пока нет')
            ->columns([
                TextColumn::make('reason')
                    ->label('Причина исправления')
                    ->formatStateUsing(AdminPresentation::formatter(CorrectionReason::class))
                    ->badge(),
                TextColumn::make('field_path')
                    ->label('Поле результата')
                    ->placeholder('Весь документ')
                    ->visibleFrom('md'),
                TextColumn::make('content')
                    ->label('Описание ошибки')
                    ->wrap()
                    ->lineClamp(3)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('hint')
                    ->label('Подсказка для повторного анализа')
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(3)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->visibleFrom('md'),
                TextColumn::make('is_reusable')
                    ->label('Область применения')
                    ->formatStateUsing(static fn (bool $state): string => $state ? 'Документы этого типа' : 'Только этот документ'),
                TextColumn::make('application_status')
                    ->label('Статус применения')
                    ->state(static fn (Correction $record): string => $record->applied_at === null ? 'Не применено' : 'Применено'),
                TextColumn::make('createdBy.name')
                    ->label('Автор')
                    ->placeholder('-')
                    ->visibleFrom('md'),
                TextColumn::make('created_at')
                    ->label('Добавлено')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                //
            ])
            ->recordActions([
                //
            ])
            ->toolbarActions([
                //
            ]);
    }
}
