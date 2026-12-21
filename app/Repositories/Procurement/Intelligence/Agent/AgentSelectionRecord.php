<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use Carbon\CarbonImmutable;

/**
 * Прочитанная приватная выборка агента из `intel.intel_agent_selections` (06.1a, S06, S11).
 */
final readonly class AgentSelectionRecord
{
    /**
     * @param  array<string, mixed>  $querySpec
     * @param  list<array<string, mixed>>  $subjectRefs
     */
    public function __construct(
        public string $id,
        public int $createdBy,
        public array $querySpec,
        public array $subjectRefs,
        public int $subjectsCount,
        public ?CarbonImmutable $expiresAt,
        public CarbonImmutable $createdAt,
    ) {}

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $reference = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return $this->expiresAt->utc()->lessThanOrEqualTo($reference);
    }

    /**
     * Извлекает уникальный упорядоченный список `procurement_id` из зафиксированных `subject_refs`.
     *
     * @return list<int>
     */
    public function procurementIds(): array
    {
        $ids = [];
        foreach ($this->subjectRefs as $ref) {
            $rawId = $ref['procurement_id'] ?? ($ref['subject_id'] ?? null);
            if (is_int($rawId) && $rawId > 0) {
                $ids[$rawId] = $rawId;
            } elseif (is_string($rawId) && ctype_digit($rawId) && (int) $rawId > 0) {
                $intId = (int) $rawId;
                $ids[$intId] = $intId;
            }
        }

        return array_values($ids);
    }

    public function visibilityVersion(): ?string
    {
        $raw = $this->querySpec['visibility_version'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
