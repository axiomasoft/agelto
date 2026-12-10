<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Filters;

use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Organization\Organization;
use App\Models\Procurement\ProcurementParty;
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
                if ($organizationId === null) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->whereIn('prc_procurements.id', ProcurementParty::query()
                    ->select('procurement_id')->where('organization_id', $organizationId));
            });
    }

    /** @return array<int, string> */
    private static function search(string $search): array
    {
        $term = trim($search);
        if (mb_strlen($term) < 3) {
            return [];
        }

        $query = OrganizationResource::forVisibleProcurements();
        if (ctype_digit($term)) {
            $query->where('inn', 'like', $term.'%');
        } else {
            $pattern = '%'.AdminPresentation::escapeLike($term).'%';
            $query->where(static fn (Builder $names): Builder => $names
                ->where('full_name', 'ilike', $pattern)->orWhere('short_name', 'ilike', $pattern));
        }

        return $query->orderBy('full_name')->orderBy('id')->limit(self::LIMIT)
            ->get(['id', 'full_name', 'short_name', 'inn', 'kpp'])
            ->mapWithKeys(static fn (Organization $org): array => [$org->id => self::label($org)])
            ->all();
    }

    private static function selectedLabel(mixed $value): ?string
    {
        $id = self::id($value);
        if ($id === null) {
            return null;
        }

        $org = OrganizationResource::forVisibleProcurements()->whereKey($id)
            ->first(['id', 'full_name', 'short_name', 'inn', 'kpp']);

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
