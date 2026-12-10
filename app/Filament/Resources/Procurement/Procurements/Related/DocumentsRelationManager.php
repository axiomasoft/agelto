<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Related;

use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use AzGuard\Filament\Authorization\FilamentGate;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DocumentsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = ProcurementDocumentResource::class;

    protected static string $relationship = 'documents';

    protected static ?string $title = 'Документы';

    public static function getBadge(Model $ownerRecord, string $pageClass): string
    {
        assert($ownerRecord instanceof Procurement);

        $documents = $ownerRecord->documents()->getQuery()->procurementCatalog();

        return (string) FilamentGate::visible(ProcurementDocumentResource::class, $documents)->count();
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
                return $query->procurementCatalog()->with(['parentDocument', 'deduplicatedByDocument', 'latestVersion', 'currentVersion.currentAnalysisRun']);
            })
            ->recordTitleAttribute('title')
            ->columns([
                TextColumn::make('title')
                    ->label('Название документа')
                    ->searchable()
                    ->wrap()
                    ->description(fn (Document $record): ?string => $record->parentDocument !== null
                        ? 'Из архива (ур. '.$record->archive_depth.'): '.$record->parentDocument->title
                        : null)
                    ->placeholder('Без названия'),
                TextColumn::make('extension')
                    ->label('Формат')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color('gray')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                DocumentResource::downloadColumn(),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('currentVersion.currentAnalysisRun.screening_disposition')
                    ->label('Решение')
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—')
                    ->badge(),
                TextColumn::make('currentVersion.currentAnalysisRun.analysis_track')
                    ->label('Трек')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminPresentation::analysisTrackLabel($state))
                    ->color(fn (?string $state): string => AdminPresentation::analysisTrackColor($state))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('dedup_reuse_status')
                    ->label('Дедуп / Reuse')
                    ->badge()
                    ->state(static function (Document $record): ?string {
                        if ($record->deduplicated_by_document_id !== null) {
                            return 'Дубль #'.$record->deduplicated_by_document_id;
                        }
                        $reusedFrom = $record->currentVersion?->currentAnalysisRun?->getAttribute('reused_from_run_id');

                        return is_string($reusedFrom) && $reusedFrom !== '' ? 'Reuse анализа' : null;
                    })
                    ->color(static fn (Document $record): string => $record->deduplicated_by_document_id !== null ? 'gray' : 'info')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('latestVersion.filename')
                    ->label('Имя скачанного файла')
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(static fn (Document $record): ?string => $canOpenDocument()
                ? DocumentResource::getUrl('view', ['record' => $record]) : null)
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Документы пока не найдены')
            ->emptyStateDescription('Здесь появятся приложения к закупке, полученные вместе с её карточкой.');
    }
}
