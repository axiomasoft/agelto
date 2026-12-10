<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Schemas;

use App\Dto\Procurement\Ai\Extraction\StoredExtractionResult;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\Analysis;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AnalysisResultSection
{
    public static function make(bool $canListAnalyses): Section
    {
        return Section::make('Полный результат')
            ->compact()
            ->collapsible()
            ->columnSpanFull()
            ->schema(static function (Analysis $record) use ($canListAnalyses): array {
                if ($record->result === null) {
                    return [TextEntry::make('result_missing')->hiddenLabel()->state('Результат отсутствует')];
                }

                if ($record->step === AnalysisStep::Screening) {
                    $screening = $record->storedScreeningResult();

                    return $screening === null ? self::unreadableResult() : self::screening($screening, $canListAnalyses);
                }

                try {
                    $extraction = StoredExtractionResult::fromArray($record->result->all());
                } catch (InvalidArgumentException) {
                    return self::unreadableResult();
                }

                return [
                    Section::make('Публикация смет')
                        ->compact()
                        ->collapsible()
                        ->columns(2)
                        ->schema([
                            TextEntry::make('publication_run')->label('Идентификатор прогона')->state($extraction->runId->value),
                            TextEntry::make('publication_checksum')->label('Контрольная сумма публикации')->state($extraction->publicationDigest->hex),
                        ]),
                    self::schemaVersion(StoredExtractionResult::SchemaVersion),
                ];
            });
    }

    /** @return list<Section|TextEntry> */
    private static function screening(StoredScreeningResult $result, bool $canListAnalyses): array
    {
        return [
            Section::make('Что найдено в документе')
                ->compact()
                ->collapsible()
                ->columns(3)
                ->schema([
                    TextEntry::make('screening_summary')
                        ->label('О чём документ')
                        ->state($result->summary)
                        ->columnSpanFull(),
                    TextEntry::make('screening_cardinality')
                        ->label('Количество смет')->formatStateUsing(AdminPresentation::formatter(EstimateCardinality::class))
                        ->state($result->estimateCardinality)
                        ->badge(),
                    TextEntry::make('screening_confidence')
                        ->label('Уверенность классификации')
                        ->state(number_format($result->confidence * 100, 1, ',', ' ').' %'),
                    TextEntry::make('screening_page_count')
                        ->label('Оценка количества страниц')
                        ->state($result->pageCountEstimate)
                        ->placeholder('—'),
                    TextEntry::make('screening_note')
                        ->label('Пояснение к классификации')
                        ->state($result->classificationNote)
                        ->placeholder('—')
                        ->columnSpanFull(),
                    TextEntry::make('screening_tag_anchors')
                        ->label('Теги')
                        ->state($result->tags)
                        ->badge()
                        ->url(static fn (string $state): ?string => $canListAnalyses
                            ? AnalysisResource::getUrl('index', ['filters' => ['screening_tag' => ['value' => $state]]])
                            : null)
                        ->placeholder('—')
                        ->columnSpanFull(),
                ]),
            Section::make('Дальнейшая обработка')
                ->compact()
                ->collapsible()
                ->columns(3)
                ->schema([
                    TextEntry::make('screening_disposition')
                        ->label('Решение по документу')->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                        ->state($result->decision->disposition)
                        ->badge(),
                    TextEntry::make('screening_reason')
                        ->label('Причина решения')->formatStateUsing(AdminPresentation::formatter(ScreeningDecisionReason::class))
                        ->state($result->decision->reason)
                        ->badge(),
                    TextEntry::make('screening_extraction_dispatched')
                        ->label('Разбор поставлен в очередь')
                        ->state($result->decision->extractionDispatched ? 'Да' : 'Нет'),
                ]),
            self::schemaVersion(StoredScreeningResult::SchemaVersion),
        ];
    }

    private static function schemaVersion(int $version): TextEntry
    {
        return TextEntry::make('result_format_version')->label('Версия формата результата')->state($version);
    }

    /** @return list<TextEntry> */
    private static function unreadableResult(): array
    {
        return [
            TextEntry::make('result_unreadable')
                ->hiddenLabel()
                ->state('Результат сохранён в неподдерживаемом или повреждённом формате.')
                ->belowContent(Action::make('downloadOriginalResult')
                    ->label('Скачать исходный результат')
                    ->authorize(static fn (Analysis $record): bool => AnalysisResource::canView($record))
                    ->action(static function (Analysis $record): StreamedResponse {
                        abort_unless(AnalysisResource::canView($record) && $record->result !== null, 403);
                        $json = json_encode($record->result->all(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

                        return response()->streamDownload(static function () use ($json): void {
                            echo $json;
                        }, "analysis-{$record->id}-result.json", ['Content-Type' => 'application/json; charset=UTF-8']);
                    })),
        ];
    }
}
