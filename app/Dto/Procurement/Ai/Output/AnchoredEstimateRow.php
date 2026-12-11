<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowType;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

final class AnchoredEstimateRow extends Data
{
    public function __construct(
        #[Description('1-based порядковый номер сметы.')]
        #[SchemaConstraints(['minimum' => 1])]
        public int $estimate_ordinal,
        #[Description('строковый якорь строки на странице.')]
        #[SchemaConstraints(['minLength' => 1, 'maxLength' => 256])]
        public string $source_anchor,
        #[Description('0-based индекс страницы документа.')]
        #[SchemaConstraints(['minimum' => 0])]
        public int $page_index,
        #[Description('содержимое строки сметы.')]
        public EstimateRow $row,
        #[Description('фонд оплаты труда (ФОТ) по строке в текущих ценах (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $fot_curr = null,
        #[Description('базовая ставка НР в % (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $nr_rate_base = null,
        #[Description('коэффициент к ставке НР (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $nr_coeff = null,
        #[Description('применённая ставка НР в % (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $nr_rate_applied = null,
        #[Description('сумма НР по строке (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $nr_amount = null,
        #[Description('номер пункта таблицы НР 812/пр.')]
        #[SchemaConstraints(['minimum' => 1])]
        public ?int $nr_table_item = null,
        #[Description('базовая ставка СП в % (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $sp_rate_base = null,
        #[Description('коэффициент к ставке СП (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $sp_coeff = null,
        #[Description('применённая ставка СП в % (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $sp_rate_applied = null,
        #[Description('сумма СП по строке (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $sp_amount = null,
    ) {}

    public function isLineItem(): bool
    {
        return $this->row->row_type === RowType::Item;
    }
}
