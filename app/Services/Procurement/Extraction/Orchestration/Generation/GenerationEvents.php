<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;

final readonly class GenerationEvents
{
    public function __construct(
        private ?AnalysisAttemptJournal $journal,
    ) {}

    public function journal(): AnalysisAttemptJournal
    {
        return $this->journal ?? app(AnalysisAttemptJournal::class);
    }

    public function recordDirectContextEvent(
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        PinnedLlmContext $llmContext,
        string $purpose,
        string $outcome,
        ?string $physicalCallId = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $effort = is_string($llmContext->thinking['effort'] ?? null) && trim($llmContext->thinking['effort']) !== ''
            ? trim($llmContext->thinking['effort'])
            : null;
        $remoteProvider = is_string($llmContext->options['remote_provider'] ?? null) && trim($llmContext->options['remote_provider']) !== ''
            ? trim($llmContext->options['remote_provider'])
            : null;
        $provider = $remoteProvider !== null && $remoteProvider !== $llmContext->provider
            ? $llmContext->provider.'/'.$remoteProvider
            : $llmContext->provider;

        $this->journal()->recordSafely(
            analysisRunId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            outcome: $outcome,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            model: $llmContext->model,
            effort: $effort,
            provider: $provider,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            errorCode: $errorCode,
            errorSummary: $errorSummary,
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }
}
