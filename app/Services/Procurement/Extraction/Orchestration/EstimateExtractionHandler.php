<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\ReaskDecision;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\ValidatedOutputStore;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Container;

/** One bounded subrange per delivery; only WorkFinalizer accepts chunks or changes state. */
final readonly class EstimateExtractionHandler implements StageHandler
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisGeneration $generation,
        private StructuredTaskValidator $validator,
        private ValidatedOutputStore $outputs,
        private StructuredCallExecutor $executor,
        private AnalysisAssetRecovery $assetRecovery,
        private AnalysisSendPolicy $sendPolicy,
        private AttachedDocumentExtractionHandler $attached,
        private ?ChunkRepository $chunks = null,
        private ?ChunkStitcher $stitcher = null,
        private ?EstimateArithmeticVerifier $verifier = null,
        private ?ReaskPolicy $reaskPolicy = null,
        private ?AnalysisRequestRepository $requests = null,
        private ?AnalysisPlanRepository $plans = null,
        private ?VerificationContextBuilder $contextBuilder = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if ($input instanceof DocumentExtractionInput) {
            return $this->attached->execute($input, $execution);
        }
        if (! $input instanceof ExtractionWindowInput) {
            throw new \InvalidArgumentException('Extraction window input required.');
        }
        $progress = $execution->lease()->checkpoint->stageProgress ?? new ExtractionProgress;
        if (! $progress instanceof ExtractionProgress) {
            throw new \InvalidArgumentException('Unknown extraction progress codec.');
        }
        if ($progress->blocked !== null) {
            return new StageBlocked($progress->blocked);
        }
        $separate = $input->repairKey !== null;
        if ($separate && $progress->checkpoint === null && $progress->repairPayload === null) {
            $window = $this->analyses->windowFor($input);
            $base = $this->resolveChunkRepository()?->forWindow($window) ?? [];
            if (count($base) !== 1 || $base[0]->range != $window->range) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            return new StagePartial(new ExtractionProgress(
                repairAttempts: 1,
                repairPayload: (new AssembledRepairRepository)->payload($input),
                pendingFallbackChunkJson: $base[0]->canonicalRows,
            ), new MissingParts(['remaining_window_work']));
        }
        $isRepair = $progress->repairPayload !== null;
        try {
            $window = $this->analyses->windowFor($input);
            $snapshot = $window->run->recipe->tasks->task($isRepair ? TaskPurpose::Repair : TaskPurpose::Rows);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $checkpoint = $progress->checkpoint ?? new ExtractionCheckpoint([$window->range], []);
        if ($checkpoint->pending === []) {
            return new StageSucceeded(new ExtractionCompleted($checkpoint));
        }
        if ($separate && ! $isRepair) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }
        $range = $checkpoint->pending[0];
        $key = $window->subrangeKey($range)->hex;
        $ordinal = $isRepair ? $progress->repairAttempts : ($progress->reasks[$key] ?? 0);
        $task = $isRepair ? WindowExtractionTask::forRepair($window, $range) : WindowExtractionTask::for($window, $range);
        if ($task->schema->hash !== $snapshot->schema->hash) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        try {
            if (($asset = $this->assetRecovery->inspect($window->run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['next_declared_provider_operation']));
            }
            $receipt = $isRepair
                ? $this->generation->repairReceipt($window, $range, $ordinal, $task, $execution, $progress->repairPayload ?? [])
                : $this->generation->receipt($window, $range, $ordinal, $task, $execution);
        } catch (AgentHubPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($input->repairKey !== null && $failure instanceof OperationDenied
                && $execution->lease()->checkpoint?->providerRecoveryPlan === null
                && in_array($failure->getMessage(), RepairDeclined::REASONS, true)) {
                return new StageSucceeded(new RepairDeclined($input->repairKey, $failure->getMessage()));
            }
            if ($failure instanceof OperationDenied && ! $isRepair) {
                if ($failure->getMessage() === 'context_length_exceeded') {
                    return $this->splitSubrangeOnContextOverflow($window, $checkpoint, $range, $key, $progress);
                }
                if ($failure->getMessage() === 'inline_pdf_memory_limit' && $range->end - $range->start > 1) {
                    return $this->splitSubrangeOnContextOverflow(
                        $window,
                        $checkpoint,
                        $range,
                        $key,
                        $progress,
                        ignoreMinSpan: true,
                        indivisibleReason: BlockedReason::DocumentQuality,
                    );
                }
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
        $blocked = null;

        $consumedRepairTargetIdentity = $progress->repairPayload !== null
            ? SectionRepairTarget::payloadTargetIdentity($progress->repairPayload)
            : null;
        $requestsRepo = $this->resolveRequests();
        $ledgerPrimaryCost = $requestsRepo?->settledPrimaryCostUsd($window->run->documentVersionId);
        $receiptCost = $this->nullableReceiptCostUsd($receipt);
        $prevPrimary = $progress->primaryCostUsd !== '0.00000000' ? EstimateBcMath::parse($progress->primaryCostUsd) : null;
        $effectivePrimaryCost = $ledgerPrimaryCost ?? ($isRepair
            ? $prevPrimary
            : ($prevPrimary !== null && $receiptCost !== null
                ? EstimateBcMath::add($prevPrimary, $receiptCost, 8)
                : ($receiptCost ?? $prevPrimary)));
        $primaryCostUsd = $effectivePrimaryCost ?? '0.00000000';

        $docCumulative = $requestsRepo !== null ? $requestsRepo->cumulativeRepairCostUsd($window->run->documentVersionId) : '0.00000000';
        $prevCumulative = EstimateBcMath::parse($progress->cumulativeRepairCostUsd) ?? '0.00000000';
        $receiptCumulative = ($isRepair && $receiptCost !== null) ? EstimateBcMath::add($prevCumulative, $receiptCost, 8) : $prevCumulative;
        $cumulativeRepairCostUsd = bccomp($docCumulative, $receiptCumulative, 8) > 0 ? $docCumulative : $receiptCumulative;

        $docRepairAttempts = $requestsRepo?->documentRepairAttempts($window->run->documentVersionId) ?? 0;
        $repairAttempts = max($progress->repairAttempts, $docRepairAttempts);
        $repairReason = $progress->repairReason;
        $nextRepairPayload = null;
        $nextFallbackJson = null;

        if ($separate && $result->disposition === StructuredDisposition::Accepted) {
            $base = $progress->pendingFallbackChunkJson;
            if ($base === null || ! $this->validRevision($window, $base, $result, $progress->repairPayload ?? [])) {
                $result = new StructuredResult(StructuredDisposition::Unsupported);
            }
        }
        if ($result->disposition === StructuredDisposition::Accepted) {
            /** @var PageExtractionOutput|PageExtractionOutputV2|ExtractionOutput|ExtractionOutputV2 $data */
            $data = $result->data;
            $decision = ! $separate && count($pending) === 1 && $this->hasRepairTask($window)
                ? $this->evaluateWindowRepair(
                    $window,
                    $range,
                    $data,
                    $repairAttempts,
                    $effectivePrimaryCost,
                    $cumulativeRepairCostUsd,
                    $execution,
                )
                : null;
            if ($decision !== null && $decision->shouldReask) {
                $repairAttempts++;
                $repairReason = $decision->reason;
                $nextRepairPayload = $decision->repairPayload;
                $nextFallbackJson = CanonicalJson::encode($data->toArray());
            } else {
                if ($decision !== null) {
                    $repairReason = ($repairAttempts > 0 && $decision->reason === 'no_discrepancy')
                        ? 'repair_succeeded'
                        : $decision->reason;
                }
                $bytes = CanonicalJson::encode($data->toArray());
                $revision = $separate ? 1 : 0;
                if ($separate) {
                    $repairReason = 'repair_succeeded';
                }
                $id = ProcessUuid::derived('analysis-chunk:'.$window->run->id->value.':'.$window->windowKey.':'.$window->run->recipe->hash->hex.':'.$key.':'.$revision);
                $artifact = $this->outputs->put($bytes, $execution);
                $chunk = new ValidatedChunk($id, $window, $range, $revision, $artifact, $result);
                $accepted[] = new ChunkReference($id, $chunk->outputHash);
                array_shift($pending);
            }
        } elseif ($separate) {
            $base = $this->resolveChunkRepository()?->forWindow($window) ?? [];
            if (count($base) !== 1 || $base[0]->canonicalRows !== $progress->pendingFallbackChunkJson) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }
            $accepted[] = new ChunkReference($base[0]->id, $base[0]->outputHash);
            array_shift($pending);
            $repairReason = 'repair_response_invalid';
        } elseif ($isRepair && $progress->pendingFallbackChunkJson !== null) {
            $fallbackData = $this->restoreFallbackOutput($range, $progress->pendingFallbackChunkJson);
            $fallbackResult = new StructuredResult(StructuredDisposition::Accepted, $fallbackData);
            $bytes = CanonicalJson::encode($fallbackData->toArray());
            $id = ProcessUuid::derived('analysis-chunk:'.$window->run->id->value.':'.$window->windowKey.':'.$window->run->recipe->hash->hex.':'.$key.':0');
            $artifact = $this->outputs->put($bytes, $execution);
            $chunk = new ValidatedChunk($id, $window, $range, 0, $artifact, $fallbackResult);
            $accepted[] = new ChunkReference($id, $chunk->outputHash);
            array_shift($pending);
            $repairReason = 'repair_response_invalid';
        } else {
            $blocked = match ($result->disposition) {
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
        }

        $continuation = $result->disposition === StructuredDisposition::Accepted
            ? $this->generation->continuationForReceipt($window->run, $receipt, $execution->lease()->workId, TaskPurpose::fromPurpose($task->purpose))
            : $progress->geminiContinuation;

        return new StagePartial(
            new ExtractionProgress(
                checkpoint: new ExtractionCheckpoint($pending, $accepted, $splits),
                depths: $depths,
                reasks: $reasks,
                blocked: $blocked,
                chunk: $chunk,
                physicalCallId: new ProcessUuid($receipt->call->authorization->physicalCallId),
                receipt: $receipt,
                consumedRange: $range,
                geminiContinuation: $continuation,
                repairAttempts: $repairAttempts,
                primaryCostUsd: $primaryCostUsd,
                cumulativeRepairCostUsd: $cumulativeRepairCostUsd,
                repairReason: $repairReason,
                repairPayload: $nextRepairPayload,
                pendingFallbackChunkJson: $nextFallbackJson,
                consumedRepairTargetIdentity: $consumedRepairTargetIdentity,
            ),
            new MissingParts(['remaining_window_work']),
        );
    }

    private function splitSubrangeOnContextOverflow(
        AnalysisWindowSnapshot $window,
        ExtractionCheckpoint $checkpoint,
        PageRange|RowRange $range,
        string $key,
        ExtractionProgress $progress,
        bool $ignoreMinSpan = false,
        BlockedReason $indivisibleReason = BlockedReason::ExtractionIncomplete,
    ): StageOutcome {
        $pending = $checkpoint->pending;
        if ($pending === []) {
            return new StageBlocked($indivisibleReason);
        }
        $depths = $progress->depths;
        $splits = $checkpoint->splitCount;
        $blocked = $this->splitRangeInto($window, $range, $key, $depths, $pending, $splits, $ignoreMinSpan, $indivisibleReason);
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
        bool $ignoreMinSpan = false,
        BlockedReason $indivisibleReason = BlockedReason::ExtractionIncomplete,
    ): ?BlockedReason {
        $policy = $window->run->recipe->coverage;
        $depth = $depths[$key] ?? 0;
        $minSpan = $ignoreMinSpan ? 2 : 2 * $policy->minSpan;
        if ($range->end - $range->start < $minSpan || $splits >= $policy->maxSplits || $depth >= $policy->maxDepth) {
            return $indivisibleReason;
        }
        [$left, $right] = $range->split();
        $pending = [$left, $right, ...array_slice($pending, 1)];
        $depths[$window->subrangeKey($left)->hex] = $depth + 1;
        $depths[$window->subrangeKey($right)->hex] = $depth + 1;
        $splits++;

        return null;
    }

    private function hasRepairTask(AnalysisWindowSnapshot $window): bool
    {
        try {
            $window->run->recipe->tasks->task(TaskPurpose::Repair);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function evaluateWindowRepair(
        AnalysisWindowSnapshot $window,
        PageRange|RowRange $range,
        PageExtractionOutput|PageExtractionOutputV2|ExtractionOutput|ExtractionOutputV2 $data,
        int $repairAttempts,
        ?string $primaryCostUsd,
        string $cumulativeRepairCostUsd,
        ExecutionContext $execution,
    ): ?ReaskDecision {
        $chunksRepo = $this->resolveChunkRepository();
        $existingChunks = $chunksRepo !== null ? $chunksRepo->forWindow($window) : [];
        $bytes = CanonicalJson::encode($data->toArray());
        $proposedChunk = new ValidatedChunk(
            ProcessUuid::derived('analysis-chunk-verify:'.$window->run->id->value.':'.$window->windowKey.':'.$window->subrangeKey($range)->hex.':'.$repairAttempts),
            $window,
            $range,
            0,
            new ArtifactRef('local', 'pending', ContentHash::of($bytes)),
            new StructuredResult(StructuredDisposition::Accepted, $data),
        );

        $estimatePlan = $this->resolveEstimatePlan($window);
        if ($estimatePlan === null || $chunksRepo === null) {
            return null;
        }
        // A multi-window estimate is reviewed by the single publication successor.
        if (count($estimatePlan->windows) > 1) {
            return null;
        }
        $allChunks = [...$existingChunks, $proposedChunk];
        if (! $this->hasAnyRows($allChunks)) {
            // Partial totals-only output without assembled item rows yet.
            return null;
        }

        $stitcher = $this->stitcher ?? new ChunkStitcher;
        $stitched = $stitcher->stitch($estimatePlan, $allChunks);
        $analysisTrack = $this->analysisTrack($window->run->id->value);
        $verifiable = VerifiableEstimate::fromStitched($stitched);
        $ctx = $this->resolveContextBuilder()->buildForDocumentVersion(
            documentVersionId: $window->run->documentVersionId,
            arithmetic: $window->run->recipe->arithmetic,
            currentEstimateType: $verifiable->passport->estimateType,
            currentPeriodStart: $verifiable->passport->periodStart,
        );
        $verification = ($this->verifier ?? new EstimateArithmeticVerifier)->verify($verifiable, $ctx);

        $reaskPolicy = $this->reaskPolicy ?? new ReaskPolicy;
        $previewTargets = array_map(static fn (SectionRepairTarget $t): array => $t->toArray(), $verification->repairTargets);
        $previewPayload = [
            'mode' => 'extraction:repair',
            'targets' => $previewTargets,
        ];
        $upperBound = $this->generation->prepareRepairUpperBound(
            window: $window,
            range: $range,
            repairOrdinal: $repairAttempts + 1,
            task: WindowExtractionTask::forRepair($window, $range),
            context: $execution,
            repairPayload: $previewPayload,
        );

        $decision = $reaskPolicy->decide($verification, new ReaskBudgetContext(
            reaskCount: $repairAttempts,
            primaryCostUsd: $primaryCostUsd,
            reaskEstimatedCostUsd: $upperBound,
            cumulativeReaskCostUsd: $cumulativeRepairCostUsd,
            analysisTrack: $analysisTrack,
        ));

        if ($decision->shouldReask && $range instanceof PageRange && $decision->targets !== []) {
            if (! SectionRepairTarget::allWithin($decision->targets, $range, count($allChunks) === 1)) {
                return new ReaskDecision(
                    shouldReask: false,
                    targets: $decision->targets,
                    repairPayload: null,
                    reason: 'reask_target_outside_range',
                );
            }
        }

        return $decision;
    }

    private function resolveEstimatePlan(AnalysisWindowSnapshot $window): ?AnalysisWindowPlan
    {
        try {
            $plansRepo = $this->plans ?? Container::getInstance()->make(AnalysisPlanRepository::class);
            foreach ($plansRepo->plans($window->run) as $plan) {
                if ($plan->estimateOrdinal === $window->estimateOrdinal) {
                    return $plan;
                }
            }
        } catch (\Throwable) {
            // Do not grant a paid repair on an unverified single-window substitute.
        }

        return null;
    }

    /**
     * @param  StructuredResult<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $result
     * @param  array<string,mixed>  $payload
     */
    private function validRevision(AnalysisWindowSnapshot $window, string $base, StructuredResult $result, array $payload): bool
    {
        $plan = $this->resolveEstimatePlan($window);
        $repo = $this->resolveChunkRepository();
        if ($plan === null || $repo === null || $result->data === null) {
            return false;
        }
        try {
            $bytes = CanonicalJson::encode($result->data->toArray());
            if (! AssembledRepairGuard::preservesOutsidePages($base, $bytes, $payload, $window->sourceAnchors, $window->range instanceof RowRange)) {
                return false;
            }
            $chunks = [];
            foreach ($plan->windows as $sibling) {
                if ($sibling->id == $window->id) {
                    $chunks[] = new ValidatedChunk(ProcessUuid::derived('revision:'.$window->id->value), $window,
                        $window->range, 0, new ArtifactRef('local', 'pending', ContentHash::of($bytes)), $result);
                } else {
                    array_push($chunks, ...$repo->forWindow($sibling));
                }
            }
            $stitched = ($this->stitcher ?? new ChunkStitcher)->stitch($plan, $chunks);
            $estimate = VerifiableEstimate::fromStitched($stitched);
            $ctx = $this->resolveContextBuilder()->buildForDocumentVersion(
                documentVersionId: $window->run->documentVersionId,
                arithmetic: $window->run->recipe->arithmetic,
                currentEstimateType: $estimate->passport->estimateType,
                currentPeriodStart: $estimate->passport->periodStart,
            );

            return ! ($this->verifier ?? new EstimateArithmeticVerifier)->verify($estimate, $ctx)->hasMonetaryDiscrepancy();
        } catch (PublicationBlocked|\InvalidArgumentException|\JsonException) {
            return false;
        }
    }

    /** @param list<ValidatedChunk> $chunks */
    private function hasAnyRows(array $chunks): bool
    {
        foreach ($chunks as $chunk) {
            $decoded = json_decode($chunk->canonicalRows, true);
            if (is_array($decoded) && is_array($decoded['rows'] ?? null) && $decoded['rows'] !== []) {
                return true;
            }
        }

        return false;
    }

    private function restoreFallbackOutput(PageRange|RowRange $range, string $json): PageExtractionOutput|PageExtractionOutputV2|ExtractionOutput|ExtractionOutputV2
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid fallback chunk payload.');
        }
        $isV2 = array_key_exists('estimate_number', $decoded) || array_key_exists('passport', $decoded);

        return match (true) {
            $range instanceof PageRange && $isV2 => PageExtractionOutputV2::from($decoded),
            $range instanceof PageRange => PageExtractionOutput::from($decoded),
            $isV2 => ExtractionOutputV2::from($decoded),
            default => ExtractionOutput::from($decoded),
        };
    }

    /** @return numeric-string|null */
    private function nullableReceiptCostUsd(VerifiedReceipt $receipt): ?string
    {
        $cost = $receipt->assessment->cost;
        if ($cost === null) {
            return null;
        }
        $parsed = EstimateBcMath::parse($cost);

        return $parsed !== null && bccomp($parsed, '0', 8) >= 0 ? bcadd($parsed, '0', 8) : null;
    }

    private function resolveRequests(): ?AnalysisRequestRepository
    {
        if ($this->requests !== null) {
            return $this->requests;
        }
        try {
            return Container::getInstance()->make(AnalysisRequestRepository::class);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveChunkRepository(): ?ChunkRepository
    {
        if ($this->chunks !== null) {
            return $this->chunks;
        }
        try {
            return Container::getInstance()->make(ChunkRepository::class);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveContextBuilder(): VerificationContextBuilder
    {
        if ($this->contextBuilder !== null) {
            return $this->contextBuilder;
        }
        try {
            return Container::getInstance()->make(VerificationContextBuilder::class);
        } catch (\Throwable) {
            return new VerificationContextBuilder;
        }
    }

    private function analysisTrack(string $runId): ?string
    {
        try {
            return $this->inputs->analysisTrack($runId);
        } catch (\Throwable) {
            return null;
        }
    }
}
