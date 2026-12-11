<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use Spatie\LaravelData\Data;

/**
 * Single passport metadata key/value extracted from spreadsheet header block by column_mapper (04 §3.2.3).
 */
final class ColumnMapperPassportCell extends Data implements StructurallyValidatable
{
    public function __construct(
        #[Description('каноническое имя реквизита паспорта из словаря estimate_passport_fields (напр. estimate_number, calc_method, tax_regime, object_name, base_year, price_level, regulatory_base, index_letter, document_number, document_date, period_start, period_end, contract_number, labor_hours_workers, labor_hours_machinists).')]
        public string $field,
        #[Description('извлечённое значение реквизита паспорта из шапки листа.')]
        public string $value,
    ) {}

    public function structuralError(): ?string
    {
        if (trim($this->field) === '') {
            return 'Passport cell field name must not be empty.';
        }

        return null;
    }
}
