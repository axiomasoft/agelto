<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Analyzers\Estimate;

use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * Блок итогов сметы — дерево начислений (docs/dev/ai/estimate-extraction.md).
 * Один и тот же контракт используется и внутри extract_passport (footer, если документ виден
 * целиком), и как тело отдельного extract_totals-вызова (TotalsResponse) — вызывается отдельно,
 * когда паспорт запрашивался без полного документа и не мог увидеть концевик.
 */
final class EstimateTotalsBlock extends Data
{
    /**
     * @param  TotalLine[]  $footer
     */
    public function __construct(
        #[Description('корневые итоговые строки сметы (рекурсивные — см. TotalLine.children).')]
        public array $footer = [],
    ) {}
}
