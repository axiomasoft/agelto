<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Метод расчёта сметы в `prc_estimates.calc_method`.
 * - BaseIndex: базисно-индексный — цена берётся на базисном уровне и пересчитывается индексом.
 * - ResourceIndex: ресурсно-индексный (РИМ) — ФГИС ЦС сметные цены + индексы по группам однородных ресурсов.
 * - Resource: ресурсный — цена считается прямым счётом ресурсов текущего уровня, `*_base` пуст.
 */
enum CalcMethod: string
{
    case BaseIndex = 'base_index';
    case ResourceIndex = 'resource_index';
    case Resource = 'resource';

    public function label(): string
    {
        return match ($this) {
            self::BaseIndex => 'Базисно-индексный (БИМ)',
            self::ResourceIndex => 'Ресурсно-индексный (РИМ)',
            self::Resource => 'Ресурсный',
        };
    }
}
