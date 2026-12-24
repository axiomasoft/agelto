<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ProviderApiSurface;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Container;

final readonly class GenerationAttachments
{
    public function __construct(
        private AnalysisCatalogRepository $catalog,
        private GenerationSourceFiles $files,
        private GeminiAssetPreparation $gemini,
    ) {}

    private function openAiCapabilities(PinnedLlmContext $context): ?ProviderCapabilities
    {
        $pinnedBreakpoints = $context->options['prompt_cache_breakpoints'] ?? null;
        $pinnedTtlsRaw = $context->options['prompt_cache_ttls'] ?? null;
        $hasPinnedBreakpoints = is_bool($pinnedBreakpoints);
        $hasPinnedTtls = is_string($pinnedTtlsRaw);

        $container = Container::getInstance();
        $model = $container->bound('db')
            ? $this->catalog->model($context)
            : null;
        if ($model === null && ! $hasPinnedBreakpoints && ! $hasPinnedTtls) {
            return null;
        }
        $caps = $model !== null ? $model->capabilities : [];
        $ttls = $hasPinnedTtls
            ? array_values(array_filter(explode(',', $pinnedTtlsRaw), static fn (string $v): bool => $v !== ''))
            : array_values(array_filter(
                is_array($caps['prompt_cache_ttls'] ?? null) ? $caps['prompt_cache_ttls'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            ));
        $breakpoints = $hasPinnedBreakpoints
            ? $pinnedBreakpoints
            : (($caps['prompt_cache_breakpoints'] ?? false) === true);
        $rawMinCacheTokens = $caps['prompt_cache_min_tokens'] ?? null;
        $minCacheTokens = is_int($rawMinCacheTokens) || is_numeric($rawMinCacheTokens)
            ? max(1, (int) $rawMinCacheTokens)
            : 4096;

        return new ProviderCapabilities(
            context: $context,
            apiSurface: ProviderApiSurface::Responses->value,
            version: 'catalog/2',
            validUntil: gmdate('c', time() + 86400),
            files: (bool) ($caps['files_api'] ?? false),
            explicitCache: (bool) ($caps['explicit_context_cache'] ?? false),
            implicitCache: (bool) ($caps['implicit_context_cache'] ?? false),
            minimumCacheTokens: $minCacheTokens,
            maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
            maximumTtlSeconds: 172800,
            evidence: $model !== null ? 'catalog:'.$model->model_key : 'pinned:'.$context->model,
            promptCacheTtls: $ttls,
            promptCacheBreakpoints: $breakpoints,
        );
    }

    /**
     * @return array{list<ProviderFileAsset>, list<InlineFileAttachment>, ?ProviderCapabilities, ?int, RowRange|PageRange|PositionRange|null}
     */
    public function prepare(
        AnalysisRunSnapshot $run,
        ExecutionContext $context,
        PinnedLlmContext $llmContext,
        AnalysisProviderConnection $connection,
        TaskPurpose $purpose,
        RowRange|PageRange|PositionRange|null $targetRange,
        bool $isolated,
        bool $requiresRawPdfVision,
        bool $isGeminiInteractions,
        int $pageCount,
    ): array {
        $visionRange = $targetRange;
        if ($targetRange instanceof PositionRange && $requiresRawPdfVision) {
            $owned = $run->source?->positionAnchors($targetRange) ?? throw new OperationDenied('raw_pdf_vision_source_unavailable');
            $visionRange = new PageRange(min($owned), max($owned) + 1);
        }
        $geminiFiles = [];
        $geminiCapabilities = null;
        $actualAttachmentPages = null;
        $textOnlyPurpose = in_array($purpose, [TaskPurpose::Screening, TaskPurpose::ExtractTechSpecProposal], true);
        if ($llmContext->provider === BuiltinProvider::Gemini->value && ! $textOnlyPurpose) {
            if (($isGeminiInteractions && ! $run->usesPositionPlan()) || $requiresRawPdfVision) {
                $geminiCapabilities = $this->gemini->geminiCapabilities(
                    $llmContext,
                    $isGeminiInteractions ? ProviderApiSurface::Interactions->value : ProviderApiSurface::GenerateContent->value,
                );
                $sliceStart = null;
                $sliceEnd = null;
                if (! $isGeminiInteractions || $isolated) {
                    if ($visionRange instanceof RowRange) {
                        throw new OperationDenied('gemini_page_capable_route_required');
                    }
                    if ($visionRange instanceof PageRange) {
                        $zeroStart = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                            ? $visionRange->start - 1
                            : $visionRange->start;
                        $sliceStart = max(1, $zeroStart + 1);
                        $sliceEnd = max($sliceStart, $visionRange->end);
                        $slicePages = $sliceEnd - $sliceStart + 1;
                        if ($slicePages > 120) {
                            throw new OperationDenied('gemini_page_capable_route_required');
                        }
                        if ($run->source !== null && $sliceStart === 1 && $sliceEnd === $run->source->pageCount) {
                            $sliceStart = null;
                            $sliceEnd = null;
                        }
                        $actualAttachmentPages = $slicePages;
                    } else {
                        $wholePages = $run->source !== null ? $run->source->pageCount : max(1, $pageCount);
                        if ($wholePages > 120) {
                            throw new OperationDenied('gemini_page_capable_route_required');
                        }
                        $actualAttachmentPages = $wholePages;
                    }
                } elseif ($requiresRawPdfVision && $visionRange instanceof RowRange) {
                    throw new OperationDenied('gemini_page_capable_route_required');
                }

                $uploaded = $this->gemini->prepareGeminiAssets(
                    run: $run,
                    llmContext: $llmContext,
                    context: $context,
                    connection: $connection,
                    requirePdfMagic: $requiresRawPdfVision,
                    sliceStart: $sliceStart,
                    sliceEnd: $sliceEnd,
                );
                if ($uploaded !== null) {
                    $geminiFiles = [$uploaded];
                    if ($isGeminiInteractions && $uploaded->key->mime === 'application/pdf') {
                        if ($visionRange instanceof PageRange) {
                            $contextStart = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                                ? $visionRange->start - 1
                                : $visionRange->start;
                            $actualAttachmentPages = max(1, $visionRange->end - $contextStart);
                        } else {
                            $actualAttachmentPages = $run->source !== null ? $run->source->pageCount : max(1, $pageCount);
                        }
                    }
                } elseif ($requiresRawPdfVision) {
                    throw new OperationDenied('raw_pdf_vision_source_unavailable');
                }
            }
        }

        $inlineFiles = [];
        $openAiCapabilities = null;
        if ($llmContext->provider === BuiltinProvider::OpenAi->value) {
            $openAiCapabilities = $this->openAiCapabilities($llmContext);
            if (! $textOnlyPurpose
                && $requiresRawPdfVision
                && $visionRange instanceof PageRange) {
                $contextPage = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                    ? $visionRange->start - 1
                    : null;
                $zeroStart = $contextPage !== null ? min($visionRange->start, $contextPage) : $visionRange->start;
                $actualAttachmentPages = max(1, $visionRange->end - $zeroStart);
                $deadlineAt = microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0);
                $inlineAttachment = $this->files->sliceWindowPdf(
                    documentVersionId: $run->documentVersionId,
                    range: $visionRange,
                    contextPage: $contextPage,
                    deadlineAt: $deadlineAt,
                    execution: $context,
                );
                if ($inlineAttachment === null) {
                    throw new OperationDenied('raw_pdf_vision_source_unavailable');
                }
                $inlineFiles[] = $inlineAttachment;
            } elseif (! $textOnlyPurpose && $requiresRawPdfVision) {
                throw new OperationDenied('raw_pdf_vision_source_unavailable');
            }
        }

        return [$geminiFiles, $inlineFiles, $geminiCapabilities ?? $openAiCapabilities, $actualAttachmentPages, $visionRange];
    }
}
