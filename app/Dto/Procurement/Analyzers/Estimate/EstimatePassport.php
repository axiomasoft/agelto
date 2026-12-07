<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Analyzers\Estimate;

use App\Attributes\Ai\Description;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateTarget;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Llm\Schema\SchemaConstraints;
use InvalidArgumentException;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

/**
 * Паспорт сметы — прямое соответствие jsonb-колонке prc_estimates.passport (docs/dev/ai/
 * estimate-extraction.md). Не участвует в фильтрах напрямую — поэтому храним объектом,
 * а не отдельными колонками.
 */
final class EstimatePassport extends Data
{
    public function __construct(
        #[Description('тип сметного документа — local_estimate/act/ks3/vor/market_analysis/resource_calculation/defect_list/object_estimate/summary_estimate/commercial, если не уверена — null.')]
        public ?EstimateType $type = null,
        #[Description('основание составления сметы — проектная и (или) иная техническая документация, задание, договор (форма 421/пр, строка «Основание»); НЕ редакция сметных нормативов — та живёт в PassportResponse::$regulatory_base.')]
        public ?string $reference = null,
        #[Description('направление объекта — construction/renovation/medical_equipment/engineering.')]
        public ?EstimateTarget $target = null,
        #[Description('адрес объекта, если указан.')]
        public ?string $address = null,
        #[Description('сметная программа, которой сформирован документ (напр. «Гранд-Смета», «1С:Смета») — диагностическое поле, не участвует в бизнес-логике.')]
        public ?string $generator = null,
        #[Description('номер договора подряда, если документ его называет.')]
        public ?string $contract_number = null,
        #[Description('дата договора подряда, ISO-строка — цитата документа, не парсится в дату на бэкенде.')]
        public ?string $contract_date = null,
        #[Description('реквизиты приказа Минстроя России о дополнениях к редакции сметных нормативов — ЦИТАТА документа.')]
        public ?string $regulatory_amendments = null,
        #[Description('реквизиты письма Минстроя России об индексах изменения сметной стоимости — ЦИТАТА документа.')]
        public ?string $index_letter = null,
        #[Description('вариант печатной формы сметного документа (12-графка БИМ/РИМ, 11-графка МДС, КС-2, КС-3, ВОР и др.).')]
        public ?EstimateFormVariant $form_variant = null,
        #[Description('налоговый режим сметы по 425-ФЗ (osno_vat_22, transitional_vat_20, reduced_vat_10, usn_no_vat_compensation, usn_vat_5, usn_vat_7, vat_exempt_no_compensation).')]
        public ?TaxRegime $tax_regime = null,
        #[Description('фактическая ставка НДС в процентах как напечатано: "22", "20", "10", "7", "5", "0" или null.')]
        public ?string $vat_rate = null,
        #[Description('сумма компенсации входного НДС при УСН (если есть в концовке), decimal-строка.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $input_vat_compensation_amount = null,
        #[Description('дата редакции ФРСН из шапки (ISO YYYY-MM-DD, если определима).')]
        public ?string $frsn_date = null,
        #[Description('GUID сметы из шапки или ГГЭ/ГСФХ-файла, если указан.')]
        public ?string $estimate_guid = null,
        #[Description('масштаб рублей: 1 (руб.) или 1000 (тыс. руб.).')]
        #[In([1, 1000])]
        #[SchemaConstraints(['enum' => [1, 1000]])]
        public int $unit_scale_rub = 1,
    ) {
        if (! in_array($this->unit_scale_rub, [1, 1000], true)) {
            throw new InvalidArgumentException("Поле unit_scale_rub допускает только 1 или 1000, получено: {$this->unit_scale_rub}.");
        }
    }
}
