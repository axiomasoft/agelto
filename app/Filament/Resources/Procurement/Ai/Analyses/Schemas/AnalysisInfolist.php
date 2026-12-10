<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Schemas;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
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
                            ->placeholder('-'),
                        TextEntry::make('review_status')
                            ->label('Ручная проверка')->formatStateUsing(AdminPresentation::formatter(ReviewStatus::class))
                            ->badge(),
                        TextEntry::make('reviewedBy.name')
                            ->label('Проверил')
                            ->placeholder('-'),
                        TextEntry::make('reviewed_at')
                            ->label('Проверено')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('operator_comment')
                            ->label('Комментарий оператора')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('parent_analysis_id')
                            ->label('Предыдущий анализ')
                            ->placeholder('-'),
                        TextEntry::make('superseded_at')
                            ->label('Заменён (дата)')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('screening_lifecycle')
                            ->label('Актуальность результата')
                            ->state(static fn (Analysis $record): string => self::lifecycle($record))
                            ->badge(),
                    ])
                    ->columns(3),
                Section::make('Что найдено в документе')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('screening_summary')
                            ->label('О чём документ')
                            ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->summary)
                            ->placeholder('Сводка по документу отсутствует')
                            ->columnSpanFull(),
                        TextEntry::make('screening_cardinality')
                            ->label('Количество смет')->formatStateUsing(AdminPresentation::formatter(EstimateCardinality::class))
                            ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->estimateCardinality->value)
                            ->badge()
                            ->placeholder('—'),
                        TextEntry::make('screening_confidence')
                            ->label('Уверенность')
                            ->state(static fn (Analysis $record): ?string => self::confidence($record))
                            ->placeholder('—'),
                        TextEntry::make('screening_note')
                            ->label('Примечание классификации')
                            ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->classificationNote)
                            ->placeholder('—'),
                        RepeatableEntry::make('screening_tag_anchors')
                            ->label('Теги')
                            ->state(static fn (Analysis $record): array => self::tagAnchors($record))
                            ->schema([
                                TextEntry::make('tag')
                                    ->label('Тег')
                                    ->badge()
                                    ->url(static fn (string $state): ?string => $canListAnalyses
                                        ? AnalysisResource::getUrl('index', ['filters' => ['screening_tag' => ['value' => $state]]])
                                        : null),
                            ])
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make('Дальнейшая обработка')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('screening_disposition')
                            ->label('Решение по документу')->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                            ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->decision->disposition->value)
                            ->badge()
                            ->placeholder('—'),
                        TextEntry::make('screening_reason')
                            ->label('Причина')->formatStateUsing(AdminPresentation::formatter(ScreeningDecisionReason::class))
                            ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->decision->reason->value)
                            ->badge()
                            ->placeholder('—'),
                        TextEntry::make('screening_extraction_dispatched')
                            ->label('Разбор поставлен в очередь')
                            ->state(static fn (Analysis $record): ?string => self::extractionDispatched($record))
                            ->placeholder('—'),
                    ])
                    ->columnSpanFull(),
                Section::make('Сметы и диагностика')
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        TextEntry::make('last_error')
                            ->label('Последняя ошибка')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('result')
                            ->label('Полный результат (JSON)')
                            ->state(static fn (Analysis $record): ?string => $record->result === null
                                ? null
                                : json_encode($record->result->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        RepeatableEntry::make('estimates')
                            ->label('Сметы')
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
            && Document::query()->procurementCatalog()->whereKey($document->id)->exists()
            ? DocumentResource::getUrl('view', ['record' => $document])
            : null;
    }

    private static function confidence(Analysis $record): ?string
    {
        $confidence = $record->storedScreeningResult()?->confidence;

        return $confidence === null ? null : number_format($confidence * 100, 1).'%';
    }

    /**
     * @return list<array{tag: string}>
     */
    private static function tagAnchors(Analysis $record): array
    {
        $screening = $record->storedScreeningResult();
        $tags = $screening === null ? [] : $screening->tags;

        return array_map(static fn (string $tag): array => ['tag' => $tag], $tags);
    }

    private static function extractionDispatched(Analysis $record): ?string
    {
        $value = $record->storedScreeningResult()?->decision->extractionDispatched;

        return $value === null ? null : ($value ? 'да' : 'нет');
    }

    private static function lifecycle(Analysis $record): string
    {
        return $record->superseded_at === null ? 'Актуальный' : 'Заменён';
    }
}
