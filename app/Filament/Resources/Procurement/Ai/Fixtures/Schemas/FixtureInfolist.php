<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Fixtures\Schemas;

use App\Filament\Resources\Procurement\Ai\DatasetExamples\DatasetExampleResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\Fixture;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FixtureInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Образец и проверенные ответы')
                    ->description('Эталонный документ используется для воспроизводимой проверки качества анализа.')
                    ->schema([
                        TextEntry::make('code')
                            ->label('Код образца'),
                        TextEntry::make('gold_navigation')
                            ->label('Проверенные ответы')
                            ->state('Открыть проверенный ответ')
                            ->url(fn (Fixture $record): ?string => FixtureResource::canView($record)
                                ? FixtureResource::getUrl('gold', ['record' => $record])
                                : null),
                        RepeatableEntry::make('datasetExamples')
                            ->label('Проверенные ответы по задачам')
                            ->schema([
                                TextEntry::make('id')
                                    ->label('Ответ')
                                    ->url(fn (mixed $record): ?string => $record instanceof DatasetExample && DatasetExampleResource::canView($record)
                                        ? DatasetExampleResource::getUrl('view', ['record' => $record])
                                        : null),
                                TextEntry::make('task')->label('Задача'),
                            ])
                            ->columns(2)
                            ->columnSpanFull(),
                        TextEntry::make('title')
                            ->label('Название документа'),
                        TextEntry::make('document_type')
                            ->label('Ожидаемый тип документа')
                            ->badge(),
                        TextEntry::make('owner_document_type')
                            ->label('Тип для настроек проверки')
                            ->badge(),
                    ])
                    ->columns(3),
                Section::make('Сведения о файле')->collapsible()->collapsed()
                    ->description('Технические сведения источника доступны для проверки происхождения, но не изменяют эталон.')
                    ->schema([
                        KeyValueEntry::make('type_profile')
                            ->label('Параметры проверки')
                            ->columnSpanFull(),
                        TextEntry::make('source_format')
                            ->label('Формат файла'),
                        TextEntry::make('size_bytes')
                            ->label('Размер, байт')
                            ->numeric(),
                        TextEntry::make('mime')
                            ->label('Тип файла (MIME)'),
                        TextEntry::make('original_filename')
                            ->label('Исходное имя файла'),
                        TextEntry::make('sha256')
                            ->label('Контрольная сумма SHA-256'),
                        TextEntry::make('storage_path')
                            ->label('Путь к файлу в хранилище'),
                    ])
                    ->columns(3),
                Section::make('Заметки к проверке')->collapsible()
                    ->description('Пометки и признак проверки помогают воспроизводить работу с эталоном.')
                    ->schema([
                        TextEntry::make('generator')
                            ->label('Генератор')
                            ->placeholder('-'),
                        TextEntry::make('cluster_id')
                            ->label('Кластер')
                            ->placeholder('-'),
                        TextEntry::make('quirks')
                            ->label('Особенности')
                            ->badge()
                            ->placeholder('-'),
                        IconEntry::make('is_verified')
                            ->label('Проверен')
                            ->boolean(),
                        TextEntry::make('notes')
                            ->label('Комментарий')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('created_at')
                            ->label('Создан')
                            ->dateTime(),
                        TextEntry::make('updated_at')
                            ->label('Обновлён')
                            ->dateTime(),
                    ])
                    ->columns(3),
            ]);
    }
}
