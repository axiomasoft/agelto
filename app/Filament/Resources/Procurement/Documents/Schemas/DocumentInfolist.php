<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Schemas;

use App\Enums\Llm\ComplexityTier;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class DocumentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $canViewProcurement = null;
        $canOpenProcurement = static function () use (&$canViewProcurement): bool {
            return $canViewProcurement ??= ProcurementResource::canViewAny()
                && ProcurementResource::getAuthorizationResponse('view')->allowed();
        };

        $canViewDocument = null;
        $canOpenDocument = static function () use (&$canViewDocument): bool {
            return $canViewDocument ??= DocumentResource::canViewAny()
                && DocumentResource::getAuthorizationResponse('view')->allowed();
        };

        return $schema->components([
            Section::make('Документ и закупка')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('procurement.title')->label('Закупка')->columnSpanFull()
                    ->url(static fn (Document $record): ?string => $record->procurement !== null
                        && $record->procurement->registry?->platform?->is_public === true
                        && $canOpenProcurement()
                        ? ProcurementResource::getUrl('view', ['record' => $record->procurement]) : null),
                TextEntry::make('procurement.source_identity_value')->label('Номер закупки')->copyable(),
                TextEntry::make('procurement.registry.name')->label('Реестр закупки'),
                TextEntry::make('platform.name')->label('Площадка получения файла'),
                TextEntry::make('removed_at')->label('Удалён на площадке')->dateTime()->placeholder('—')
                    ->visible(fn (Document $record): bool => $record->removed_at !== null),
                TextEntry::make('parentDocument.title')->label('Родительский архив')
                    ->url(static fn (Document $record): ?string => $record->parentDocument !== null && $canOpenDocument()
                        ? DocumentResource::getUrl('view', ['record' => $record->parentDocument]) : null)
                    ->color('primary')
                    ->visible(fn (Document $record): bool => $record->parent_document_id !== null),
                TextEntry::make('archive_depth')->label('Глубина вложенности')->numeric()
                    ->visible(fn (Document $record): bool => $record->archive_depth > 0),
                TextEntry::make('deduplicatedByDocument.title')->label('Дубликат документа')
                    ->url(static fn (Document $record): ?string => $record->deduplicatedByDocument !== null && $canOpenDocument()
                        ? DocumentResource::getUrl('view', ['record' => $record->deduplicatedByDocument]) : null)
                    ->color('warning')
                    ->visible(fn (Document $record): bool => $record->deduplicated_by_document_id !== null),
                TextEntry::make('deduplication_reason')->label('Причина дедупликации')
                    ->visible(fn (Document $record): bool => filled($record->deduplication_reason)),
            ]),
            Section::make('Файл и обработка')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('extension')->label('Формат файла')->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color('gray')
                    ->placeholder('—'),
                TextEntry::make('source_download')->label('Файл на площадке')
                    ->state(fn (Document $record): ?string => DocumentResource::sourceDownloadUrl($record) === null ? null : 'Скачать')
                    ->url(fn (Document $record): ?string => DocumentResource::sourceDownloadUrl($record))
                    ->openUrlInNewTab()->placeholder('—'),
                TextEntry::make('pending_analysis')->label('Запуск анализа')->badge()
                    ->state('В очереди')
                    ->color('info')
                    ->visible(fn (Document $record): bool => app(DocumentAnalysisRequestRepository::class)->hasPending($record->id)),
                TextEntry::make('status')->label('Статус')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class)),
                TextEntry::make('currentVersion.currentAnalysisRun.screening_disposition')->label('Решение по документу')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—'),
                TextEntry::make('currentVersion.currentAnalysisRun.complexity_tier')->label('Сложность')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ComplexityTier::class))
                    ->color(AdminPresentation::colorFormatter(ComplexityTier::class))
                    ->placeholder('—'),
                TextEntry::make('currentVersion.currentAnalysisRun.analysis_track')->label('Трек анализа')->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminPresentation::analysisTrackLabel($state))
                    ->color(fn (?string $state): string => AdminPresentation::analysisTrackColor($state))
                    ->placeholder('—'),
                TextEntry::make('currentVersion.currentAnalysisRun.reused_from_run_id')->label('Reuse анализа (исходный прогон)')->badge()
                    ->color('info')
                    ->copyable()
                    ->placeholder('—'),
                TextEntry::make('estimates_count')->label('Сметы в истории анализов')->numeric(),
                TextEntry::make('filename')->label('Сохранённая копия в Agelto')
                    ->state(fn (Document $record): ?string => $record->downloadableVersion()?->filename)
                    ->url(fn (Document $record): ?string => $record->downloadableVersion() === null ? null : DocumentResource::downloadUrl($record))
                    ->visible(fn (Document $record): bool => $record->downloadableVersion() !== null),
                TextEntry::make('size')->label('Размер файла, байт')->numeric()
                    ->state(fn (Document $record): ?int => $record->downloadableVersion()?->size_bytes)
                    ->visible(fn (Document $record): bool => $record->downloadableVersion() !== null),
                TextEntry::make('last_error')->label('Последняя ошибка')->columnSpanFull()->placeholder('—')
                    ->visible(fn (Document $record): bool => filled($record->last_error)),
            ]),
        ]);
    }
}
