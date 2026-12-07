<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Registries\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class RegistryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Источник реестра')
                    ->description('Реестр принадлежит площадке и задаёт источник, из которого создаются задания сбора.')
                    ->schema([
                        TextInput::make('uuid')
                            ->label('Внутренний идентификатор')
                            ->hidden()
                            ->dehydrated(false),
                        Select::make('platform_id')
                            ->label('Площадка')
                            ->relationship('platform', 'name')
                            ->disabled(fn (?Model $record): bool => $record !== null)
                            ->dehydrated(fn (?Model $record): bool => $record === null)
                            ->required(fn (?Model $record): bool => $record === null),
                        TextInput::make('code')
                            ->label('Код реестра')
                            ->disabled(fn (?Model $record): bool => $record !== null)
                            ->dehydrated(fn (?Model $record): bool => $record === null)
                            ->helperText('Системный код реестра — изменение вручную недоступно.')
                            ->required(fn (?Model $record): bool => $record === null),
                        TextInput::make('name')
                            ->label('Название реестра')
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('Параметры реестра')
                    ->description('Технические настройки адаптера. Изменяйте только при точной уверенности в формате параметров.')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        KeyValue::make('settings')
                            ->label('Дополнительные параметры')
                            ->helperText('Указывайте только параметры, которые поддерживает адаптер выбранной площадки.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
