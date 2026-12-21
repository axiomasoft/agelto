<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

/**
 * Детерминированный результат расчёта метрики (06.1b, S06, S11).
 */
final readonly class MetricCalculationResult
{
    /**
     * @param  array<string, mixed>  $resultPayload
     * @param  list<array<string, mixed>>  $contributors
     * @param  array<string, mixed>  $coverage
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $metricKey,
        public int $metricVersion,
        public string $status,
        public array $resultPayload,
        public array $contributors,
        public array $coverage,
        public array $warnings,
        public string $reproducibleInputsHashHex,
    ) {}

    public function metricIdentifier(): string
    {
        return sprintf('%s/%d', $this->metricKey, $this->metricVersion);
    }

    /**
     * Вычисляет стабильный 64-символьный SHA-256 хеш (32 байта для `reproducible_inputs_hash bytea(32)`)
     * над каноническим JSON с рекурсивной сортировкой ключей.
     *
     * @param  array<string, mixed>  $inputs
     */
    public static function hashCanonicalInputs(array $inputs): string
    {
        $canonical = self::canonicalize($inputs);
        $json = json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $json);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }

        ksort($value, SORT_STRING);
        $sorted = [];
        foreach ($value as $k => $v) {
            $sorted[(string) $k] = self::canonicalize($v);
        }

        return $sorted;
    }
}
