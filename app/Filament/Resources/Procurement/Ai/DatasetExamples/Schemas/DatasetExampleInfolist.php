<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\DatasetExamples\Schemas;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\DatasetExample;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class DatasetExampleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Документ и проверка')
                ->description('Снимок связывает эталонный документ с проверенным результатом AI и его происхождением.')
                ->schema([
                    TextEntry::make('fixture.code')->label('Код образца')->placeholder('—')
                        ->url(fn (DatasetExample $record): ?string => $record->fixture !== null && FixtureResource::canView($record->fixture)
                            ? FixtureResource::getUrl('view', ['record' => $record->fixture])
                            : null),
                    TextEntry::make('documentVersion.document.title')->label('Документ')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('analysis.id')->label('Результат анализа')->placeholder('—')
                        ->url(fn (DatasetExample $record): ?string => $record->analysis !== null && AnalysisResource::canView($record->analysis)
                            ? AnalysisResource::getUrl('view', ['record' => $record->analysis])
                            : null),
                    TextEntry::make('task')->label('Что проверяли')->formatStateUsing(AdminPresentation::formatter(AnalysisStep::class))->badge(),
                    TextEntry::make('document_type')->label('Тип документа')->formatStateUsing(AdminPresentation::formatter(AiDocumentType::class))->badge(),
                    TextEntry::make('source')->label('Источник')->badge(),
                    TextEntry::make('version')->label('Версия'),
                    TextEntry::make('verifiedBy.name')->label('Проверил')->placeholder('—'),
                    TextEntry::make('verified_at')->label('Проверено')->dateTime()->placeholder('—'),
                    TextEntry::make('created_at')->label('Создан')->dateTime(),
                ])
                ->columns(3),
        ]);
    }
}
