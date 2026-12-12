<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations\Tables;

use App\Enums\Organization\ProcurementPartyRole;
use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use App\Filament\Support\AdminPresentation;
use App\Repositories\Organization\OrganizationOptionsRepository;
use App\Repositories\Organization\OrganizationStoreRepository;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class OrganizationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')->label('Полное наименование')->searchable()->sortable()
                    ->wrap()->lineClamp(2)->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('short_name')->label('Краткое наименование')->searchable()
                    ->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('inn')->label('ИНН')->searchable()->placeholder('—'),
                TextColumn::make('kpp')->label('КПП')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('ogrn')->label('ОГРН')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('region_code')->label('Код региона')->placeholder('—')->toggleable(),
                TextColumn::make('attributes_observed_at')->label('Актуальность сведений')
                    ->dateTime('d.m.Y H:i')->placeholder('—')->sortable()->toggleable(),
            ])
            ->filtersFormColumns(2)
            ->filtersFormWidth(Width::TwoExtraLarge)
            ->filters([
                SelectFilter::make('region_code')->label('Код региона')->searchable()
                    ->options(static fn (): array => app(OrganizationOptionsRepository::class)->regions(OrganizationResource::getEloquentQuery())),
                SelectFilter::make('role')->label('Роль в закупке')
                    ->options(AdminPresentation::options(ProcurementPartyRole::class))
                    ->query(static function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if ($value === null || $value === '') {
                            return $query;
                        }

                        $role = is_string($value) ? ProcurementPartyRole::tryFrom($value) : null;

                        return $role === null ? app(OrganizationStoreRepository::class)->invalidRole($query) : OrganizationResource::forVisibleProcurements($query, $role);
                    }),
                TernaryFilter::make('has_inn')->label('ИНН')
                    ->placeholder('Все организации')->trueLabel('Указан')->falseLabel('Отсутствует')
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->where('inn', '<>', ''),
                        false: static fn (Builder $query): Builder => $query->where(fn (Builder $missing): Builder => $missing
                            ->whereNull('inn')->orWhere('inn', '')),
                    ),
            ])
            ->defaultSort('full_name')
            ->recordActions([ViewAction::make()]);
    }
}
