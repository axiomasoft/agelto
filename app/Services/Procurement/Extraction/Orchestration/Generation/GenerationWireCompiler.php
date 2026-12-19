<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Providers\GeminiInteractionsClient;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;

final readonly class GenerationWireCompiler
{
    public function __construct(
        private StructuredCallExecutor $executor,
    ) {}

    /**
     * @param  list<ProviderFileAsset>  $geminiFiles
     */
    public function compileGenerationWire(
        bool $isGeminiInteractions,
        TaskPurpose $purpose,
        ProviderOperationPlan $plan,
        string $origin,
        array $geminiFiles,
        RowRange|PageRange|PositionRange|null $targetRange,
        ?string $previousInteractionId,
    ): ProviderWireRequest {
        if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
            $client = new GeminiInteractionsClient($origin);
            $uploaded = $geminiFiles[0] ?? null;
            if ($uploaded instanceof ProviderFileAsset && $uploaded->key->mime === 'application/pdf' && $targetRange instanceof PageRange) {
                $contextStart = $purpose === TaskPurpose::Rows && $targetRange->start > 0
                    ? $targetRange->start - 1
                    : $targetRange->start;
                $startPage = max(1, $contextStart + 1);
                $endPage = max($startPage, $targetRange->end);

                return $client->compilePageSlice(
                    plan: $plan,
                    file: $uploaded,
                    startPage: $startPage,
                    endPage: $endPage,
                    contentLayers: ['page_image', 'page_text'],
                    resolution: 'high',
                    mimeType: 'application/pdf',
                    previousInteractionId: $previousInteractionId,
                );
            }
            if ($previousInteractionId !== null) {
                return $client->compileContinuation($plan, $previousInteractionId, $origin);
            }
        }

        return $this->executor->compileGeneration(plan: $plan, origin: $origin);
    }
}
