<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\RelationManagers;

use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Estimates\Related\EstimateItemResource;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Таблица позиций сметы с пометками неопределённости и фильтром «только помеченные».
 * Relation manager даёт table filters, которых нет у RepeatableEntry инфолиста.
 */
class ItemsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = EstimateItemResource::class;

    protected static string $relationship = 'items';

    protected static ?string $title = 'Позиции сметы';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('section')->orderBy('row_index'))
            ->columns([
                TextColumn::make('row_index')
                    ->label('№'),
                TextColumn::make('section.title')
                    ->label('Раздел')
                    ->placeholder('-')
                    ->visibleFrom('md'),
                TextColumn::make('name')
                    ->label('Работа или материал')
                    ->wrap()
                    ->lineClamp(3)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('unit')
                    ->label('Ед. изм.')
                    ->placeholder('-')
                    ->visibleFrom('md'),
                TextColumn::make('quantity')
                    ->label('Кол-во')
                    ->numeric()
                    ->placeholder('-')
                    ->visibleFrom('md'),
                TextColumn::make('unit_price_curr')
                    ->label('Цена за единицу')
                    ->money(fn (): string => $this->estimateCurrency())
                    ->placeholder('-')
                    ->visibleFrom('md'),
                TextColumn::make('total_price_curr')
                    ->label('Стоимость')
                    ->money(fn (): string => $this->estimateCurrency())
                    ->placeholder('-'),
                TextColumn::make('quality')
                    ->label('Замечания')
                    ->state(fn (Item $record): array => self::qualityLines($record))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->filters([
                Filter::make('marked')
                    ->label('Только помеченные')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('quality')),
                SelectFilter::make('quality_reason')
                    ->label('Причина пометки')
                    ->options(collect(RowQualityReason::cases())
                        ->mapWithKeys(static fn (RowQualityReason $reason): array => [$reason->value => $reason->label()])
                        ->all())
                    ->query(function (Builder $query, array $data): Builder {
                        $reason = $data['value'] ?? null;

                        if (! is_string($reason) || $reason === '') {
                            return $query;
                        }

                        return $query->where(function (Builder $query) use ($reason): void {
                            $query
                                ->whereJsonContains('quality->validator->reasons', $reason)
                                ->orWhere('quality->model->reason', $reason);
                        });
                    }),
            ])
            ->headerActions([
                //
            ])
            ->recordActions([
                //
            ])
            ->toolbarActions([
                //
            ]);
    }

    private function estimateCurrency(): string
    {
        $owner = $this->ownerRecord ?? null;

        if ($owner instanceof Estimate && is_string($owner->currency) && trim($owner->currency) !== '') {
            return trim($owner->currency);
        }

        return 'RUB';
    }

    /**
     * Оператор различает происхождение пометки по подписям «не прочитано моделью»
     * и «нашла проверка сметы».
     *
     * @return list<string>
     */
    private static function qualityLines(Item $record): array
    {
        $quality = $record->quality;

        if ($quality === null) {
            return [];
        }

        $lines = [];

        $model = $quality->get('model');

        if (is_array($model)) {
            $reasonValue = $model['reason'] ?? null;

            if (is_string($reasonValue) && $reasonValue !== '') {
                $reasonLabel = RowQualityReason::tryFrom($reasonValue)?->label() ?? $reasonValue;
                $fields = collect(self::stringList($model['fields'] ?? null))
                    ->map(static fn (string $field): string => EstimateRow::fieldLabel($field))
                    ->implode(', ');

                $lines[] = $fields !== ''
                    ? "Не прочитано моделью: {$reasonLabel} ({$fields})"
                    : "Не прочитано моделью: {$reasonLabel}";
            }
        }

        $validator = $quality->get('validator');

        if (is_array($validator)) {
            $reasons = collect(self::stringList($validator['reasons'] ?? null))
                ->filter(static fn (string $reason): bool => $reason !== '')
                ->map(static fn (string $reason): string => RowQualityReason::tryFrom($reason)?->label() ?? $reason)
                ->implode(', ');

            $notes = array_values(array_filter(
                self::stringList($validator['notes'] ?? null),
                static fn (string $note): bool => trim($note) !== '',
            ));

            if ($reasons !== '' && $notes !== []) {
                $lines[] = "Нашла проверка сметы: {$reasons} — ".implode('; ', $notes);
            } elseif ($reasons !== '') {
                $lines[] = "Нашла проверка сметы: {$reasons}";
            } elseif ($notes !== []) {
                $lines[] = 'Нашла проверка сметы: '.implode('; ', $notes);
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $result[] = $entry;
            }
        }

        return $result;
    }
}
