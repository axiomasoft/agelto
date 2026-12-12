<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\RelationManagers;

use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use AzGuard\Filament\Authorization\FilamentGate;
use ControLlm\Domain\Enums\ComplexityTier;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ChildDocumentsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = DocumentResource::class;

    protected static string $relationship = 'childDocuments';

    protected static ?string $title = 'Файлы из архива';

    public static function getBadge(Model $ownerRecord, string $pageClass): string
    {
        assert($ownerRecord instanceof Document);

        return (string) self::visibleChildrenScope($ownerRecord->childDocuments()->getQuery())->count();
    }

    public function table(Table $table): Table
    {
        $canViewDocument = null;
        $canOpenDocument = static function () use (&$canViewDocument): bool {
            return $canViewDocument ??= DocumentResource::canViewAny()
                && DocumentResource::getAuthorizationResponse('view')->allowed();
        };

        return $table
            ->modifyQueryUsing(static function (Builder $query): Builder {
                /** @var Builder<Document> $query */
                $visibleChildCounts = self::visibleChildrenScope(Document::query())
                    ->selectRaw('parent_document_id, count(*) AS cnt')
                    ->whereNotNull('parent_document_id')
                    ->groupBy('parent_document_id');

                return self::visibleChildrenScope($query)
                    ->with([
                        'parentDocument',
                        'deduplicatedByDocument',
                        'latestVersion',
                        'currentVersion.currentAnalysisRun',
                    ])
                    ->leftJoinSub(
                        $visibleChildCounts,
                        'visible_child_counts',
                        'visible_child_counts.parent_document_id',
                        '=',
                        'prc_documents.id',
                    )
                    ->select('prc_documents.*')
                    ->selectRaw('COALESCE(visible_child_counts.cnt, 0) AS child_documents_count')
                    ->selectRaw("EXISTS (SELECT 1 FROM prc_document_representations r WHERE r.document_version_id = prc_documents.current_version_id AND r.meta->>'reused_from_representation_id' IS NOT NULL) AS has_reused_prepare")
                    ->withCasts([
                        'child_documents_count' => 'integer',
                        'has_reused_prepare' => 'boolean',
                    ]);
            })
            ->recordTitleAttribute('title')
            ->columns([
                TextColumn::make('title')
                    ->label('Дочерний документ')
                    ->searchable()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->description(fn (Document $record): ?string => $record->latestVersion?->archive_entry_path
                        ?: ($record->parentDocument !== null ? 'Из: '.$record->parentDocument->title : null))
                    ->url(static fn (Document $record): ?string => $canOpenDocument()
                        ? DocumentResource::getUrl('view', ['record' => $record])
                        : null),
                TextColumn::make('archive_depth')
                    ->label('Глубина')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => 'Ур. '.(is_numeric($state) ? (int) $state : 0))
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('extension')
                    ->label('Формат')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color('gray')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->label('Статус подготовки / анализа')
                    ->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('currentVersion.currentAnalysisRun.screening_disposition')
                    ->label('Решение скрининга')
                    ->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—'),
                TextColumn::make('currentVersion.currentAnalysisRun.analysis_track')
                    ->label('Трек')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminPresentation::analysisTrackLabel($state))
                    ->color(fn (?string $state): string => AdminPresentation::analysisTrackColor($state))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('currentVersion.currentAnalysisRun.complexity_tier')
                    ->label('Сложность')
                    ->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ComplexityTier::class))
                    ->color(AdminPresentation::colorFormatter(ComplexityTier::class))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dedup_reuse_status')
                    ->label('Дедуп / Reuse')
                    ->badge()
                    ->state(static function (Document $record): string {
                        if ($record->deduplicated_by_document_id !== null) {
                            return 'Дубль #'.$record->deduplicated_by_document_id;
                        }

                        $reusedFrom = $record->currentVersion?->currentAnalysisRun?->getAttribute('reused_from_run_id');
                        if (is_string($reusedFrom) && $reusedFrom !== '') {
                            return 'Reuse анализа';
                        }

                        if ((bool) $record->getAttribute('has_reused_prepare')) {
                            return 'Reuse подготовки';
                        }

                        return 'Оригинал';
                    })
                    ->color(static function (Document $record): string {
                        if ($record->deduplicated_by_document_id !== null) {
                            return 'gray';
                        }

                        $reusedFrom = $record->currentVersion?->currentAnalysisRun?->getAttribute('reused_from_run_id');
                        if ((is_string($reusedFrom) && $reusedFrom !== '') || (bool) $record->getAttribute('has_reused_prepare')) {
                            return 'info';
                        }

                        return 'success';
                    })
                    ->tooltip(static function (Document $record): ?string {
                        if ($record->deduplicated_by_document_id !== null) {
                            return $record->deduplication_reason ?: 'Дедуплицирован по более точному формату';
                        }

                        $reusedFrom = $record->currentVersion?->currentAnalysisRun?->getAttribute('reused_from_run_id');
                        if (is_string($reusedFrom) && $reusedFrom !== '') {
                            return 'Повторно использован результат прогона '.$reusedFrom;
                        }

                        if ((bool) $record->getAttribute('has_reused_prepare')) {
                            return 'Повторно использовано подготовленное представление документа';
                        }

                        return null;
                    })
                    ->url(static function (Document $record) use ($canOpenDocument): ?string {
                        if ($record->deduplicatedByDocument === null || ! $canOpenDocument()) {
                            return null;
                        }

                        return DocumentResource::getUrl('view', ['record' => $record->deduplicatedByDocument]);
                    }),
                TextColumn::make('child_documents_count')
                    ->label('Вложено файлов')
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Открыть')
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->color('gray')
                    ->visible(static fn (): bool => $canOpenDocument())
                    ->url(static fn (Document $record): string => DocumentResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('id')
            ->emptyStateHeading('Вложенных файлов нет')
            ->emptyStateDescription('Если документ является архивом, после распаковки здесь появится дерево извлечённых файлов.');
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    private static function visibleChildrenScope(Builder $query): Builder
    {
        return FilamentGate::visible(
            DocumentResource::class,
            $query->publicPlatform()->whereNull('removed_at'),
        );
    }
}
