<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

/**
 * Результат сохранения активного `PackageReview` в `agelto_intel` (05.3).
 */
final readonly class PackageReviewSaveResult
{
    /**
     * @param  list<LinkDecisionRecord>  $decisions
     */
    public function __construct(
        public ?PackageReviewRecord $review,
        public array $decisions,
        public bool $reusedExisting,
        public bool $takedownBlocked = false,
    ) {}
}
