<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalRun;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;

/**
 * Контракт выполнения одного примера golden-датасета для {@see GoldenEvalGateService}.
 */
interface EvalPredictionGateway
{
    /**
     * @return array{
     *     estimates: list<array<string, mixed>>,
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     latency_ms: int,
     * }
     */
    public function predictExtraction(
        EvalRun $evalRun,
        DatasetExample $example,
        ResolvedExecutionTarget $target,
        ComposedPrompt $prompt,
        string $inputText,
    ): array;

    /**
     * @return array{
     *     result: ScreeningResult,
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     latency_ms: int,
     * }
     */
    public function predictScreening(
        EvalRun $evalRun,
        DatasetExample $example,
        ResolvedExecutionTarget $target,
        ComposedPrompt $prompt,
        string $inputText,
    ): array;
}
