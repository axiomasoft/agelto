<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Filters;

use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Organization\Organization;
use App\Repositories\Organization\OrganizationOptionsRepository;
use App\Repositories\Procurement\ProcurementReadRepository;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

final class OrganizationFilter
{
    private const int LIMIT = 30;

    public static function make(): SelectFilter
    {
        return SelectFilter::make('organization_id')
            ->label('Организация')
            ->searchable()
            ->optionsLimit(self::LIMIT)
            ->modifyFormFieldUsing(static fn (Select $field): Select => $field
                ->searchDebounce(400)
                ->searchPrompt('Введите минимум 3 символа названия или ИНН'))
            ->getSearchResultsUsing(static fn (string $search): array => self::search($search))
            ->getOptionLabelUsing(static fn (mixed $value): ?string => self::selectedLabel($value))
            ->indicateUsing(static function (array $data): ?string {
                $label = self::selectedLabel($data['value'] ?? null);

                return $label === null ? null : "Организация: {$label}";
            })
            ->query(static function (Builder $query, array $data): Builder {
                $value = $data['value'] ?? null;
                if ($value === null || $value === '') {
                    return $query;
                }

                // Положительный bigint. Повреждённое значение из URL даёт пустой результат.
                $organizationId = self::id($value);

                return app(ProcurementReadRepository::class)->forOrganization($query, $organizationId);
            });
    }

    /** @return array<int, string> */
    private static function search(string $search): array
    {
        $term = trim($search);
        if (mb_strlen($term) < 3) {
            return [];
        }

        $pattern = '%'.AdminPresentation::escapeLike($term).'%';

        return app(OrganizationOptionsRepository::class)->search(OrganizationResource::forVisibleProcurements(), $term, $pattern, self::LIMIT)
            ->mapWithKeys(static fn (Organization $org): array => [$org->id => self::label($org)])
            ->all();
    }

    private static function selectedLabel(mixed $value): ?string
    {
        $id = self::id($value);
        if ($id === null) {
            return null;
        }

        $org = app(OrganizationOptionsRepository::class)->byId(OrganizationResource::forVisibleProcurements(), $id);

        return $org === null ? null : self::label($org);
    }

    private static function id(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    private static function label(Organization $org): string
    {
        $shortName = $org->getAttribute('short_name');
        $name = is_string($shortName) && $shortName !== '' ? $shortName : $org->getAttribute('full_name');

        return implode(' · ', array_filter([
            is_string($name) ? $name : null,
            $org->inn === null ? null : 'ИНН '.$org->inn,
            $org->kpp === null ? null : 'КПП '.$org->kpp,
        ]));
    }
}
