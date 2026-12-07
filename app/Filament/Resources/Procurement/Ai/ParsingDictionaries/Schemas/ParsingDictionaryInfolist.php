<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Schemas;

use App\Models\Llm\ParsingDictionary;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class ParsingDictionaryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Паспорт словаря')
                    ->schema([
                        TextEntry::make('code')->label('Код словаря'),
                        TextEntry::make('title')->label('Название'),
                        TextEntry::make('kind')
                            ->label('Назначение')
                            ->formatStateUsing(static fn (?string $state): ?string => $state === null ? null : (ParsingDictionary::KINDS[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('document_type')->label('Для документов')->badge(),
                        TextEntry::make('applies_to_steps')
                            ->label('Шаги промпта')
                            ->badge()
                            ->placeholder('Не привязан к шагам промпта'),
                        TextEntry::make('sort_order')->label('Порядок сортировки'),
                        IconEntry::make('is_active')->label('Активен')->boolean(),
                        TextEntry::make('description')
                            ->label('Описание')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }
}
