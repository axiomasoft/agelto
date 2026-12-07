<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\RelationManagers;

use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Related\ParsingDictionaryEntryResource;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use AzGuard\Filament\Concerns\AuthorizesRelationManager;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use InvalidArgumentException;

/**
 * Управление записями словаря (`canonical_key`, `aliases`, `match_mode`) с проверкой `SafeRegex`.
 */
class EntriesRelationManager extends RelationManager
{
    use AuthorizesRelationManager;

    protected static ?string $azguardResource = ParsingDictionaryEntryResource::class;

    protected static string $relationship = 'entries';

    protected static ?string $title = 'Записи словаря';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('canonical_key')
                    ->label('Канонический ключ')
                    ->required()
                    ->maxLength(128)
                    ->unique(
                        table: ParsingDictionaryEntry::class,
                        column: 'canonical_key',
                        ignoreRecord: true,
                        modifyRuleUsing: function (Unique $rule): Unique {
                            /** @var ParsingDictionary $owner */
                            $owner = $this->getOwnerRecord();

                            return $rule->where('dictionary_id', $owner->id);
                        },
                    ),
                Select::make('match_mode')
                    ->label('Режим сопоставления')
                    ->options(ParsingDictionaryEntry::MATCH_MODES)
                    ->default('semantic')
                    ->required()
                    ->live(),
                TextInput::make('sort_order')
                    ->label('Порядок')
                    ->numeric()
                    ->default(100)
                    ->required(),
                Toggle::make('is_active')
                    ->label('Активна')
                    ->default(true)
                    ->required(),
                TagsInput::make('aliases')
                    ->label('Синонимы / паттерны')
                    ->required()
                    ->columnSpanFull()
                    ->rules([fn (Get $get): Closure => self::regexAliasesRule($get)]),
                Textarea::make('description')
                    ->label('Пояснение для оператора и LLM')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('canonical_key')
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('canonical_key')
                    ->label('Ключ')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('match_mode')
                    ->label('Режим')
                    ->formatStateUsing(static fn (?string $state): ?string => $state === null ? null : (ParsingDictionaryEntry::MATCH_MODES[$state] ?? $state))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('aliases')
                    ->label('Синонимы / паттерны')
                    ->badge()
                    ->wrap(),
                TextColumn::make('description')
                    ->label('Пояснение')
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(static fn (?string $state): ?string => $state)
                    ->visibleFrom('md'),
                TextColumn::make('sort_order')
                    ->label('Порядок')
                    ->numeric()
                    ->sortable()
                    ->visibleFrom('md'),
                IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('match_mode')
                    ->label('Режим')
                    ->options(ParsingDictionaryEntry::MATCH_MODES),
                TernaryFilter::make('is_active')
                    ->label('Активность'),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private static function regexAliasesRule(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if ($get('match_mode') !== 'regex') {
                return;
            }

            if (! is_array($value) || $value === []) {
                $fail('Для режима regex укажите хотя бы одно регулярное выражение.');

                return;
            }

            foreach ($value as $pattern) {
                if (! is_string($pattern)) {
                    $fail('Каждое регулярное выражение должно быть строкой.');

                    return;
                }

                try {
                    SafeRegex::assertSafeBody($pattern);
                } catch (InvalidArgumentException $exception) {
                    $fail("Небезопасное или некорректное выражение «{$pattern}»: {$exception->getMessage()}");

                    return;
                }
            }
        };
    }
}
