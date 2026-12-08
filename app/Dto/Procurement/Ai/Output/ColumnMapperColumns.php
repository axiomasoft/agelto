<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use App\Attributes\Ai\Description;
use App\Services\Llm\Contracts\StructurallyValidatable;
use Spatie\LaravelData\Data;

/**
 * 0-based column index map for Track 2a Hybrid Excel Mapper (04 §3.2.3).
 * All 21 properties are required in strict JSON Schema (integer or null).
 */
final class ColumnMapperColumns extends Data implements StructurallyValidatable
{
    /** @var list<string> */
    public const array FIELDS = [
        'position_no',
        'estimate_position_no',
        'code',
        'name',
        'unit',
        'qty_per_unit',
        'qty_coefficients',
        'quantity',
        'qty_formula',
        'unit_price_base',
        'unit_price_curr',
        'cost_coefficients',
        'index_code',
        'index_value',
        'total_price_base',
        'total_price_curr',
        'labor_hours',
        'ks3_from_start',
        'ks3_ytd',
        'ks3_period',
        'vor_project_link',
    ];

    public function __construct(
        #[Description('0-based индекс графы «№ п/п» (гр. 1 во всех стандартных формах).')]
        public ?int $position_no,
        #[Description('0-based индекс графы «Номер позиции по смете» (гр. 2 КС-2).')]
        public ?int $estimate_position_no,
        #[Description('0-based индекс графы «Обоснование / Шифр расценки / Код ресурса».')]
        public ?int $code,
        #[Description('0-based индекс графы «Наименование работ, затрат, ресурсов».')]
        public ?int $name,
        #[Description('0-based индекс графы «Единица измерения» (в 11-гр. МДС совпадает с quantity).')]
        public ?int $unit,
        #[Description('0-based индекс графы «Количество на единицу измерения» (гр. 5 12-гр. 421/пр).')]
        public ?int $qty_per_unit,
        #[Description('0-based индекс графы «Коэффициенты к количеству» (гр. 6 12-гр. 421/пр).')]
        public ?int $qty_coefficients,
        #[Description('0-based индекс графы «Количество всего с учётом коэффициентов» (гр. 7 12-гр. 421/пр).')]
        public ?int $quantity,
        #[Description('0-based индекс графы «Формула расчёта объёмов работ» (гр. 5 ВОР 3.01).')]
        public ?int $qty_formula,
        #[Description('0-based индекс графы «Базисная цена на единицу» (гр. 8 или каноническая гр. 9 в 12-гр. БИМ, гр. 8 РИМ, гр. 5 МДС 81-35).')]
        public ?int $unit_price_base,
        #[Description('0-based индекс графы «Цена на единицу в текущем уровне цен» (гр. 10 РИМ Прил. 3, гр. 11 канонич. БИМ, гр. 7 КС-2).')]
        public ?int $unit_price_curr,
        #[Description('0-based индекс графы «Коэффициенты к стоимости» (гр. 9 или 8 БИМ Прил. 2, гр. 11 РИМ Прил. 3).')]
        public ?int $cost_coefficients,
        #[Description('0-based индекс графы «Код индекса / ФГИС ЦС», если вынесен отдельно.')]
        public ?int $index_code,
        #[Description('0-based индекс графы «Индекс пересчёта / индекс ГОСР» (гр. 10 или 11 БИМ Прил. 2, гр. 9 РИМ Прил. 3).')]
        public ?int $index_value,
        #[Description('0-based индекс графы «Всего в базисных ценах» (гр. 10 БИМ Прил. 2 через итог, гр. 8 МДС 81-35).')]
        public ?int $total_price_base,
        #[Description('0-based индекс графы «Всего в текущем уровне цен» (гр. 12 БИМ/РИМ 421/пр, гр. 8 КС-2).')]
        public ?int $total_price_curr,
        #[Description('0-based индекс графы «Затраты труда рабочих, чел.-ч» (гр. 11 МДС 81-35).')]
        public ?int $labor_hours,
        #[Description('0-based индекс графы 4 КС-3 «с начала проведения работ».')]
        public ?int $ks3_from_start,
        #[Description('0-based индекс графы 5 КС-3 «с начала года».')]
        public ?int $ks3_ytd,
        #[Description('0-based индекс графы 6 КС-3 «за отчётный период».')]
        public ?int $ks3_period,
        #[Description('0-based индекс графы 6 ВОР «Ссылка на чертежи / ПД / BIM».')]
        public ?int $vor_project_link,
    ) {}

    public static function unmapped(): self
    {
        return new self(
            position_no: null,
            estimate_position_no: null,
            code: null,
            name: null,
            unit: null,
            qty_per_unit: null,
            qty_coefficients: null,
            quantity: null,
            qty_formula: null,
            unit_price_base: null,
            unit_price_curr: null,
            cost_coefficients: null,
            index_code: null,
            index_value: null,
            total_price_base: null,
            total_price_curr: null,
            labor_hours: null,
            ks3_from_start: null,
            ks3_ytd: null,
            ks3_period: null,
            vor_project_link: null,
        );
    }

    /**
     * @param  array<string, ?int>  $overrides
     */
    public static function fromPartial(array $overrides): self
    {
        return self::unmapped()->withOverrides($overrides);
    }

    /**
     * Standard 12-column BIM (Прил. № 2 к Методике № 421/пр):
     * col 9 (idx 8) = cost_coefficients, col 10 (idx 9) = total_price_base,
     * col 11 (idx 10) = index_value, col 12 (idx 11) = total_price_curr.
     */
    public static function forBim421_12Col(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'code' => $offset + 1,
            'name' => $offset + 2,
            'unit' => $offset + 3,
            'qty_per_unit' => $offset + 4,
            'qty_coefficients' => $offset + 5,
            'quantity' => $offset + 6,
            'unit_price_base' => $offset + 7,
            'cost_coefficients' => $offset + 8,
            'total_price_base' => $offset + 9,
            'index_value' => $offset + 10,
            'total_price_curr' => $offset + 11,
        ]);
    }

    /**
     * Canonical unit-indexed 12-column BIM (Прил. № 2 к Методике № 421/пр):
     * col 9 (idx 8) = unit_price_base, col 10 (idx 9) = index_value,
     * col 11 (idx 10) = unit_price_curr (= col9 * col10), col 12 (idx 11) = total_price_curr (= qty * col11).
     */
    public static function forBim421_12ColUnitIndexed(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'code' => $offset + 1,
            'name' => $offset + 2,
            'unit' => $offset + 3,
            'qty_per_unit' => $offset + 4,
            'qty_coefficients' => $offset + 5,
            'quantity' => $offset + 6,
            'cost_coefficients' => $offset + 7,
            'unit_price_base' => $offset + 8,
            'index_value' => $offset + 9,
            'unit_price_curr' => $offset + 10,
            'total_price_curr' => $offset + 11,
        ]);
    }

    /**
     * Standard 12-column RIM (Прил. № 3 к Методике № 421/пр):
     * col 9 (idx 8) = index_value (ГОСР), col 10 (idx 9) = unit_price_curr,
     * col 11 (idx 10) = cost_coefficients, col 12 (idx 11) = total_price_curr.
     */
    public static function forRim421_12Col(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'code' => $offset + 1,
            'name' => $offset + 2,
            'unit' => $offset + 3,
            'qty_per_unit' => $offset + 4,
            'qty_coefficients' => $offset + 5,
            'quantity' => $offset + 6,
            'unit_price_base' => $offset + 7,
            'index_value' => $offset + 8,
            'unit_price_curr' => $offset + 9,
            'cost_coefficients' => $offset + 10,
            'total_price_curr' => $offset + 11,
        ]);
    }

    /**
     * Standard 11-column МДС 81-35.2004 Форма № 4:
     * col 4 (idx 3) = combined quantity + unit, col 5 (idx 4) = unit_price_base,
     * col 8 (idx 7) = total_price_base, col 11 (idx 10) = labor_hours.
     */
    public static function forMds8135_11Col(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'code' => $offset + 1,
            'name' => $offset + 2,
            'unit' => $offset + 3,
            'quantity' => $offset + 3,
            'unit_price_base' => $offset + 4,
            'total_price_base' => $offset + 7,
            'labor_hours' => $offset + 10,
        ]);
    }

    /**
     * Standard 10-column Resource method (Методика № 421/пр):
     * cols 1-4 = no/code/name/unit, cols 5-7 = qty_per_unit/qty_coefficients/quantity,
     * col 8 = unit_price_curr, col 9 = cost_coefficients, col 10 = total_price_curr.
     */
    public static function forResource421_10Col(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'code' => $offset + 1,
            'name' => $offset + 2,
            'unit' => $offset + 3,
            'qty_per_unit' => $offset + 4,
            'qty_coefficients' => $offset + 5,
            'quantity' => $offset + 6,
            'unit_price_curr' => $offset + 7,
            'cost_coefficients' => $offset + 8,
            'total_price_curr' => $offset + 9,
        ]);
    }

    /**
     * Standard 8-column KS-2 (ОКУД 0322005).
     */
    public static function forKs2(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'estimate_position_no' => $offset + 1,
            'name' => $offset + 2,
            'code' => $offset + 3,
            'unit' => $offset + 4,
            'quantity' => $offset + 5,
            'unit_price_curr' => $offset + 6,
            'total_price_curr' => $offset + 7,
        ]);
    }

    /**
     * Standard 6-column KS-3 (ОКУД 0322001).
     */
    public static function forKs3(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'name' => $offset + 1,
            'code' => $offset + 2,
            'ks3_from_start' => $offset + 3,
            'ks3_ytd' => $offset + 4,
            'ks3_period' => $offset + 5,
        ]);
    }

    /**
     * Standard 6/7-column ВОР (QuantityTakeoff-3_01 / П11.1).
     */
    public static function forVor(int $offset = 0): self
    {
        return self::fromPartial([
            'position_no' => $offset,
            'name' => $offset + 1,
            'unit' => $offset + 2,
            'quantity' => $offset + 3,
            'qty_formula' => $offset + 4,
            'vor_project_link' => $offset + 5,
        ]);
    }

    /**
     * @param  array<string, ?int>  $overrides
     */
    public function withOverrides(array $overrides): self
    {
        return new self(
            position_no: array_key_exists('position_no', $overrides) ? $overrides['position_no'] : $this->position_no,
            estimate_position_no: array_key_exists('estimate_position_no', $overrides) ? $overrides['estimate_position_no'] : $this->estimate_position_no,
            code: array_key_exists('code', $overrides) ? $overrides['code'] : $this->code,
            name: array_key_exists('name', $overrides) ? $overrides['name'] : $this->name,
            unit: array_key_exists('unit', $overrides) ? $overrides['unit'] : $this->unit,
            qty_per_unit: array_key_exists('qty_per_unit', $overrides) ? $overrides['qty_per_unit'] : $this->qty_per_unit,
            qty_coefficients: array_key_exists('qty_coefficients', $overrides) ? $overrides['qty_coefficients'] : $this->qty_coefficients,
            quantity: array_key_exists('quantity', $overrides) ? $overrides['quantity'] : $this->quantity,
            qty_formula: array_key_exists('qty_formula', $overrides) ? $overrides['qty_formula'] : $this->qty_formula,
            unit_price_base: array_key_exists('unit_price_base', $overrides) ? $overrides['unit_price_base'] : $this->unit_price_base,
            unit_price_curr: array_key_exists('unit_price_curr', $overrides) ? $overrides['unit_price_curr'] : $this->unit_price_curr,
            cost_coefficients: array_key_exists('cost_coefficients', $overrides) ? $overrides['cost_coefficients'] : $this->cost_coefficients,
            index_code: array_key_exists('index_code', $overrides) ? $overrides['index_code'] : $this->index_code,
            index_value: array_key_exists('index_value', $overrides) ? $overrides['index_value'] : $this->index_value,
            total_price_base: array_key_exists('total_price_base', $overrides) ? $overrides['total_price_base'] : $this->total_price_base,
            total_price_curr: array_key_exists('total_price_curr', $overrides) ? $overrides['total_price_curr'] : $this->total_price_curr,
            labor_hours: array_key_exists('labor_hours', $overrides) ? $overrides['labor_hours'] : $this->labor_hours,
            ks3_from_start: array_key_exists('ks3_from_start', $overrides) ? $overrides['ks3_from_start'] : $this->ks3_from_start,
            ks3_ytd: array_key_exists('ks3_ytd', $overrides) ? $overrides['ks3_ytd'] : $this->ks3_ytd,
            ks3_period: array_key_exists('ks3_period', $overrides) ? $overrides['ks3_period'] : $this->ks3_period,
            vor_project_link: array_key_exists('vor_project_link', $overrides) ? $overrides['vor_project_link'] : $this->vor_project_link,
        );
    }

    /**
     * @return array<string, ?int>
     */
    public function asMap(): array
    {
        return [
            'position_no' => $this->position_no,
            'estimate_position_no' => $this->estimate_position_no,
            'code' => $this->code,
            'name' => $this->name,
            'unit' => $this->unit,
            'qty_per_unit' => $this->qty_per_unit,
            'qty_coefficients' => $this->qty_coefficients,
            'quantity' => $this->quantity,
            'qty_formula' => $this->qty_formula,
            'unit_price_base' => $this->unit_price_base,
            'unit_price_curr' => $this->unit_price_curr,
            'cost_coefficients' => $this->cost_coefficients,
            'index_code' => $this->index_code,
            'index_value' => $this->index_value,
            'total_price_base' => $this->total_price_base,
            'total_price_curr' => $this->total_price_curr,
            'labor_hours' => $this->labor_hours,
            'ks3_from_start' => $this->ks3_from_start,
            'ks3_ytd' => $this->ks3_ytd,
            'ks3_period' => $this->ks3_period,
            'vor_project_link' => $this->vor_project_link,
        ];
    }

    public function hasAnyPriceColumn(): bool
    {
        return $this->unit_price_base !== null
            || $this->unit_price_curr !== null
            || $this->total_price_base !== null
            || $this->total_price_curr !== null;
    }

    public function hasAnyKs3Column(): bool
    {
        return $this->ks3_from_start !== null
            || $this->ks3_ytd !== null
            || $this->ks3_period !== null;
    }

    public function structuralError(): ?string
    {
        foreach ($this->asMap() as $field => $index) {
            if ($index !== null && ($index < 0 || $index > 1024)) {
                return "Column index '{$field}' must be between 0 and 1024.";
            }
        }

        return null;
    }
}
