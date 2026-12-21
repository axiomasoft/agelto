<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\ConsumesProviderOperation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

/**
 * Типизированный прогресс не-оконного извлечения документа (DocumentExtractionInput, schema v6).
 * Сериализуются только ссылки/метаданные хода и квитанции; транзиентный physicalCallId/receipt не персистится.
 */
final readonly class DocumentExtractionProgress implements ConsumesProviderOperation, StageCheckpoint
{
    public const int MAX_REASK_ORDINAL = 1;

    public function __construct(
        public ?ContentHash $inputHash = null,
        public ?ProcessUuid $receiptId = null,
        public int $reaskOrdinal = 0,
        public ?BlockedReason $blockedReason = null,
        public ?ProcessUuid $intelSynthesisId = null,
        public ?string $epochMonth = null,
        public ?ContentHash $payloadSha256 = null,
        public ?ProcessUuid $physicalCallId = null,
        public ?VerifiedReceipt $receipt = null,
    ) {
        if ($reaskOrdinal < 0 || $reaskOrdinal > self::MAX_REASK_ORDINAL) {
            throw new \InvalidArgumentException('Document extraction reaskOrdinal must be between 0 and '.self::MAX_REASK_ORDINAL.'.');
        }
        if ($epochMonth !== null && ! self::isValidEpochMonth($epochMonth)) {
            throw new \InvalidArgumentException('Document extraction epochMonth must be a valid first day of month (YYYY-MM-01).');
        }
        if ($intelSynthesisId !== null && ($epochMonth === null || $payloadSha256 === null)) {
            throw new \InvalidArgumentException('Document extraction intelSynthesisId requires epochMonth and payloadSha256.');
        }
        if (($physicalCallId === null) !== ($receipt === null)) {
            throw new \InvalidArgumentException('Document extraction physicalCallId and receipt must both be null or present.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }

    public function consumedPhysicalCallId(): ?ProcessUuid
    {
        return $this->physicalCallId;
    }

    private static function isValidEpochMonth(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-01$/D', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], 1, (int) $matches[1]);
    }
}
