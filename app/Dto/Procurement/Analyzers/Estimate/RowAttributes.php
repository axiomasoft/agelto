<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Analyzers\Estimate;

use ControLlm\Attributes\Description;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use ControLlm\Application\Schema\SchemaConstraints;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAttributes;
use Spatie\LaravelData\Data;

/**
 * Фиксированная схема `prc_estimate_items.attributes` (jsonb). Ключ, не перечисленный ниже, в
 * `attributes` не пишется вовсе — `EstimateRow::validateAndCreate` отклоняет неизвестный ключ
 * явно («фиксированная схема выражается ОТДЕЛЬНЫМ Data-классом, а не
 * свободным array»).
 */
final class RowAttributes extends Data
{
    /**
     * Единственный источник истины для допустимых ключей `attributes` — используется
     * `EstimateRow::validateAndCreate` для отказа на неизвестном ключе (иначе фиксированная
     * схема существовала бы только на бумаге).
     *
     * @var list<string>
     */
    public const array ALLOWED_KEYS = [
        'modifiers',
        'amount_since_start',
        'amount_since_year_start',
        'amount_reporting_period',
        'is_deductible',
        'vor_formula',
        'vor_project_link',
        'equipment_transport_cost',
        'equipment_zsr_cost',
    ];

    /**
     * @param  RowModifier[]  $modifiers
     */
    public function __construct(
        #[Description('коэффициенты позиции.')]
        public array $modifiers = [],
        #[Description('КС-3 — стоимость с начала проведения работ (decimal-строка), заполняется только строкой row_type=summary_row.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $amount_since_start = null,
        #[Description('КС-3 — стоимость с начала года (decimal-строка), заполняется только строкой row_type=summary_row.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $amount_since_year_start = null,
        #[Description('КС-3 — стоимость за отчётный период (decimal-строка), заполняется только строкой row_type=summary_row.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $amount_reporting_period = null,
        #[Description('true для вычитаемых/исключаемых позиций «с минусом» (гл. XI 421/пр).')]
        public bool $is_deductible = false,
        #[Description('формула расчёта объёмов (графа 5 ВОР П11.1).')]
        public ?string $vor_formula = null,
        #[Description('ссылка на чертежи/спецификации/BIM/IFC (графа 6 ВОР П11.1).')]
        public ?string $vor_project_link = null,
        #[Description('стоимость доставки/перевозки оборудования (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $equipment_transport_cost = null,
        #[Description('ЗСР оборудования (decimal-строка).')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $equipment_zsr_cost = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        if (array_key_exists('quantity_formula', $properties)) {
            $vorFormula = is_string($properties['vor_formula'] ?? null) ? $properties['vor_formula'] : null;
            $quantityFormula = is_string($properties['quantity_formula']) ? $properties['quantity_formula'] : null;
            $resolved = EstimateAttributes::resolveVorFormula($vorFormula, $quantityFormula);

            if ($resolved !== null) {
                $properties['vor_formula'] = $resolved;
            }

            unset($properties['quantity_formula']);
        }

        return $properties;
    }
}
