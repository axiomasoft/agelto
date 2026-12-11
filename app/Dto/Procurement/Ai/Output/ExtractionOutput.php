<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

/** Canonical v1 response. No model-controlled verified/complete/publication flag. */
final class ExtractionOutput extends Data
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
    ) {}
}
