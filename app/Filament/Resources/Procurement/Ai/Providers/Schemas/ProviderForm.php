<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Providers\Schemas;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Models\Llm\Provider;
use Closure;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use InvalidArgumentException;

class ProviderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Подключение к AI-провайдеру')
                    ->description('Код и драйвер определяют интеграцию; адрес указывает endpoint провайдера.')
                    ->schema([
                        TextInput::make('code')
                            ->label('Код провайдера')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9][a-z0-9_-]{0,63}$/')
                            ->unique(table: Provider::class, column: 'code', ignoreRecord: true)
                            ->columnSpanFull(),
                        TextInput::make('driver')
                            ->label('Тип подключения')
                            ->required()
                            ->maxLength(64)
                            ->columnSpanFull(),
                        Select::make('transport_kind')
                            ->label('Тип транспорта')
                            ->options([
                                'direct_api' => 'direct_api',
                                'agenthub_gateway' => 'agenthub_gateway',
                            ])
                            ->default('direct_api')
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('base_url')
                            ->label('Адрес API')
                            ->url()
                            ->maxLength(2048)
                            ->rules([
                                static function (): Closure {
                                    return static function (string $attribute, mixed $value, Closure $fail): void {
                                        if (blank($value)) {
                                            return;
                                        }

                                        if (! is_string($value)) {
                                            $fail('Адрес API должен быть строкой.');

                                            return;
                                        }

                                        try {
                                            new SafeUrl($value);
                                        } catch (InvalidArgumentException) {
                                            $fail('Адрес API должен быть корректным HTTP(S) URL без учётных данных и фрагмента.');
                                        }
                                    };
                                },
                            ])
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
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
