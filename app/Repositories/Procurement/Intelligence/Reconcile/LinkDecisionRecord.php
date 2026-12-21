<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

/**
 * Прочитанная запись решения сверки из `intel.intel_link_decisions` (05.3).
 */
final readonly class LinkDecisionRecord
{
    /**
     * @param  array<string, mixed>  $leftEvidenceRef
     * @param  array<string, mixed>|null  $rightEvidenceRef
     */
    public function __construct(
        public string $id,
        public string $packageReviewId,
        public int $procurementId,
        public string $linkKey,
        public LinkDecisionStatus $status,
        public ?string $conflictKind,
        public LinkRelationCode $relation,
        public array $leftEvidenceRef,
        public ?array $rightEvidenceRef,
        public string $sourceVersionsHash,
        public string $ruleVersion,
        public ?LinkDecisionStatus $operatorOverrideStatus,
        public ?int $operatorOverrideBy,
        public ?string $operatorOverrideAt,
        public ?string $operatorOverrideVersionsHash,
        public bool $overrideIsStale,
        public ?string $overrideStaleReason,
        public ?string $questionText,
        public ?string $note,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    public function hasOperatorOverride(): bool
    {
        return $this->operatorOverrideBy !== null && $this->operatorOverrideStatus !== null;
    }
}
