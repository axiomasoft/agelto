<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use App\Dto\Procurement\Analyzers\Estimate\EstimatePassport;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

/** Canonical v2 response carrying optional estimate_number and passport metadata. */
final class ExtractionOutputV2 extends Data
{
    /**
     * @param  AnchoredEstimateRow[]  $rows
     * @param  FlatTotalNode[]  $totals
     */
    public function __construct(
        #[Description('извлечённые строки сметы с якорями.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $rows,
        #[Description('плоское дерево итогов концевика.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $totals,
        #[Description('номер/идентификатор сметы из шапки документа, если указан.')]
        public ?string $estimate_number = null,
        #[Description('паспорт и реквизиты сметы (тип, форма, налоговый режим, основание и т.п.), если обнаружены.')]
        public ?EstimatePassport $passport = null,
    ) {}
}
