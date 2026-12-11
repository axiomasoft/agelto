<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use ControLlm\Application\Schema\SchemaConstraints;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

/**
 * Per-sheet layout & column mapping returned by Track 2a `column_mapper` v2 (04 §3.2.3).
 */
final class ColumnMapperSheet extends Data implements StructurallyValidatable
{
    /**
     * @param  ColumnMapperPassportCell[]  $passport_cells
     */
    public function __construct(
        #[Description('точное название листа книги Excel/ODS.')]
        public string $sheet_name,
        #[Description('true, если лист содержит сметную таблицу/акт/ВОР/КА; false для титульных, служебных или пояснительных листов.')]
        public bool $is_estimate_sheet,
        #[Description('тип сметного документа на листе; null если is_estimate_sheet=false.')]
        public ?EstimateType $estimate_type,
        #[Description('вариант печатной/табличной формы (bim_421_12col, rim_421_12col, mds_81_35_11col и др.); null если не применимо.')]
        public ?EstimateFormVariant $form_variant,
        #[Description('метод расчёта (base_index для БИМ, resource_index для РИМ, resource для РМ); null если не применимо.')]
        public ?CalcMethod $calc_method,
        #[Description('масштаб денежных сумм в рублях: строго 1 (руб.) или 1000 (тыс. руб. для ОС/ССРСС).')]
        #[SchemaConstraints(['enum' => [1, 1000]])]
        public int $unit_scale_rub,
        #[Description('0-based индекс первой строки заголовка таблицы; null если is_estimate_sheet=false.')]
        public ?int $header_row_start,
        #[Description('0-based индекс последней строки заголовка таблицы (вкл. строку нумерации граф 1..12); null если is_estimate_sheet=false.')]
        public ?int $header_row_end,
        #[Description('0-based индекс первой строки данных (раздела или первой позиции); null если is_estimate_sheet=false.')]
        public ?int $data_row_start,
        #[Description('0-based индекс последней строки данных (до блока общих итогов); null если неизвестно.')]
        public ?int $data_row_end,
        #[Description('0-based индекс начала блока концевика/общих итогов по смете; null если итогов нет.')]
        public ?int $totals_row_start,
        #[Description('0-based индексы 21 целевой колонки сметной таблицы.')]
        public ColumnMapperColumns $columns,
        #[Description('извлечённые пары field/value реквизитов паспорта из шапки листа.')]
        public array $passport_cells,
    ) {
        if (! in_array($this->unit_scale_rub, [1, 1000], true)) {
            throw new InvalidArgumentException("unit_scale_rub must be 1 or 1000, got {$this->unit_scale_rub}.");
        }
    }

    /**
     * @return array<string, string>
     */
    public function passportMap(): array
    {
        $map = [];
        foreach ($this->passport_cells as $cell) {
            $key = trim($cell->field);
            $val = trim($cell->value);
            if ($key !== '' && $val !== '' && ! isset($map[$key])) {
                $map[$key] = $val;
            }
        }

        return $map;
    }

    public function withCorrectedMapping(
        ?EstimateFormVariant $formVariant = null,
        ?CalcMethod $calcMethod = null,
        ?ColumnMapperColumns $columns = null,
    ): self {
        return new self(
            sheet_name: $this->sheet_name,
            is_estimate_sheet: $this->is_estimate_sheet,
            estimate_type: $this->estimate_type,
            form_variant: $formVariant ?? $this->form_variant,
            calc_method: $calcMethod ?? $this->calc_method,
            unit_scale_rub: $this->unit_scale_rub,
            header_row_start: $this->header_row_start,
            header_row_end: $this->header_row_end,
            data_row_start: $this->data_row_start,
            data_row_end: $this->data_row_end,
            totals_row_start: $this->totals_row_start,
            columns: $columns ?? $this->columns,
            passport_cells: $this->passport_cells,
        );
    }

    public function structuralError(): ?string
    {
        if (trim($this->sheet_name) === '') {
            return 'Sheet name must not be empty.';
        }

        if (! in_array($this->unit_scale_rub, [1, 1000], true)) {
            return 'unit_scale_rub must be 1 or 1000.';
        }

        foreach ([
            'header_row_start' => $this->header_row_start,
            'header_row_end' => $this->header_row_end,
            'data_row_start' => $this->data_row_start,
            'data_row_end' => $this->data_row_end,
            'totals_row_start' => $this->totals_row_start,
        ] as $field => $row) {
            if ($row !== null && $row < 0) {
                return "Row index '{$field}' must be non-negative.";
            }
        }

        if ($this->header_row_start !== null && $this->header_row_end !== null && $this->header_row_end < $this->header_row_start) {
            return 'header_row_end must be >= header_row_start.';
        }

        if ($this->data_row_start !== null && $this->data_row_end !== null && $this->data_row_end < $this->data_row_start) {
            return 'data_row_end must be >= data_row_start.';
        }

        if (($columnError = $this->columns->structuralError()) !== null) {
            return $columnError;
        }

        foreach ($this->passport_cells as $cell) {
            if (($cellError = $cell->structuralError()) !== null) {
                return $cellError;
            }
        }

        return null;
    }
}
