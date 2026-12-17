<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Schemas;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class EstimateInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $canViewProcurement = null;
        $canOpenProcurement = static function () use (&$canViewProcurement): bool {
            return $canViewProcurement ??= ProcurementResource::canViewAny()
                && ProcurementResource::getAuthorizationResponse('view')->allowed();
        };

        $canViewAnalysis = null;
        $canOpenAnalysis = static function () use (&$canViewAnalysis): bool {
            return $canViewAnalysis ??= AnalysisResource::canViewAny()
                && AnalysisResource::getAuthorizationResponse('view')->allowed();
        };

        return $schema
            ->components([
                View::make('filament.estimates.content')->viewData(fn (Estimate $record): array => ['estimate' => $record])->columnSpanFull(),
                Section::make('Сведения о смете')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('title')
                            ->label('Номер сметы'),
                        TextEntry::make('total_amount')
                            ->label('Сумма сметы')
                            ->money(fn (Estimate $record): ?string => $record->currency)
                            ->placeholder('—'),
                        TextEntry::make('source_sheet_name')
                            ->label('Лист в документе')
                            ->placeholder('—'),
                        TextEntry::make('procurement.title')
                            ->label('Закупка')
                            ->placeholder('-')
                            ->url(static fn (Estimate $record): ?string => $record->procurement?->registry?->platform?->is_public === true
                                && $canOpenProcurement()
                                ? ProcurementResource::getUrl('view', ['record' => $record->procurement])
                                : null)
                            ->columnSpanFull(),
                        TextEntry::make('documentVersion.document.title')
                            ->label('Документ')
                            ->color('primary')
                            ->url(static fn (Estimate $record): ?string => ($document = $record->documentVersion?->document) && DocumentResource::canView($document) && app(DocumentTableRepository::class)->containsDocument(DocumentResource::ownerVisibilityQuery(), $document->id)
                                ? DocumentResource::getUrl('view', ['record' => $document]) : null)
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('analysis.id')
                            ->label('Результат анализа')
                            ->placeholder('-')
                            ->url(static fn (Estimate $record): ?string => $record->analysis !== null && $canOpenAnalysis()
                                ? AnalysisResource::getUrl('view', ['record' => $record->analysis])
                                : null),
                        TextEntry::make('validation_status')
                            ->label('Проверка сметы')->formatStateUsing(AdminPresentation::formatter(EstimateValidationStatus::class))
                            ->badge(),
                        TextEntry::make('rows_extracted')
                            ->label('Позиций извлечено')
                            ->placeholder('-'),
                        TextEntry::make('rows_expected')
                            ->label('Позиций ожидалось')
                            ->placeholder('-'),
                    ])
                    ->columns(3),
                Section::make('Замечания по смете')
                    ->collapsible()
                    ->collapsed()
                    ->columnSpanFull()
                    ->schema([
                        // Пометка уровня сметы — сигнал
                        // валидатора, не адресующий конкретную строку (полнота, grand total).
                        TextEntry::make('validation_notes')
                            ->label('Замечания к смете')
                            ->state(static fn (Estimate $record): ?string => AdminPresentation::prettyJson($record->validation_notes?->all()))
                            ->formatStateUsing(static fn (?string $state): ?HtmlString => AdminPresentation::jsonPreBlock($state))
                            ->placeholder('—')
                            ->columnSpanFull(),
                        TextEntry::make('created_at')
                            ->label('Создана')
                            ->dateTime(),
                        TextEntry::make('updated_at')
                            ->label('Обновлена')
                            ->dateTime(),
                    ])
                    ->columns(2),
            ]);
    }
}
