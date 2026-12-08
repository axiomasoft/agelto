<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Tables;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\LlmPresentation;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use AzGuard\Filament\Authorization\FilamentGate;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AnalysesTable
{
    public static function configure(Table $table): Table
    {
        // Проверяем право просмотра один раз на рендер таблицы, без N+1 canView($record) в цикле строк.
        $canViewAnalysis = null;
        $canOpenAnalysis = static function () use (&$canViewAnalysis): bool {
            return $canViewAnalysis ??= AnalysisResource::canViewAny()
                && AnalysisResource::getAuthorizationResponse('view')->allowed();
        };
        $viewUrl = static fn (Analysis $record): ?string => $canOpenAnalysis()
            ? AnalysisResource::getUrl(name: 'view', parameters: ['record' => $record])
            : null;

        return $table
            ->recordUrl($viewUrl)
            ->recordAction(null)
            ->columns([
                TextColumn::make('documentVersion.document.title')
                    ->label('Документ')
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('step')->label('Этап анализа')->formatStateUsing(AdminPresentation::formatter(AnalysisStep::class))
                    ->color('info')
                    ->badge(),
                TextColumn::make('status')->label('Статус анализа')->formatStateUsing(AdminPresentation::formatter(AnalysisStatus::class))
                    ->color(AdminPresentation::colorFormatter(AnalysisStatus::class))
                    ->badge(),
                TextColumn::make('document_type')
                    ->label('Тип документа')->formatStateUsing(AdminPresentation::formatter(AiDocumentType::class))
                    ->color(AdminPresentation::colorFormatter(AiDocumentType::class))
                    ->badge()
                    ->placeholder('-'),
                TextColumn::make('screening_cardinality')
                    ->label('Количество смет')->formatStateUsing(AdminPresentation::formatter(EstimateCardinality::class))
                    ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->estimateCardinality->value)
                    ->color('gray')
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('screening_confidence')
                    ->label('Уверенность')
                    ->state(static fn (Analysis $record): ?string => self::confidence($record))
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('screening_disposition')
                    ->label('Что дальше')->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->decision->disposition->value)
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('screening_reason')
                    ->label('Причина')->formatStateUsing(AdminPresentation::formatter(ScreeningDecisionReason::class))
                    ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->decision->reason->value)
                    ->badge()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('screening_summary')
                    ->label('О чём документ')
                    ->state(static fn (Analysis $record): ?string => $record->storedScreeningResult()?->summary)
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->placeholder('—')
                    ->searchable(query: static function (Builder $query, string $search): Builder {
                        /** @var Builder<Analysis> $query */
                        return $query->withScreeningSearch($search);
                    }),
                TextColumn::make('screening_tags')
                    ->label('Теги')
                    ->state(static fn (Analysis $record): ?string => self::tags($record))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('review_status')->label('Ручная проверка')->formatStateUsing(AdminPresentation::formatter(ReviewStatus::class))
                    ->color(AdminPresentation::colorFormatter(ReviewStatus::class))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('screening_lifecycle')
                    ->label('Актуальность результата')
                    ->state(static fn (Analysis $record): string => self::lifecycle($record))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('parent_analysis_id')
                    ->label('Предыдущий анализ')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Записано')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                AdminDateFilter::make('created_at', 'Дата анализа'),
                SelectFilter::make('document')->label('Документ закупки')->searchable()
                    ->visible(fn (): bool => DocumentResource::canViewAny())
                    ->relationship('documentVersion.document', 'title', modifyQueryUsing: static function (Builder $query): Builder {
                        /** @var Builder<Document> $query */
                        return FilamentGate::visible(DocumentResource::class, $query->procurementCatalog());
                    }),
                SelectFilter::make('step')->label('Этап анализа')
                    ->options(AdminPresentation::options(AnalysisStep::class)),
                SelectFilter::make('status')->label('Статус анализа')
                    ->options(AdminPresentation::options(AnalysisStatus::class)),
                SelectFilter::make('review_status')->label('Ручная проверка')
                    ->options(AdminPresentation::options(ReviewStatus::class)),
                SelectFilter::make('screening_document_type')
                    ->label('Тип по результату анализа')
                    ->options(LlmPresentation::documentTypeOptions())
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Analysis> $query */
                        $type = AiDocumentType::tryFrom(self::filterValue($data));

                        return $type === null ? $query : $query->withScreeningDocumentType($type);
                    }),
                SelectFilter::make('screening_cardinality')
                    ->label('Количество смет')
                    ->options(AdminPresentation::options(EstimateCardinality::class))
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Analysis> $query */
                        $cardinality = EstimateCardinality::tryFrom(self::filterValue($data));

                        return $cardinality === null ? $query : $query->withEstimateCardinality($cardinality);
                    }),
                SelectFilter::make('screening_disposition')
                    ->label('Что дальше')
                    ->options(AdminPresentation::options(ScreeningDisposition::class))
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Analysis> $query */
                        $disposition = ScreeningDisposition::tryFrom(self::filterValue($data));

                        return $disposition === null ? $query : $query->withScreeningDisposition($disposition);
                    }),
                SelectFilter::make('screening_reason')
                    ->label('Причина решения')
                    ->options(AdminPresentation::options(ScreeningDecisionReason::class))
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Analysis> $query */
                        $reason = ScreeningDecisionReason::tryFrom(self::filterValue($data));

                        return $reason === null ? $query : $query->withScreeningDecisionReason($reason);
                    }),
                Filter::make('screening_tag')
                    ->label('Точный тег')
                    ->schema([
                        TextInput::make('value')
                            ->label('Тег')
                            ->maxLength(64),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        /** @var Builder<Analysis> $query */
                        $tag = self::filterValue($data);

                        return filled($tag)
                            ? $query->withScreeningTag($tag)
                            : $query;
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Просмотр')
                    ->icon(Heroicon::Eye)
                    ->color('gray')
                    ->url($viewUrl)
                    ->authorize($canOpenAnalysis),
            ])
            ->toolbarActions([
                //
            ]);
    }

    private static function confidence(Analysis $record): ?string
    {
        $confidence = $record->storedScreeningResult()?->confidence;

        return $confidence === null ? null : number_format($confidence * 100, 1).'%';
    }

    private static function tags(Analysis $record): ?string
    {
        $screening = $record->storedScreeningResult();
        $tags = $screening === null ? [] : $screening->tags;

        if ($tags === []) {
            return null;
        }

        return implode(', ', $tags);
    }

    private static function lifecycle(Analysis $record): string
    {
        if ($record->is_shadow) {
            return 'Проверочный анализ';
        }

        return $record->superseded_at === null ? 'Актуальный' : 'Заменён';
    }

    /** @param array<mixed> $data */
    private static function filterValue(array $data): string
    {
        $value = $data['value'] ?? '';

        return is_string($value) ? $value : '';
    }
}
