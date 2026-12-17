<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\StatusMappings\Tables;

use App\Enums\Procurement\ProcurementStatus;
use App\Enums\Procurement\StatusMappingApplicability;
use App\Filament\Support\AdminPresentation;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class StatusMappingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('platform.name')
                    ->label('Площадка')
                    ->placeholder('Через реестр')
                    ->wrapHeader(),
                TextColumn::make('registry.code')
                    ->label('Код реестра')
                    ->searchable()
                    ->visibleFrom('md'),
                TextColumn::make('applicability')
                    ->label('Где действует')
                    ->badge(),
                TextColumn::make('source_stage')
                    ->label('Статус на площадке')
                    ->searchable()
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('canonical_status')
                    ->label('Статус в реестре закупок')
                    ->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ProcurementStatus::class))
                    ->color(AdminPresentation::colorFormatter(ProcurementStatus::class)),
            ])
            ->filters([
                SelectFilter::make('platform')
                    ->label('Площадка')
                    ->searchable()
                    ->optionsLimit(50)
                    ->options(static fn (): array => AdminPresentation::platformSelectOptions())
                    ->getSearchResultsUsing(static fn (string $search): array => AdminPresentation::platformSelectOptions($search))
                    ->getOptionLabelUsing(static fn (mixed $value): ?string => AdminPresentation::platformSelectLabel($value))
                    ->query(function (Builder $query, array $data): Builder {
                        $rawPlatformId = $data['value'] ?? null;

                        if (! is_int($rawPlatformId) && ! (is_string($rawPlatformId) && ctype_digit($rawPlatformId))) {
                            return $query;
                        }

                        $platformId = (int) $rawPlatformId;

                        return $query->where(function (Builder $query) use ($platformId): void {
                            $query->where('platform_id', $platformId)
                                ->orWhereHas('registry', fn (Builder $query): Builder => $query->where('platform_id', $platformId));
                        });
                    }),
                SelectFilter::make('registry_id')
                    ->label('Реестр')
                    ->searchable()
                    ->optionsLimit(50)
                    ->relationship('registry', 'name'),
                SelectFilter::make('applicability')
                    ->label('Где действует')
                    ->options(StatusMappingApplicability::class)
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            StatusMappingApplicability::Platform->value => $query->whereNotNull('platform_id'),
                            StatusMappingApplicability::Registry->value => $query->whereNotNull('registry_id'),
                            default => $query,
                        };
                    }),
                SelectFilter::make('canonical_status')
                    ->label('Статус в реестре закупок')
                    ->options(AdminPresentation::options(ProcurementStatus::class)),
                Filter::make('only_unknown')
                    ->label('Только неопределённые')
                    ->query(fn (Builder $query): Builder => $query->where(
                        'canonical_status',
                        ProcurementStatus::Unknown->value,
                    )),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
