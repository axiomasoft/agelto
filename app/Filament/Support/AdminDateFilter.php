<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;

final class AdminDateFilter
{
    public static function make(string $column, string $label, ?string $field = null): Filter
    {
        $field ??= $column;

        return Filter::make($field)
            ->label($label)
            ->schema([
                DatePicker::make('from')->native(false)->displayFormat('d.m.Y')->label($label.' с'),
                DatePicker::make('until')->native(false)->displayFormat('d.m.Y')->label($label.' по'),
            ])
            ->query(function (Builder $query, array $data) use ($column): Builder {
                $from = self::date($data['from'] ?? null);
                $until = self::date($data['until'] ?? null);
                $fromStart = $from !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $from) : null;
                $untilExclusive = $until !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $until)?->addDay() : null;

                return $query
                    ->when($fromStart !== null, fn (Builder $query): Builder => $query->where($column, '>=', $fromStart))
                    ->when($untilExclusive !== null, fn (Builder $query): Builder => $query->where($column, '<', $untilExclusive));
            })
            ->indicateUsing(function (array $data) use ($label): array {
                $from = self::date($data['from'] ?? null);
                $until = self::date($data['until'] ?? null);

                return array_values(array_filter([
                    $from === null ? null : Indicator::make($label.' с '.self::label($from))->removeField('from'),
                    $until === null ? null : Indicator::make($label.' по '.self::label($until))->removeField('until'),
                ]));
            });
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    private static function label(string $date): string
    {
        return implode('.', array_reverse(explode('-', $date)));
    }
}
