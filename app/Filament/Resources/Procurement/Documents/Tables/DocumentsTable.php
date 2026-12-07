<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Tables;

use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class DocumentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label('Название документа')->searchable()->wrap()->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('extension')->label('Формат')->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable(),
                DocumentResource::downloadColumn(),
                TextColumn::make('procurement.title')->label('Закупка')->searchable()->wrap()->lineClamp(2)
                    ->url(fn (Document $record): ?string => $record->procurement !== null && ProcurementResource::canView($record->procurement)
                        ? ProcurementResource::getUrl('view', ['record' => $record->procurement]) : null)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('status')->label('Статус')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class)),
                TextColumn::make('currentVersion.currentAnalysisRun.screening_disposition')->label('Решение')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—'),
                TextColumn::make('estimates_count')->label('Найдено смет')->numeric()->sortable()
                    ->tooltip('Количество смет во всех сохранённых результатах анализа документа'),
                TextColumn::make('removed_at')->label('Удалён на площадке')->date('d.m.Y')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                AdminDateFilter::make('prc_documents.created_at', 'Дата добавления', 'created_at'),
                SelectFilter::make('status')->label('Статус')->multiple()->options(AdminPresentation::options(DocumentStatus::class)),
                SelectFilter::make('extension')->label('Расширение')->multiple()->searchable()
                    ->options(fn (): array => Document::query()
                        ->procurementCatalog()
                        ->whereNotNull('extension')
                        ->distinct()
                        ->orderBy('extension')
                        ->pluck('extension', 'extension')
                        ->mapWithKeys(fn (string $ext): array => [$ext => strtoupper($ext)])
                        ->all()),
                SelectFilter::make('platform_id')->label('Площадка')->relationship('platform', 'name',
                    modifyQueryUsing: fn (Builder $query): Builder => $query->where('is_public', true)),
                TernaryFilter::make('estimates')->label('Есть сметы')->trueLabel('Есть сметы')->falseLabel('Смет нет')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('estimates'),
                        false: fn (Builder $query): Builder => $query->doesntHave('estimates'),
                    ),
                TernaryFilter::make('downloaded')->label('Копия сохранена в Agelto')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('latestVersion'),
                        false: fn (Builder $query): Builder => $query->doesntHave('latestVersion'),
                    ),
                TernaryFilter::make('removed')->label('Удалён на площадке')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('removed_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('removed_at'),
                    ),
            ])
            ->recordUrl(fn (Document $record): string => DocumentResource::getUrl('view', ['record' => $record]))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Документы не найдены')
            ->emptyStateDescription('Документы появятся после получения карточек закупок. Если применены фильтры, попробуйте изменить условия.');
    }
}
