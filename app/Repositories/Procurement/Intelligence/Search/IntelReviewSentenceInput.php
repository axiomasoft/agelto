<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;

/**
 * Типизированная входная запись проверенной фразы обзора для `intel.intel_review_sentences`.
 */
final readonly class IntelReviewSentenceInput
{
    /**
     * @param  list<string>  $factRefs
     * @param  list<string>  $issueRefs
     */
    public function __construct(
        public int $sentenceOrdinal,
        public int $procurementId,
        public int $modeId,
        public string $text,
        public PiiStateCode $piiState,
        public ?string $synthesisId = null,
        public ?string $packageReviewId = null,
        public array $factRefs = [],
        public array $issueRefs = [],
        public ?string $id = null,
    ) {}
}
