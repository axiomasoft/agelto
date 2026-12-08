<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\StructuredResult;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\StructuredDisposition;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Llm\Execution\StructuredCallExecutor;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Validation\StructuredTaskValidator;
use App\Services\Procurement\Extraction\Pipeline\ValidatedOutputStore;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;

/** One bounded subrange per delivery; only WorkFinalizer accepts chunks or changes state. */
final readonly class ExtractionHandler implements StageHandler
{
    public function __construct(private AnalysisRepository $analyses, private AnalysisGeneration $generation,
        private StructuredTaskValidator $validator, private ValidatedOutputStore $outputs,
        private StructuredCallExecutor $executor, private AnalysisAssetRecovery $assetRecovery, private AnalysisSendPolicy $sendPolicy,
        private AttachedDocumentExtractionHandler $attached) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if ($input instanceof DocumentExtractionInput) {
            return $this->attached->execute($input, $execution);
        }
        if (! $input instanceof ExtractionWindowInput) {
            throw new \InvalidArgumentException('Extraction window input required.');
        }
        try {
            $window = $this->analyses->windowFor($input);
            $snapshot = $window->run->recipe->tasks->task(TaskPurpose::Rows);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $progress = $execution->lease()->checkpoint->stageProgress ?? new ExtractionProgress;
        if (! $progress instanceof ExtractionProgress) {
            throw new \InvalidArgumentException('Unknown extraction progress codec.');
        }
        if ($progress->blocked !== null) {
            return new StageBlocked($progress->blocked);
        }
        $checkpoint = $progress->checkpoint ?? new ExtractionCheckpoint([$window->range], []);
        if ($checkpoint->pending === []) {
            return new StageSucceeded(new ExtractionCompleted($checkpoint));
        }
        $range = $checkpoint->pending[0];
        $key = $window->subrangeKey($range)->hex;
        $ordinal = $progress->reasks[$key] ?? 0;
        $task = WindowExtractionTask::for($window, $range);
        if ($task->schema->hash !== $snapshot->schema->hash) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        try {
            if (($asset = $this->assetRecovery->inspect($window->run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['next_declared_provider_operation']));
            }
            $receipt = $this->generation->receipt($window, $range, $ordinal, $task, $execution);
        } catch (AgentHubPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($failure instanceof OperationDenied && $failure->getMessage() === 'context_length_exceeded') {
                return $this->splitSubrangeOnContextOverflow($window, $checkpoint, $range, $key, $progress);
            }

            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $finishReason = 'unknown';
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $finishReason = $response->finishReason;
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException $failure) {
            ProcessLog::deliveryWarning('llm_response_decode_failed', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
            ]);
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        if ($result->disposition !== StructuredDisposition::Accepted) {
            ProcessLog::deliveryWarning('llm_validation_rejected', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'disposition' => $result->disposition->value,
                'finish_reason' => $finishReason,
                'reask_ordinal' => $ordinal,
                'error_count' => count($result->errors),
            ]);
        }
        $pending = $checkpoint->pending;
        $accepted = $checkpoint->acceptedChunks;
        $splits = $checkpoint->splitCount;
        $depths = $progress->depths;
        $reasks = $progress->reasks;
        $chunk = null;
        $blocked = match ($result->disposition) {
            StructuredDisposition::Accepted => (function () use ($result, $window, $key, $execution, &$accepted, &$pending, &$chunk): null {
                $bytes = CanonicalJson::encode($result->data?->toArray());
                $id = ProcessUuid::derived('analysis-chunk:'.$window->run->id->value.':'.$window->windowKey.':'.$window->run->recipe->hash->hex.':'.$key.':0');
                $artifact = $this->outputs->put($bytes, $execution);
                $chunk = new ValidatedChunk($id, $window, $range = $pending[0], 0, $artifact, $result);
                $accepted[] = new ChunkReference($id, $chunk->outputHash);
                array_shift($pending);

                return null;
            })(),
            StructuredDisposition::SplitRequired => $this->splitRangeInto($window, $range, $key, $depths, $pending, $splits),
            StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics => $ordinal === 0
                ? (static function () use (&$reasks, $key): null {
                    $reasks[$key] = 1;

                    return null;
                })()
                : ($result->disposition === StructuredDisposition::InvalidSchema ? BlockedReason::AiResponseInvalid : BlockedReason::SemanticReviewRequired),
            StructuredDisposition::Refusal => BlockedReason::ModelRefusal,
            StructuredDisposition::Incomplete => BlockedReason::ModelResponseIncomplete,
            StructuredDisposition::Unsupported => BlockedReason::UnsupportedProviderOutcome,
        };

        $continuation = $result->disposition === StructuredDisposition::Accepted
            ? $this->generation->continuationForReceipt($window->run, $receipt, $execution->lease()->workId, $task->purpose)
            : $progress->geminiContinuation;

        return new StagePartial(new ExtractionProgress(new ExtractionCheckpoint($pending, $accepted, $splits), $depths, $reasks, $blocked,
            $chunk, new ProcessUuid($receipt->call->authorization->physicalCallId), $receipt, $range, geminiContinuation: $continuation), new MissingParts(['remaining_window_work']));
    }

    private function splitSubrangeOnContextOverflow(
        AnalysisWindowSnapshot $window,
        ExtractionCheckpoint $checkpoint,
        PageRange|RowRange $range,
        string $key,
        ExtractionProgress $progress,
    ): StageOutcome {
        $pending = $checkpoint->pending;
        if ($pending === []) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }
        $depths = $progress->depths;
        $splits = $checkpoint->splitCount;
        $blocked = $this->splitRangeInto($window, $range, $key, $depths, $pending, $splits);
        if ($blocked !== null) {
            return new StageBlocked($blocked);
        }

        return new StagePartial(
            new ExtractionProgress(
                checkpoint: new ExtractionCheckpoint($pending, $checkpoint->acceptedChunks, $splits),
                depths: $depths,
                reasks: $progress->reasks,
            ),
            new MissingParts(['remaining_window_work']),
        );
    }

    /**
     * @param  array<string, int>  $depths
     * @param  non-empty-list<PageRange|RowRange>  $pending
     *
     * @param-out non-empty-list<PageRange|RowRange>  $pending
     */
    private function splitRangeInto(
        AnalysisWindowSnapshot $window,
        PageRange|RowRange $range,
        string $key,
        array &$depths,
        array &$pending,
        int &$splits,
    ): ?BlockedReason {
        $policy = $window->run->recipe->coverage;
        $depth = $depths[$key] ?? 0;
        if ($range->end - $range->start < 2 * $policy->minSpan || $splits >= $policy->maxSplits || $depth >= $policy->maxDepth) {
            return BlockedReason::ExtractionIncomplete;
        }
        [$left, $right] = $range->split();
        $pending = [$left, $right, ...array_slice($pending, 1)];
        $depths[$window->subrangeKey($left)->hex] = $depth + 1;
        $depths[$window->subrangeKey($right)->hex] = $depth + 1;
        $splits++;

        return null;
    }
}
