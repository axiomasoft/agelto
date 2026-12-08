<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Routing\AllTargetsExhausted;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Enums\Llm\ComplexityTier;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Llm\OperationDenied;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\Routing\SmartTargetResolver;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;

/**
 * Live analysis admission selector backed by SmartTargetResolver.
 * Empty production catalogs route through SmartTargetResolver exhaustion handling
 * (`llm_all_routes_exhausted`), never falling back to static env profiles.
 */
final readonly class SmartAnalysisTargetSelector implements AnalysisTargetSelector
{
    public function __construct(
        private SmartTargetResolver $resolver,
        private ?AnalysisRequestRepository $requests = null,
    ) {}

    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
    {
        $repr = LedgerRow::one(
            'SELECT page_count, token_estimate, size_bytes, coverage_manifest_schema_version, coverage_manifest::text AS coverage_manifest, meta::text AS meta FROM prc_document_representations WHERE id = ?',
            [$candidate->representationId],
        );

        [$pageCount, $isScanned, $estimatedInputTokens] = $this->extractDocumentMetrics($repr);

        $selectionRequest = new TargetSelectionRequest(
            docType: 'any',
            purpose: TaskPurpose::Screening,
            tier: ComplexityTier::Triage,
            estimatedInputTokens: $estimatedInputTokens,
            pageCount: $pageCount,
            isScanned: $isScanned,
            documentVersionId: $candidate->documentVersionId,
        );

        $this->requests?->storeDocumentRoutingInputs($candidate->documentVersionId, $selectionRequest);

        $resolved = $this->resolver->resolve($selectionRequest);

        if ($resolved instanceof AllTargetsExhausted) {
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        return SmartTargetResolver::toPinnedContext($resolved);
    }

    /**
     * @return array{0: int, 1: bool, 2: int}
     */
    private function extractDocumentMetrics(?LedgerRow $repr): array
    {
        if ($repr === null) {
            return [1, false, 0];
        }

        $manifest = $this->decodeJson($repr->nullableString('coverage_manifest'));
        $meta = $this->decodeJson($repr->nullableString('meta'));

        $sourceUnits = is_int($manifest['source_units'] ?? null) ? $manifest['source_units'] : null;
        $pageCount = max(1, $sourceUnits ?? ($repr->nullableInt('page_count') ?? 1));

        $isScanned = false;
        $pages = $manifest['pages'] ?? null;
        if (is_array($pages) && $pages !== []) {
            $ocrPages = 0;
            $nativePages = 0;
            foreach ($pages as $page) {
                if (! is_array($page)) {
                    continue;
                }
                $status = $page['status'] ?? null;
                if ($status === PageTextStatus::OcrText->value) {
                    $ocrPages++;
                } elseif ($status === PageTextStatus::NativeText->value) {
                    $nativePages++;
                }
            }
            if ($ocrPages > 0 && $ocrPages >= $nativePages) {
                $isScanned = true;
            }
        } elseif ($meta !== []) {
            $isScanned = ($meta['is_scanned'] ?? $meta['scanned'] ?? false) === true;
        }

        $tokenEstimate = $repr->nullableInt('token_estimate');
        if ($tokenEstimate !== null && $tokenEstimate > 0) {
            $estimatedInputTokens = $tokenEstimate;
        } else {
            $sizeBytes = max(0, $repr->nullableInt('size_bytes') ?? 0);
            $bytesBased = (int) ceil($sizeBytes / 4);
            $estimatedInputTokens = $isScanned
                ? min(500_000, $pageCount * 600)
                : min(500_000, max($pageCount * 500, min($pageCount * 1500, $bytesBased)));
        }

        return [$pageCount, $isScanned, $estimatedInputTokens];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [];
            }

            /** @var array<string, mixed> $out */
            $out = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $out[$key] = $value;
                }
            }

            return $out;
        } catch (\JsonException) {
            return [];
        }
    }
}
