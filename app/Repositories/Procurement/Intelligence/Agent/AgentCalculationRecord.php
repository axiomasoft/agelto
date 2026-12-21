<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use Carbon\CarbonImmutable;

/**
 * Прочитанный воспроизводимый расчёт метрики из `intel.intel_agent_calculations` (06.1b, S06, S11).
 */
final readonly class AgentCalculationRecord
{
    /**
     * @param  array<string, mixed>  $resultPayload
     * @param  array<string, mixed>  $contributorsPayload
     */
    public function __construct(
        public string $id,
        public string $selectionId,
        public int $createdBy,
        public string $metricKey,
        public int $metricVersion,
        public string $reproducibleInputsHashHex,
        public array $resultPayload,
        public array $contributorsPayload,
        public CarbonImmutable $createdAt,
    ) {}

    public function metricIdentifier(): string
    {
        return sprintf('%s/%d', $this->metricKey, $this->metricVersion);
    }

    public function visibilityVersion(): ?string
    {
        $meta = $this->resultPayload['meta'] ?? null;
        if (! is_array($meta)) {
            return null;
        }

        $raw = $meta['visibility_version'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contributorItems(): array
    {
        $raw = $this->contributorsPayload['items'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $typed = [];
            foreach ($entry as $k => $v) {
                $typed[(string) $k] = $v;
            }
            $items[] = $typed;
        }

        return $items;
    }
}
