<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRecord;

/**
 * Итоговый результат пересборки `PackageReview` в `PackageReconcileService` (05.3).
 */
final readonly class PackageReconcileResult
{
    /**
     * @param  list<LinkDecisionRecord>  $decisions
     */
    public function __construct(
        public ?PackageReviewRecord $review,
        public array $decisions,
        public int $lotProfilesUpdated,
        public int $reviewSentencesWritten,
        public bool $reusedExisting,
        public bool $takedownBlocked = false,
        public int $excludedTakedownVersionsCount = 0,
    ) {}
}
