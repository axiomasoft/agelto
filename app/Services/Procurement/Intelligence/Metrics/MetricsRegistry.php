<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;

/**
 * Реестр поддерживаемых детерминированных метрик агента (06.1b, S06, pi-030).
 *
 * Гарантирует строгий белый список версионированных метрик:
 * - `coverage/1`
 * - `requirement_share/1`
 * - `confirmed_supply_qty/1`
 * Любая неподдержанная метрика или версия жёстко отклоняется (`unsupported_metric`).
 */
final readonly class MetricsRegistry
{
    /** @var array<string, MetricCalculatorInterface> */
    private array $byIdentifier;

    /** @var array<string, MetricCalculatorInterface> */
    private array $latestByKey;

    /**
     * @param  list<MetricCalculatorInterface>  $additionalMetrics
     */
    public function __construct(
        ?CoverageMetric $coverage = null,
        ?RequirementShareMetric $requirementShare = null,
        ?ConfirmedSupplyQtyMetric $confirmedSupplyQty = null,
        array $additionalMetrics = [],
    ) {
        $all = [
            $coverage ?? new CoverageMetric,
            $requirementShare ?? new RequirementShareMetric,
            $confirmedSupplyQty ?? new ConfirmedSupplyQtyMetric,
            ...$additionalMetrics,
        ];

        $byIdentifier = [];
        $latestByKey = [];
        foreach ($all as $calculator) {
            $id = $calculator->identifier();
            $key = $calculator->metricKey();
            $byIdentifier[$id] = $calculator;
            if (! isset($latestByKey[$key]) || $calculator->metricVersion() > $latestByKey[$key]->metricVersion()) {
                $latestByKey[$key] = $calculator;
            }
        }

        $this->byIdentifier = $byIdentifier;
        $this->latestByKey = $latestByKey;
    }

    /**
     * Разрешает калькулятор по строке вида `'coverage/1'`, `'requirement_share/1'`, `'confirmed_supply_qty/1'`
     * или по паре `(metricKey, metricVersion)`.
     *
     * @throws AgentInvalidRequestException
     */
    public function resolve(string $metricSpec, ?int $explicitVersion = null): MetricCalculatorInterface
    {
        $clean = strtolower(trim($metricSpec));
        if ($clean === '') {
            throw new AgentInvalidRequestException('Metric name must be non-empty.', 'unsupported_metric');
        }

        if (str_contains($clean, '/')) {
            $parts = explode('/', $clean, 2);
            $key = trim($parts[0]);
            $verStr = trim($parts[1]);
            if ($key === '' || ! ctype_digit($verStr) || (int) $verStr <= 0) {
                throw new AgentInvalidRequestException("Invalid metric specification '{$metricSpec}'.", 'unsupported_metric');
            }
            $parsedVer = (int) $verStr;
            if ($explicitVersion !== null && $explicitVersion !== $parsedVer) {
                throw new AgentInvalidRequestException("Conflicting metric version in '{$metricSpec}' vs {$explicitVersion}.", 'unsupported_metric');
            }
            $identifier = $key.'/'.$parsedVer;
            if (! isset($this->byIdentifier[$identifier])) {
                throw new AgentInvalidRequestException("Unsupported metric '{$identifier}'.", 'unsupported_metric');
            }

            return $this->byIdentifier[$identifier];
        }

        if ($explicitVersion !== null) {
            $identifier = $clean.'/'.$explicitVersion;
            if (! isset($this->byIdentifier[$identifier])) {
                throw new AgentInvalidRequestException("Unsupported metric '{$identifier}'.", 'unsupported_metric');
            }

            return $this->byIdentifier[$identifier];
        }

        if (! isset($this->latestByKey[$clean])) {
            throw new AgentInvalidRequestException("Unsupported metric '{$clean}'.", 'unsupported_metric');
        }

        return $this->latestByKey[$clean];
    }

    /**
     * @return list<string>
     */
    public function supportedMetrics(): array
    {
        return array_keys($this->byIdentifier);
    }
}
