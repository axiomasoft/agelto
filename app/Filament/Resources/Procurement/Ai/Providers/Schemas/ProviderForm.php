<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Providers\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProviderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Подключение к AI-провайдеру')
                    ->description('Код и драйвер определяют интеграцию; адрес указывает endpoint провайдера.')
                    ->schema([
                        Textarea::make('code')
                            ->label('Код провайдера')
                            ->required()
                            ->columnSpanFull(),
                        Textarea::make('driver')
                            ->label('Тип подключения')
                            ->required()
                            ->columnSpanFull(),
                        Select::make('transport_kind')
                            ->label('Тип транспорта')
                            ->options([
                                'direct_api' => 'direct_api',
                                'agenthub_gateway' => 'agenthub_gateway',
                            ])
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('base_url')
                            ->label('Адрес API')
                            ->url()
                            ->helperText('Оставьте пустым, чтобы драйвер использовал свой стандартный endpoint.')
                            ->columnSpanFull(),
                    ]),
                Section::make('Параметры и доступность')
                    ->description('Дополнительные параметры действуют только для этого провайдера.')
                    ->schema([
                        KeyValue::make('connection_config')
                            ->label('Параметры подключения')
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Включить провайдера')
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
