<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Package;

use App\Dto\Procurement\Intelligence\Package\PackageCounts;
use App\Dto\Procurement\Intelligence\Package\PackageCoverage;
use App\Dto\Procurement\Intelligence\Package\PackageDocumentStatus;
use App\Dto\Procurement\Intelligence\Package\PackageReadCapabilities;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;

/**
 * Детерминированная классификация Zero Silent Loss для одного рабочего документа
 * и вычисление итогового покрытия снимка (S02, 01.1).
 */
final readonly class PackageDocumentClassifier
{
    /**
     * @param  list<string>  $activeStages
     * @param  list<string>  $failedStages
     * @return array{0: PackageDocumentStatus, 1: string}
     */
    public function classify(
        Document $document,
        bool $hasVersion,
        bool $hasOriginalBlob,
        bool $hasAnyRepresentation,
        ?int $screeningId,
        ?ScreeningDisposition $screeningDisposition,
        bool $screeningResultReadable,
        ?int $acceptedId,
        int $primaryEstimateCount,
        PackageReadCapabilities $capabilities,
        array $activeStages,
        array $failedStages,
    ): array {
        if ($primaryEstimateCount > 0) {
            return [PackageDocumentStatus::Analyzed, 'primary_estimate'];
        }

        if ($acceptedId !== null) {
            return [PackageDocumentStatus::Analyzed, 'extraction_accepted'];
        }

        if ($screeningId !== null) {
            if ($screeningDisposition === ScreeningDisposition::Ignore) {
                return [PackageDocumentStatus::ClassifiedSkip, 'screening_ignore'];
            }

            if ($screeningDisposition === ScreeningDisposition::Extract) {
                if (
                    in_array(StageCode::Extraction->value, $failedStages, true)
                    || in_array(StageCode::Publication->value, $failedStages, true)
                ) {
                    return [PackageDocumentStatus::ToolFailure, 'extraction_failed'];
                }

                if (
                    in_array(StageCode::Extraction->value, $activeStages, true)
                    || in_array(StageCode::Publication->value, $activeStages, true)
                ) {
                    return [PackageDocumentStatus::Pending, 'extraction_pending'];
                }
            }

            return [
                PackageDocumentStatus::Analyzed,
                $screeningResultReadable ? 'screening_analyzed' : 'screening_unreadable',
            ];
        }

        if ($document->status === DocumentStatus::Unprocessable) {
            $unprocessableReason = $this->resolveUnprocessableReason($document);
            if ($unprocessableReason === UnprocessableReason::SignatureFile) {
                return [PackageDocumentStatus::ClassifiedSkip, UnprocessableReason::SignatureFile->value];
            }

            return [
                PackageDocumentStatus::ToolFailure,
                $unprocessableReason !== null ? $unprocessableReason->value : 'unprocessable',
            ];
        }

        if (! $hasVersion) {
            if (in_array(StageCode::Download->value, $failedStages, true)) {
                return [PackageDocumentStatus::SourceUnavailable, 'download_failed'];
            }

            if ($document->failed_permanently) {
                return [PackageDocumentStatus::SourceUnavailable, 'download_failed_permanently'];
            }

            $hasSourceLink = (is_string($document->source_url) && trim($document->source_url) !== '')
                || $document->getRawOriginal('access_descriptor') !== null;

            if (! $hasSourceLink && ! in_array(StageCode::Download->value, $activeStages, true)) {
                return [PackageDocumentStatus::SourceUnavailable, 'source_unavailable'];
            }

            return [PackageDocumentStatus::Pending, 'no_version'];
        }

        if ($document->status === DocumentStatus::Expanded) {
            return [PackageDocumentStatus::ClassifiedSkip, 'archive_container'];
        }

        $failureCandidates = $capabilities->canReadAnalyses
            ? [
                StageCode::Prepare->value,
                StageCode::Screening->value,
                StageCode::Extraction->value,
                StageCode::Publication->value,
            ]
            : [StageCode::Prepare->value];

        $toolFailureStage = $this->firstMatchingStage($failedStages, $failureCandidates);

        if ($toolFailureStage !== null) {
            return [PackageDocumentStatus::ToolFailure, $toolFailureStage.'_failed'];
        }

        if ($document->failed_permanently) {
            return [PackageDocumentStatus::ToolFailure, 'processing_failed_permanently'];
        }

        if (! $hasOriginalBlob && ! $hasAnyRepresentation) {
            return [PackageDocumentStatus::SourceUnavailable, 'artifacts_unavailable'];
        }

        return [
            PackageDocumentStatus::Pending,
            $capabilities->canReadAnalyses ? 'awaiting_analysis' : 'analyses_restricted',
        ];
    }

    public function resolveCoverage(PackageCounts $counts, PackageReadCapabilities $capabilities): PackageCoverage
    {
        if (! $capabilities->canReadDocuments) {
            return PackageCoverage::Partial;
        }

        if ($counts->totalDocs === 0) {
            return PackageCoverage::Empty;
        }

        if (! $capabilities->isFull()) {
            return PackageCoverage::Partial;
        }

        if ($counts->pending > 0 || $counts->toolFailure > 0 || $counts->sourceUnavailable > 0) {
            return PackageCoverage::Partial;
        }

        return PackageCoverage::Complete;
    }

    private function resolveUnprocessableReason(Document $document): ?UnprocessableReason
    {
        $value = $document->getAttribute('unprocessable_reason');
        if ($value instanceof UnprocessableReason) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $parsed = UnprocessableReason::tryFrom($value);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if (is_string($document->last_error) && $document->last_error !== '') {
            return UnprocessableReason::tryFrom($document->last_error);
        }

        return null;
    }

    /**
     * @param  list<string>  $presentStages
     * @param  list<string>  $candidates
     */
    private function firstMatchingStage(array $presentStages, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $presentStages, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
