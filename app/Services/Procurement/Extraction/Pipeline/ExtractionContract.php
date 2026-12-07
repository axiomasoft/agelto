<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Llm\Requests\PromptSnapshot;
use App\Dto\Llm\Requests\StructuredTask;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Services\Llm\PromptComposer;

/** Staged contract factory; not registered as a live stage handler. */
final class ExtractionContract
{
    public function __construct(
        private readonly ?PromptComposer $prompts = null,
    ) {}

    /**
     * @param  array<string, int>  $anchors
     * @return StructuredTask<ExtractionOutput>
     */
    public function task(RowRange $range, int $estimateOrdinal, array $anchors): StructuredTask
    {
        $prompts = $this->prompts ?? app(PromptComposer::class);
        $composed = $prompts->compose(
            EstimatePromptStep::ExtractionRows,
            [ExtractionOutput::class],
        );
        if ($composed->systemPart === '') {
            throw new \LogicException('Missing pinned extraction prompt for step extraction:rows.');
        }
        $version = max(1, ...array_values($composed->promptVersionSet));

        /** @var StructuredTask<ExtractionOutput> $task */
        $task = new StructuredTask(ExtractionOutput::class, new PromptSnapshot($composed->systemPart, $version), TaskPurpose::Rows,
            new ExtractionSemanticValidator(expected: $range, estimateOrdinal: $estimateOrdinal, sourceAnchors: $anchors,
                arithmetic: ExtractionSemanticValidator::configuredArithmetic()));

        return $task;
    }
}
