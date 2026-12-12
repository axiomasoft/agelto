<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Execution\RepresentationRoutingMetrics;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Live analysis admission selector backed by SmartTargetResolver.
 * Empty production catalogs route through SmartTargetResolver exhaustion handling
 * (`llm_all_routes_exhausted`), never falling back to static env profiles.
 */
final readonly class SmartAnalysisTargetSelector implements AnalysisTargetSelector
{
    private const int FALLBACK_SCREENING_PROMPT_BYTES = 6_000;

    private const int SCREENING_FRAMING_BYTES = 512;

    public function __construct(
        private SmartTargetResolver $resolver,
        private AnalysisRequestRepository $requests,
        private ?PromptComposer $prompts = null,
    ) {}

    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
    {
        $repr = LedgerRow::one(
            'SELECT kind, page_count, token_estimate, size_bytes, coverage_manifest_schema_version, coverage_manifest::text AS coverage_manifest, meta::text AS meta FROM prc_document_representations WHERE id = ?',
            [$candidate->representationId],
        );

        return $this->selectForScreeningTriage($repr === null ? null : new RepresentationRoutingMetrics(
            kind: RepresentationKind::tryFrom($repr->nullableString('kind') ?? ''),
            pageCount: $repr->nullableInt('page_count'),
            tokenEstimate: $repr->nullableInt('token_estimate'),
            sizeBytes: $repr->nullableInt('size_bytes'),
            coverageManifestJson: $repr->nullableString('coverage_manifest'),
            metaJson: $repr->nullableString('meta'),
        ), $candidate->documentVersionId);
    }

    public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
    {
        return $this->selectForScreeningTriage(new RepresentationRoutingMetrics(
            kind: $input->kind,
            pageCount: $input->pageCount,
            tokenEstimate: null,
            sizeBytes: $input->sizeBytes,
            coverageManifestJson: $input->coverageManifestJson,
            metaJson: null,
        ), null);
    }

    /** Screening-triage admission routing; routing inputs are recorded only for a stored version. */
    private function selectForScreeningTriage(?RepresentationRoutingMetrics $repr, ?int $documentVersionId): PinnedLlmContext
    {
        $isStructuredNative = $repr?->kind === RepresentationKind::StructuredXml && $this->deterministicNativeEnabled();

        [$pageCount, $isScanned, $fullDocumentTokens] = $this->extractDocumentMetrics($repr);
        $screeningInputTokens = $this->estimateScreeningInputTokens($repr, $fullDocumentTokens);

        $selectionRequest = new TargetSelectionRequest(
            docType: 'any',
            purpose: TaskPurpose::Screening,
            tier: ComplexityTier::Triage,
            estimatedInputTokens: $screeningInputTokens,
            pageCount: $pageCount,
            expectedPrefixReuses: 1,
            isScanned: $isScanned,
            spendScopeKey: $documentVersionId !== null ? 'doc_ver:'.$documentVersionId : null,
        );

        if ($documentVersionId !== null) {
            $this->requests->storeDocumentRoutingInputs($documentVersionId, $selectionRequest);
        }

        if ($isStructuredNative && ! $this->hasActiveScreeningPolicy()) {
            return $this->deterministicNativeContext();
        }

        $resolved = $this->resolver->resolve($selectionRequest);

        if ($resolved instanceof AllTargetsExhausted) {
            if ($isStructuredNative) {
                return $this->deterministicNativeContext();
            }

            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        return AnalysisContextFactory::fromTarget($resolved);
    }

    /**
     * @return array{0: int, 1: bool, 2: int}
     */
    private function extractDocumentMetrics(?RepresentationRoutingMetrics $repr): array
    {
        if ($repr === null) {
            return [1, false, 0];
        }

        $manifest = $this->decodeJson($repr->coverageManifestJson);
        $meta = $this->decodeJson($repr->metaJson);

        $coverageUnit = is_string($manifest['unit'] ?? null) ? $manifest['unit'] : null;
        $sourceUnits = is_int($manifest['source_units'] ?? null) ? $manifest['source_units'] : null;
        $pageCount = max(
            1,
            $repr->pageCount
                ?? (is_int($meta['page_count'] ?? null) ? $meta['page_count'] : null)
                ?? ($coverageUnit === 'page' ? $sourceUnits : null)
                ?? 1,
        );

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

        $tokenEstimate = $repr->tokenEstimate;
        if ($tokenEstimate !== null && $tokenEstimate > 0) {
            $estimatedInputTokens = $tokenEstimate;
        } else {
            $sizeBytes = max(0, $repr->sizeBytes ?? 0);
            $bytesBased = (int) ceil($sizeBytes / 4);
            $isGridOrNonPaged = $repr->kind === RepresentationKind::TextGrid
                || ($coverageUnit !== null && $coverageUnit !== 'page');

            if ($isGridOrNonPaged) {
                $estimatedInputTokens = min(500_000, max(1, $bytesBased));
            } else {
                $estimatedInputTokens = $isScanned
                    ? min(500_000, $pageCount * 600)
                    : min(500_000, max($pageCount * 500, min($pageCount * 1500, $bytesBased)));
            }
        }

        return [$pageCount, $isScanned, $estimatedInputTokens];
    }

    /**
     * Sizes Screening triage admission from the bounded ScreeningPreviewBuilder payload
     * plus screening prompt & schema instead of the full multi-hundred-page document.
     */
    private function estimateScreeningInputTokens(?RepresentationRoutingMetrics $repr, int $fullDocumentTokens): int
    {
        $sizeBytes = $repr !== null ? max(0, $repr->sizeBytes ?? 0) : 0;
        // Bounded preview is <= 32,768 chars (~65,536 UTF-8 Cyrillic bytes max).
        $maxPreviewBytes = ScreeningPreviewBuilder::MAX_PREVIEW_CHARS * 2;
        $boundedPreviewBytes = $sizeBytes > 0
            ? min($sizeBytes, $maxPreviewBytes)
            : ($fullDocumentTokens > 0 ? min($fullDocumentTokens * 4, $maxPreviewBytes) : $maxPreviewBytes);

        $previewTokens = max(256, (int) ceil($boundedPreviewBytes / 3));
        if ($fullDocumentTokens > 0) {
            $previewTokens = min($previewTokens, max(256, $fullDocumentTokens));
        }

        $promptBytes = $this->resolveScreeningPromptBytes();
        $schemaBytes = strlen((new ScreeningContract)->task(new PromptSnapshot('Screening triage.', 1))->schema->json);
        $overheadTokens = (int) ceil(($promptBytes + $schemaBytes + self::SCREENING_FRAMING_BYTES) / 3);

        return $previewTokens + $overheadTokens;
    }

    private function resolveScreeningPromptBytes(): int
    {
        try {
            $composer = $this->prompts;
            if ($composer === null) {
                $container = Container::getInstance();
                if ($container->bound(PromptComposer::class)) {
                    $composer = $container->make(PromptComposer::class);
                }
            }
            if ($composer !== null) {
                $composed = $composer->compose(CorePromptStep::ScreeningClassify);
                if ($composed->systemPart !== '') {
                    return strlen($composed->systemPart);
                }
            }
        } catch (\Throwable) {
        }

        return self::FALLBACK_SCREENING_PROMPT_BYTES;
    }

    private function deterministicNativeEnabled(): bool
    {
        try {
            return app(EstimateParsingSettings::class)->deterministic_native_enabled;
        } catch (MissingSettings|QueryException) {
            return true;
        }
    }

    private function hasActiveScreeningPolicy(): bool
    {
        return DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::Screening->value)
            ->where('is_active', true)
            ->exists();
    }

    private function deterministicNativeContext(): PinnedLlmContext
    {
        return new PinnedLlmContext(
            provider: 'deterministic',
            account: 'native',
            apiVersion: 'v1',
            model: 'deterministic-native',
            routePolicyVersion: 'track1/1',
            options: [],
            thinking: [],
        );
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
