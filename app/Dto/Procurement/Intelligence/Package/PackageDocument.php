<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;

/**
 * Один рабочий документ в снимке пакета (S02, 01.1).
 *
 * Инварианты:
 * - один документ встречается в снимке ровно один раз;
 * - выбранная версия принадлежит этому документу (либо null, если версии ещё нет);
 * - поля предка, скрининга и смет заполнены только в пределах разрешённой области видимости;
 * - статус ревью (`unreviewed` vs `approved`) сохраняется явно и не смешивается с принятием системой.
 */
final readonly class PackageDocument
{
    /**
     * @param  list<int>  $primaryEstimateIds
     */
    public function __construct(
        public string $snapshotId,
        public int $documentId,
        public string $title,
        public ?string $extension,
        public DocumentStatus $documentStatus,
        public ?int $versionId,
        public ?int $parentDocumentId,
        public ?int $parentVersionId,
        public ?string $parentTitle,
        public ?string $archiveEntryPath,
        public ?int $screeningId,
        public ?AiDocumentType $screeningDocumentType,
        public ?ScreeningDisposition $screeningDisposition,
        public ?ScreeningDecisionReason $screeningDecisionReason,
        public ?string $screeningSummary,
        public ?ReviewStatus $screeningReviewStatus,
        public bool $screeningResultReadable,
        public bool $screeningPreliminary,
        public ?int $acceptedId,
        public ?ReviewStatus $acceptedReviewStatus,
        public ?int $primaryEstimateId,
        public array $primaryEstimateIds,
        public int $primaryEstimateCount,
        public bool $hasVersion,
        public bool $hasOriginalBlob,
        public bool $hasTextRepresentation,
        public PackageDocumentStatus $status,
        public ?string $reason,
    ) {}

    public function isScreeningApproved(): bool
    {
        return $this->screeningReviewStatus === ReviewStatus::Approved;
    }

    public function isAcceptedApproved(): bool
    {
        return $this->acceptedReviewStatus === ReviewStatus::Approved;
    }
}
