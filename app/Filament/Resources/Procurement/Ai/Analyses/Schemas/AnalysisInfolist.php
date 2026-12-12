<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Schemas;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AnalysisInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $canListAnalyses = AnalysisResource::canViewAny();
        $canViewFixture = null;
        $canOpenFixture = static function () use (&$canViewFixture): bool {
            return $canViewFixture ??= FixtureResource::canViewAny()
                && FixtureResource::getAuthorizationResponse('view')->allowed();
        };

        $canViewEstimate = null;
        $canOpenEstimate = static function () use (&$canViewEstimate): bool {
            return $canViewEstimate ??= EstimateResource::canViewAny()
                && EstimateResource::getAuthorizationResponse('view')->allowed();
        };

        return $schema
            ->components([
                Section::make('Результат анализа')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('documentVersion.document.title')
                            ->label('Документ')
                            ->url(fn (Analysis $record): ?string => self::documentUrl($record))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('documentVersion.document.fixture.code')
                            ->label('Эталон')
                            ->placeholder('—')
                            ->visible(fn (Analysis $record): bool => $record->documentVersion?->document?->fixture !== null)
                            ->url(static fn (Analysis $record): ?string => $record->documentVersion?->document?->fixture !== null && $canOpenFixture()
                                ? FixtureResource::getUrl('view', ['record' => $record->documentVersion->document->fixture])
                                : null),
                        TextEntry::make('step')
                            ->label('Этап анализа')->formatStateUsing(AdminPresentation::formatter(AnalysisStep::class))
                            ->badge(),
                        TextEntry::make('status')
                            ->label('Статус анализа')->formatStateUsing(AdminPresentation::formatter(AnalysisStatus::class))
                            ->badge(),
                        TextEntry::make('document_type')
                            ->label('Тип документа')->formatStateUsing(AdminPresentation::formatter(AiDocumentType::class))
                            ->placeholder('-')
                            ->visible(fn (Analysis $record): bool => $record->document_type !== null),
                        TextEntry::make('review_status')
                            ->label('Ручная проверка')->formatStateUsing(AdminPresentation::formatter(ReviewStatus::class))
                            ->badge(),
                        TextEntry::make('reviewedBy.name')
                            ->label('Проверил')
                            ->placeholder('-')
                            ->visible(fn (Analysis $record): bool => $record->reviewed_at !== null),
                        TextEntry::make('reviewed_at')
                            ->label('Проверено')
                            ->dateTime()
                            ->placeholder('-')
                            ->visible(fn (Analysis $record): bool => $record->reviewed_at !== null),
                        TextEntry::make('operator_comment')
                            ->label('Комментарий оператора')
                            ->placeholder('-')
                            ->columnSpanFull()
                            ->visible(fn (Analysis $record): bool => filled($record->getAttribute('operator_comment'))),
                        TextEntry::make('parent_analysis_id')
                            ->label('Предыдущий анализ')
                            ->placeholder('-')
                            ->visible(fn (Analysis $record): bool => $record->parent_analysis_id !== null),
                        TextEntry::make('superseded_at')
                            ->label('Заменён (дата)')
                            ->dateTime()
                            ->placeholder('-')
                            ->visible(fn (Analysis $record): bool => $record->superseded_at !== null),
                        TextEntry::make('screening_lifecycle')
                            ->label('Актуальность результата')
                            ->state(static fn (Analysis $record): string => self::lifecycle($record))
                            ->badge()
                            ->visible(fn (Analysis $record): bool => $record->superseded_at !== null),
                    ])
                    ->columns(3),
                TextEntry::make('last_error')
                    ->label('Последняя ошибка')
                    ->placeholder('-')
                    ->columnSpanFull()
                    ->visible(fn (?Analysis $record): bool => $record !== null && filled($record->getAttribute('last_error'))),
                AnalysisResultSection::make($canListAnalyses),
                Section::make('Сметы')
                    ->columnSpanFull()
                    ->visible(fn (?Analysis $record): bool => $record?->estimates->isNotEmpty() ?? false)
                    ->schema([
                        RepeatableEntry::make('estimates')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('ordinal')
                                    ->label('Порядковый номер')
                                    ->url(static fn (Estimate $record): ?string => $record->platform?->is_public === true && $canOpenEstimate()
                                        ? EstimateResource::getUrl('view', ['record' => $record])
                                        : null),
                                TextEntry::make('estimate_number')->label('Номер сметы')->placeholder('-'),
                                TextEntry::make('validation_status')->label('Проверка сметы')->formatStateUsing(AdminPresentation::formatter(EstimateValidationStatus::class))->badge(),
                                TextEntry::make('rows_extracted')->label('Позиций извлечено'),
                                TextEntry::make('rows_expected')->label('Позиций ожидалось'),
                            ])
                            ->columns(5)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function documentUrl(Analysis $record): ?string
    {
        $document = $record->documentVersion?->document;

        return $document !== null
            && DocumentResource::canViewAny()
            && DocumentResource::getAuthorizationResponse('view')->allowed()
            && app(DocumentActionRepository::class)->inCatalog($document->id)
            ? DocumentResource::getUrl('view', ['record' => $document])
            : null;
    }

    private static function lifecycle(Analysis $record): string
    {
        return $record->superseded_at === null ? 'Актуальный' : 'Заменён';
    }
}
