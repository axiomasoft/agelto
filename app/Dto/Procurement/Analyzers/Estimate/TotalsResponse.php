<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Analyzers\Estimate;

use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * Ответ LLM на шаге extract_totals (docs/dev/ai/estimate-extraction.md). Тот же
 * контракт footer, что в PassportResponse.totals — вызывается отдельно, когда паспорт
 * запрашивался без полного документа и не мог увидеть концевик, либо когда паспорт-вызов
 * намеренно экономит токены и не возвращает footer вовсе.
 */
final class TotalsResponse extends Data
{
    public function __construct(
        #[Description('итоги/начисления сметы (дерево, см. EstimateTotalsBlock).')]
        public EstimateTotalsBlock $totals,
    ) {}
}
