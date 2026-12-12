<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Schemas;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Filament\Support\LlmPresentation;
use App\Models\Llm\ParsingDictionary;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use ControLlm\Domain\Enums\DocumentTypeScope;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ParsingDictionaryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Основные параметры словаря')
                    ->description('Код, назначение и привязка словаря к типу документа и шагам промпта.')
                    ->schema([
                        TextInput::make('code')
                            ->label('Код словаря')
                            ->required()
                            ->maxLength(128)
                            ->unique(ignoreRecord: true),
                        TextInput::make('title')
                            ->label('Название')
                            ->required()
                            ->maxLength(255),
                        Select::make('kind')
                            ->label('Назначение')
                            ->options(ParsingDictionary::KINDS)
                            ->required(),
                        Select::make('document_type')
                            ->label('Для документов')
                            ->options([
                                DocumentTypeScope::Any->value => LlmPresentation::documentType(DocumentTypeScope::Any),
                                ...LlmPresentation::documentTypeOptions(),
                            ])
                            ->default(DocumentTypeScope::Any->value)
                            ->live()
                            ->required(),
                        Select::make('applies_to_steps')
                            ->label('Шаги промпта')
                            ->multiple()
                            ->options(function (Get $get): array {
                                $value = $get('document_type');
                                $documentType = is_string($value) ? AiDocumentType::tryFrom($value) : null;

                                return LlmPresentation::promptStepOptions(
                                    steps: app(DocumentAnalyzerRegistry::class)->promptStepsFor($documentType ?? DocumentTypeScope::Any),
                                );
                            })
                            ->columnSpanFull(),
                        Textarea::make('description')
                            ->label('Описание')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Порядок и активность')
                    ->description('Порядок сортировки гарантирует детерминированный rules_hash для кэширования промпта.')
                    ->schema([
                        TextInput::make('sort_order')
                            ->label('Порядок сортировки')
                            ->numeric()
                            ->default(100)
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Активен')
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
