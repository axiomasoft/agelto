<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use InvalidArgumentException;

/**
 * Типизированное предложение уровня пакета (`level_id = 2`) для `intel.intel_review_sentences` (05.3).
 */
final readonly class PackageReviewSentenceInput
{
    public const int MODE_FACT = 1;

    public const int MODE_CALCULATION = 2;

    public const int MODE_QUESTION = 3;

    public const int MODE_CONFLICT = 4;

    /**
     * @param  list<string>  $factRefs
     * @param  list<string>  $issueRefs
     * @param  list<int>  $referencedDocumentVersionIds
     */
    public function __construct(
        public int $sentenceOrdinal,
        public int $modeId,
        public string $text,
        public PiiStateCode $piiState,
        public array $factRefs = [],
        public array $issueRefs = [],
        public array $referencedDocumentVersionIds = [],
    ) {
        if ($sentenceOrdinal <= 0) {
            throw new InvalidArgumentException('sentenceOrdinal must be positive.');
        }
        if (! in_array($modeId, [self::MODE_FACT, self::MODE_CALCULATION, self::MODE_QUESTION, self::MODE_CONFLICT], true)) {
            throw new InvalidArgumentException("Invalid modeId: {$modeId}.");
        }
        if (trim($text) === '') {
            throw new InvalidArgumentException('Sentence text must not be empty.');
        }
        if (! $piiState->isPublishable()) {
            throw new InvalidArgumentException('152-FZ guard: package review sentence requires pii_state IN (1, 2).');
        }
    }
}
