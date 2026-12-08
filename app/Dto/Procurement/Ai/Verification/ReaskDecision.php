<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;

/**
 * Решение бюджетного `ReaskPolicy`: точечный ремонт (`purpose = 'repair'`, `extraction:repair`)
 * либо терминальная публикация без потери данных (со статусом `arithmetic_discrepancy_flagged` при расхождениях).
 */
final readonly class ReaskDecision
{
    /**
     * @param  list<SectionRepairTarget>  $targets
     * @param  array<string, mixed>|null  $repairPayload
     * @param  array<string, mixed>|null  $structuredValidationNotes
     */
    public function __construct(
        public bool $shouldReask,
        public string $reason,
        public array $targets = [],
        public ?string $purpose = null,
        public ?string $promptStep = null,
        public ?string $escalationModel = null,
        public ?string $escalationEffort = null,
        public ?array $repairPayload = null,
        public ?EstimateValidationStatus $terminalStatus = null,
        public ?array $structuredValidationNotes = null,
    ) {}
}
