<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use InvalidArgumentException;

/**
 * Входная структура решения сверки для записи в `intel.intel_link_decisions` (05.3).
 */
final readonly class LinkDecisionInput
{
    /**
     * @param  array<string, mixed>  $leftEvidenceRef
     * @param  array<string, mixed>|null  $rightEvidenceRef
     */
    public function __construct(
        public string $linkKey,
        public LinkDecisionStatus $status,
        public ?string $conflictKind,
        public LinkRelationCode $relation,
        public array $leftEvidenceRef,
        public ?array $rightEvidenceRef,
        public string $sourceVersionsHash,
        public string $ruleVersion = 'reconcile/1',
        public ?LinkDecisionStatus $operatorOverrideStatus = null,
        public ?int $operatorOverrideBy = null,
        public ?string $operatorOverrideAt = null,
        public ?string $operatorOverrideVersionsHash = null,
        public bool $overrideIsStale = false,
        public ?string $overrideStaleReason = null,
        public ?string $questionText = null,
        public ?string $note = null,
    ) {
        if (trim($linkKey) === '') {
            throw new InvalidArgumentException('linkKey must not be empty.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $sourceVersionsHash) !== 1) {
            throw new InvalidArgumentException('sourceVersionsHash must be a 64-char lowercase hex SHA-256.');
        }
        if ($operatorOverrideVersionsHash !== null && preg_match('/^[0-9a-f]{64}$/D', $operatorOverrideVersionsHash) !== 1) {
            throw new InvalidArgumentException('operatorOverrideVersionsHash must be a 64-char lowercase hex SHA-256 or null.');
        }
    }
}
