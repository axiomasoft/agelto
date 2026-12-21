<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

/**
 * Контракт детерминированной метрики агента (`coverage/1`, `requirement_share/1`, `confirmed_supply_qty/1`).
 */
interface MetricCalculatorInterface
{
    public function metricKey(): string;

    public function metricVersion(): int;

    public function identifier(): string;

    /**
     * Допустимые измерения группировки `group_by` для данной метрики (S06, 05-search.md).
     *
     * @return list<string>
     */
    public function allowedDimensions(): array;

    public function calculate(MetricCalculationContext $context): MetricCalculationResult;
}
