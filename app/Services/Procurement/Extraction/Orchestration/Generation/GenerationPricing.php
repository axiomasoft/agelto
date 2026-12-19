<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;

final readonly class GenerationPricing
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private AnalysisProviderConnections $connections,
        private AnalysisRepresentation $representation,
    ) {}

    /**
     * Computes the priced upper bound (USD, scale 8) for a proposed repair request before sending.
     *
     * @param  StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $task
     * @param  array<string, mixed>  $repairPayload
     */
    public function prepareRepairUpperBound(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
        int $repairOrdinal,
        StructuredTask $task,
        ExecutionContext $context,
        array $repairPayload,
    ): ?string {
        try {
            $lease = $context->lease();
            $purpose = TaskPurpose::fromPurpose($task->purpose);
            $llmContext = $this->mapping->effectiveContext($window->run, $lease->workId, $purpose);
            $connection = $this->connections->for($llmContext);
            $fields = [
                'range' => $range->fields(),
                'estimate_ordinal' => $window->estimateOrdinal,
                'anchors' => $window->anchorsFor($range),
                'repair_payload' => $repairPayload,
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ];
            $text = $this->representation->text(run: $window->run, context: $context);
            if ($window->run->source !== null) {
                $coverage = $this->representation->coverage(run: $window->run);
                $text = match (true) {
                    $range instanceof PositionRange => $this->representation->positionSlice($text, $coverage, $window->run->source, $range),
                    $range instanceof RowRange => $this->representation->gridSlice($text, $window->run->source, $range),
                    default => $this->representation->anchored(text: $text, range: $range, coverage: $coverage, size: $window->run->source->logicalPageLines),
                };
            }
            $token = substr(hash('sha256', $window->run->recipe->hash->hex.':'.$window->run->representationHash->hex), 0, 12);
            $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);
            $user = $document."\n\n".CanonicalJson::encode([...$fields, 'semantic_reask_ordinal' => $repairOrdinal]);
            $generation = new ProviderGenerationInput(
                system: $task->prompt,
                user: $user,
                schema: (new ProviderSchemaCompiler)->compile($task->schema),
                files: [],
                capabilities: null,
                purpose: $task->purpose,
                inlineFiles: [],
            );
            $pricing = $this->tightenCatalogPricing($connection->pricing, $task->prompt->content, $user, $generation, $llmContext->provider);

            return $pricing->upperBound;
        } catch (\Throwable) {
            return null;
        }
    }

    public function tightenCatalogPricing(
        PricingSnapshot $pricing,
        string $system,
        string $user,
        ProviderGenerationInput $generation,
        string $provider,
        RowRange|PageRange|PositionRange|null $targetRange = null,
        ?string $previousInteractionId = null,
        int $routingEstimatedTokens = 0,
        ?int $actualAttachmentPages = null,
        ?int $predecessorUsedTokens = null,
        ?TaskPurpose $purpose = null,
        int $fallbackPageCount = 1,
    ): PricingSnapshot {
        $compiledSchema = $provider === BuiltinProvider::OpenAi->value
            ? (new OpenAiStrictSchemaCompiler)->strictify($generation->schema->definition)
            : $generation->schema->definition;
        $schemaBytes = strlen(CanonicalJson::encode($compiledSchema));
        $framingBytes = 512;

        if ($actualAttachmentPages !== null && $actualAttachmentPages > 0) {
            $pageCount = $actualAttachmentPages;
        } elseif ($targetRange instanceof PageRange) {
            $contextLead = $purpose === TaskPurpose::Rows && $targetRange->start > 0 ? 1 : 0;
            $pageCount = max(1, ($targetRange->end - $targetRange->start) + $contextLead);
        } else {
            $pageCount = max(1, $fallbackPageCount);
        }

        $multimodalTokens = 0;
        foreach ($generation->inlineFiles as $inline) {
            $multimodalTokens += max($pageCount * 3_000, intdiv($inline->decodedBytes, 64));
        }
        foreach ($generation->files as $file) {
            if ($file->key->mime === 'application/pdf') {
                $multimodalTokens += $pageCount * 1_500;
            } else {
                $byteEstimate = $file->fileSizeBytes !== null ? intdiv($file->fileSizeBytes, 4) : 0;
                $multimodalTokens += max(2_048, $byteEstimate, $routingEstimatedTokens);
            }
        }
        $inheritedTokens = ($previousInteractionId !== null && $previousInteractionId !== '')
            ? ($predecessorUsedTokens !== null && $predecessorUsedTokens > 0
                ? $predecessorUsedTokens
                : max(4_096, $routingEstimatedTokens))
            : 0;

        if (! str_starts_with($pricing->boundEvidence, 'catalog:') && $multimodalTokens === 0 && $inheritedTokens === 0) {
            return $pricing;
        }

        // Conservative UTF-8 byte-based token bound covers system, user, compiled schema, framing, and multimodal inputs.
        $textBound = max(4096, strlen($system) + strlen($user) + $schemaBytes + $framingBytes);
        $multimodalBound = $textBound + $multimodalTokens + $inheritedTokens;
        if (str_starts_with($pricing->boundEvidence, 'catalog:')) {
            $tightInputMax = ($multimodalTokens > 0 || $inheritedTokens > 0)
                ? max($pricing->inputMaxTokens, $multimodalBound)
                : min($pricing->inputMaxTokens, $textBound);
        } else {
            $tightInputMax = max($pricing->inputMaxTokens, $multimodalBound);
        }

        if ($tightInputMax === $pricing->inputMaxTokens) {
            return $pricing;
        }

        return new PricingSnapshot(
            currency: $pricing->currency,
            version: $pricing->version,
            purpose: $pricing->purpose,
            inputMaxTokens: $tightInputMax,
            outputMaxTokens: $pricing->outputMaxTokens,
            thinkingMaxTokens: $pricing->thinkingMaxTokens,
            thinkingIncludedInOutput: $pricing->thinkingIncludedInOutput,
            inputPerMillion: $pricing->inputPerMillion,
            outputPerMillion: $pricing->outputPerMillion,
            thinkingPerMillion: $pricing->thinkingPerMillion,
            fixedCharge: $pricing->fixedCharge,
            cacheCreateCharge: $pricing->cacheCreateCharge,
            storageTokenHoursMax: $pricing->storageTokenHoursMax,
            storagePerTokenHour: $pricing->storagePerTokenHour,
            boundEvidence: $pricing->boundEvidence,
            validUntil: $pricing->validUntil,
            cachedInputPerMillion: $pricing->cachedInputPerMillion,
            schemaVersion: $pricing->schemaVersion,
            cacheWrite30mPerMillion: $pricing->cacheWrite30mPerMillion,
            cacheWrite12hPerMillion: $pricing->cacheWrite12hPerMillion,
            longContextThresholdTokens: $pricing->longContextThresholdTokens,
            longContextInputMultiplier: $pricing->longContextInputMultiplier,
            longContextOutputMultiplier: $pricing->longContextOutputMultiplier,
            serviceTier: $pricing->serviceTier,
            tierMultiplier: $pricing->tierMultiplier,
            regionalMultiplier: $pricing->regionalMultiplier,
            plannedCacheTtl: $pricing->plannedCacheTtl,
        );
    }
}
