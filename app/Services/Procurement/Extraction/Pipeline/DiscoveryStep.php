<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;

/** A bounded part of the screening work, with its own pinned task/identity/reask budget. */
final readonly class DiscoveryStep
{
    public function __construct(private AnalysisGeneration $generation, private StructuredTaskValidator $validator,
        private StructuredCallExecutor $executor, private AnalysisAssetRecovery $assets,
        private AnalysisSendPolicy $sendPolicy,
        private ?AnalysisRequestRepository $requests = null,
        private ?ComplexityGuard $complexityGuard = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function execute(AnalysisRunSnapshot $run, ScreeningProgress $progress, ExecutionContext $execution): StageOutcome
    {
        $source = $run->source ?? throw new \InvalidArgumentException('Independent source manifest required.');
        $requiresRawPdfVision = $progress->discovery !== null
            ? $progress->discovery->requiresRawPdfVision
            : $this->resolveRequiresRawPdfVision($run, $progress);
        $checkpoint = $progress->discovery ?? new DiscoveryCheckpoint($run->initialDiscoveryRanges(), requiresRawPdfVision: $requiresRawPdfVision);
        $checkpoint->assertPartition($source);
        $range = $checkpoint->pending[0] ?? throw new \LogicException('Discovery already complete.');
        $key = $run->discoveryInputHash($range)->hex;
        $ordinal = $checkpoint->reasks[$key] ?? 0;
        try {
            $snapshot = $run->recipe->tasks->task(TaskPurpose::Discovery);
            $task = new StructuredTask(
                PageDiscoveryOutput::class,
                $snapshot->prompt,
                TaskPurpose::Discovery,
                new DiscoverySemanticValidator($range, $checkpoint->assignments),
                new CanonicalSchema((new JsonSchemaGenerator)->generate(PageDiscoveryOutput::class, canonical: true)),
            );
            if ($task->schema->hash !== $snapshot->schema->hash) {
                FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            if (($asset = $this->assets->inspect($run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['discovery']));
            }
            $receipt = $this->generation->discoveryReceipt($run, $range, $ordinal, $task, $execution, $checkpoint->requiresRawPdfVision);
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($failure instanceof OperationDenied) {
                if ($failure->getMessage() === OperationDenialCode::ContextLengthExceeded->value) {
                    return $this->splitRangeOnContextOverflow($run, $progress, $checkpoint, $range, $key);
                }
                if ($failure->getMessage() === OperationDenialCode::InlinePdfMemoryLimit->value && $range->end - $range->start > 1) {
                    return $this->splitRangeOnContextOverflow(
                        $run,
                        $progress,
                        $checkpoint,
                        $range,
                        $key,
                        ignoreMinSpan: true,
                        indivisibleReason: BlockedReason::DocumentQuality,
                    );
                }
            }

            return $this->sendPolicy->fromFailure($failure, $progress, 'discovery');
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException) {
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        if ($result->disposition !== StructuredDisposition::Accepted) {
            $willReask = $ordinal === 0 && in_array($result->disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true);
            $dispositionFailure = LlmFailure::fromStructuredDisposition($result->disposition, $willReask);
            if ($dispositionFailure !== null) {
                FailureClassifier::record($dispositionFailure);
            }
        }
        $pending = $checkpoint->pending;
        $assignments = $checkpoint->assignments;
        $depths = $checkpoint->depths;
        $reasks = $checkpoint->reasks;
        $splits = $checkpoint->splitCount;
        $blocked = match ($result->disposition) {
            StructuredDisposition::Accepted => (function () use ($result, &$assignments, &$pending): null {
                $data = $result->data ?? throw new \LogicException('Accepted discovery has no data.');
                foreach ($data->pages as $page) {
                    $assignments[$page->page_index] = $page->estimate_ordinal;
                }
                ksort($assignments, SORT_NUMERIC);
                array_shift($pending);

                return null;
            })(),
            StructuredDisposition::SplitRequired => $this->splitRangeInto($run, $range, $key, $depths, $pending, $splits),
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
            ? $this->generation->continuationForReceipt($run, $receipt, $execution->lease()->workId, TaskPurpose::Discovery)
            : $progress->geminiContinuation;

        return new StagePartial(new ScreeningProgress(
            reaskOrdinal: $progress->reaskOrdinal,
            result: $progress->result,
            blocked: $blocked,
            physicalCallId: new ProcessUuid($receipt->call->authorization->physicalCallId),
            receipt: $receipt,
            discovery: new DiscoveryCheckpoint($pending, $assignments, $depths, $reasks, $splits, $checkpoint->requiresRawPdfVision),
            consumedRange: $range,
            columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
            hybridExcelEscalated: $progress->hybridExcelEscalated,
            hybridEscalationReason: $progress->hybridEscalationReason,
            geminiContinuation: $continuation,
        ), new MissingParts(['discovery']));
    }

    private function resolveRequiresRawPdfVision(AnalysisRunSnapshot $run, ScreeningProgress $progress): bool
    {
        $stored = ($this->requests ?? app(AnalysisRequestRepository::class))->readDocumentRoutingInputs($run->documentVersionId);
        if (($stored['requires_raw_pdf_vision'] ?? false) === true) {
            return true;
        }
        $screening = $progress->result;
        if (! $screening instanceof ScreeningOutputV2 && ! $screening instanceof ScreeningResult) {
            return false;
        }
        $row = $this->inputs->routingMetrics($run->representationId);
        if ($row === null) {
            return false;
        }

        return ($this->complexityGuard ?? new ComplexityGuard)
            ->evaluate($screening, PrepareRoutingMetrics::fromRepresentationRow($row))
            ->requiresRawPdfVision;
    }

    private function splitRangeOnContextOverflow(
        AnalysisRunSnapshot $run,
        ScreeningProgress $progress,
        DiscoveryCheckpoint $checkpoint,
        PageRange $range,
        string $key,
        bool $ignoreMinSpan = false,
        BlockedReason $indivisibleReason = BlockedReason::ExtractionIncomplete,
    ): StageOutcome {
        $pending = $checkpoint->pending;
        $depths = $checkpoint->depths;
        $splits = $checkpoint->splitCount;
        $blocked = $this->splitRangeInto($run, $range, $key, $depths, $pending, $splits, $ignoreMinSpan, $indivisibleReason);
        if ($blocked !== null) {
            FailureClassifier::record(
                $indivisibleReason === BlockedReason::DocumentQuality
                    ? LlmFailure::InlinePdfMemoryLimit
                    : LlmFailure::ContextLengthExceeded
            );

            return new StageBlocked($blocked);
        }

        return new StagePartial(
            new ScreeningProgress(
                reaskOrdinal: $progress->reaskOrdinal,
                result: $progress->result,
                discovery: new DiscoveryCheckpoint($pending, $checkpoint->assignments, $depths, $checkpoint->reasks, $splits, $checkpoint->requiresRawPdfVision),
                columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                hybridExcelEscalated: $progress->hybridExcelEscalated,
                hybridEscalationReason: $progress->hybridEscalationReason,
                geminiContinuation: $progress->geminiContinuation,
            ),
            new MissingParts(['discovery']),
        );
    }

    /**
     * @param  array<string, int>  $depths
     * @param  list<PageRange>  $pending
     */
    private function splitRangeInto(
        AnalysisRunSnapshot $run,
        PageRange $range,
        string $key,
        array &$depths,
        array &$pending,
        int &$splits,
        bool $ignoreMinSpan = false,
        BlockedReason $indivisibleReason = BlockedReason::ExtractionIncomplete,
    ): ?BlockedReason {
        $depth = $depths[$key] ?? 0;
        $policy = $run->recipe->coverage;
        $minSpan = $ignoreMinSpan ? 2 : 2 * $policy->minSpan;
        if ($range->end - $range->start < $minSpan || $depth >= $policy->maxDepth || $splits >= $policy->maxSplits) {
            return $indivisibleReason;
        }
        [$left, $right] = $range->split();
        array_shift($pending);
        $pending = [$left, $right, ...$pending];
        $depths[$run->discoveryInputHash($left)->hex] = $depth + 1;
        $depths[$run->discoveryInputHash($right)->hex] = $depth + 1;
        $splits++;

        return null;
    }
}
