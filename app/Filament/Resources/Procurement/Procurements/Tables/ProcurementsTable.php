<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Tables;

use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Procurements\Filters\OrganizationFilter;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Platform\PlatformCatalogRepository;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProcurementsTable
{
    public static function configure(Table $table, bool $includeOrganizationFilter = true): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Название закупки')
                    ->placeholder('Без названия')
                    ->description(fn (Procurement $record): string => $record->source_identity_value)
                    ->searchable(['title', 'source_identity_value'])
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('status')->label('Статус закупки')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ProcurementStatus::class))
                    ->color(AdminPresentation::colorFormatter(ProcurementStatus::class)),
                TextColumn::make('initial_price')
                    ->label('Начальная цена')
                    ->money(fn (Procurement $record): ?string => $record->currency)
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('published_at')
                    ->label('Опубликована')
                    ->date('d.m.Y')
                    ->sortable(),
                TextColumn::make('processing')
                    ->label('Обработка')
                    ->badge()
                    ->state(fn (Procurement $record): array => self::processingBadges($record))
                    ->color(fn (string $state): string => self::processingBadgeColor($state)),
                TextColumn::make('registry.name')
                    ->label('Реестр площадки')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('uuid')
                    ->label('Внутренний идентификатор')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersFormColumns(2)
            ->filtersFormWidth(Width::TwoExtraLarge)
            ->filters([
                SelectFilter::make('registry_id')->label('Закон / реестр')->multiple()->searchable()
                    ->options(fn (): array => app(PlatformCatalogRepository::class)->publicRegistries()),
                SelectFilter::make('platform_id')->label('Площадка')->multiple()->searchable()
                    ->options(fn (): array => app(PlatformCatalogRepository::class)->publicPlatforms()),
                SelectFilter::make('status')->label('Статус закупки')->multiple()->options(AdminPresentation::options(ProcurementStatus::class))->columnSpanFull(),
                ...($includeOrganizationFilter ? [OrganizationFilter::make()] : []),
                SelectFilter::make('detail_state')
                    ->label('Получение карточки')
                    ->options([
                        'not_fetched' => 'Карточка не получена',
                        'fetched' => 'Карточка получена',
                        'in_queue' => 'В очереди / загружается',
                        'deferred' => 'Отложено',
                        'blocked' => 'Приостановлено / ошибка',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'not_fetched' => $query->whereNull('published_snapshot.detail_fetched_at'),
                        'fetched' => $query->whereNotNull('published_snapshot.detail_fetched_at'),
                        'in_queue' => $query->whereIn('detail_work.detail_work_state', ['ready', 'admitted', 'running']),
                        'deferred' => $query->where('detail_work.detail_work_state', 'deferred'),
                        'blocked' => $query->whereIn('detail_work.detail_work_state', ['blocked', 'failed_item']),
                        default => $query,
                    }),
                TernaryFilter::make('has_documents')
                    ->label('Документы')
                    ->trueLabel('Есть документы')
                    ->falseLabel('Без документов')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('documents', fn (Builder $q): Builder => $q->whereNull('removed_at')),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('documents', fn (Builder $q): Builder => $q->whereNull('removed_at')),
                    ),
                TernaryFilter::make('has_estimates')
                    ->label('Сметы')
                    ->trueLabel('Есть сметы')
                    ->falseLabel('Без смет')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('estimates'),
                        false: fn (Builder $query): Builder => $query->doesntHave('estimates'),
                    ),
                AdminDateFilter::make('prc_procurements.published_at', 'Дата публикации', 'published_at')->columnSpanFull()->columns(2),
                self::priceFilter(),
            ])
            ->defaultSort('published_at', 'desc')
            // The resource query already filters viewable rows; the destination rechecks access.
            ->recordUrl(fn (Procurement $record): string => ProcurementResource::getUrl('view', ['record' => $record]));
    }

    /** @return list<string> */
    private static function processingBadges(Procurement $record): array
    {
        $badges = [];

        $workState = $record->getAttribute('detail_work_state');
        $fetchedAt = $record->getAttribute('detail_fetched_at');

        $badges[] = match (true) {
            $fetchedAt !== null || $workState === 'succeeded' => 'Карточка получена',
            $workState === 'running' => 'Карточка: загружается',
            $workState === 'ready', $workState === 'admitted' => 'Карточка: в очереди',
            $workState === 'deferred' => 'Карточка: отложено',
            $workState === 'blocked' => 'Карточка: пауза',
            $workState === 'failed_item' => 'Карточка: ошибка',
            $workState === 'cancelled', $workState === 'superseded' => 'Карточка: отменено',
            default => 'Карточка не получена',
        };

        $documentsCount = $record->documents_count ?? 0;
        if ($documentsCount > 0) {
            $badges[] = "Документы: {$documentsCount}";
        }

        $estimatesCount = $record->estimates_count ?? 0;
        if ($estimatesCount > 0) {
            $badges[] = "Сметы: {$estimatesCount}";
        }

        if ($record->ignored_at !== null) {
            $badges[] = 'Исключена';
        }

        return $badges;
    }

    private static function processingBadgeColor(string $state): string
    {
        return match (true) {
            $state === 'Карточка получена' => 'success',
            $state === 'Карточка: загружается' => 'info',
            $state === 'Карточка: отложено' => 'warning',
            $state === 'Карточка: пауза', $state === 'Карточка: ошибка' => 'danger',
            str_starts_with($state, 'Документы:') => 'info',
            str_starts_with($state, 'Сметы:') => 'success',
            default => 'gray',
        };
    }

    private static function priceFilter(): Filter
    {
        return Filter::make('initial_price')->label('Начальная цена')->columnSpanFull()->columns(2)
            ->schema([
                TextInput::make('min')->label('Начальная цена от')->numeric()->minValue(0),
                TextInput::make('max')->label('Начальная цена до')->numeric()->minValue(0),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $min = self::amount($data['min'] ?? null);
                $max = self::amount($data['max'] ?? null);

                return $query
                    ->when($min !== null, fn (Builder $query): Builder => $query->where('initial_price', '>=', $min))
                    ->when($max !== null, fn (Builder $query): Builder => $query->where('initial_price', '<=', $max));
            })
            ->indicateUsing(function (array $data): array {
                $min = self::amount($data['min'] ?? null);
                $max = self::amount($data['max'] ?? null);

                return array_values(array_filter([
                    $min === null ? null : Indicator::make('Начальная цена от '.$min)->removeField('min'),
                    $max === null ? null : Indicator::make('Начальная цена до '.$max)->removeField('max'),
                ]));
            });
    }

    private static function amount(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $amount = (string) $value;

        return preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount) === 1 ? $amount : null;
    }
}
