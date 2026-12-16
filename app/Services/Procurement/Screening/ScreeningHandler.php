<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningCompleted;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Pipeline\DiscoveryStep;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;

/** One bounded operation; acceptance and every state change belong to WorkFinalizer. */
final readonly class ScreeningHandler implements StageHandler
{
    public function __construct(private AnalysisRepository $analyses, private AnalysisGeneration $generation,
        private ScreeningContract $contract, private StructuredTaskValidator $validator, private ProcessClock $clock,
        private StructuredCallExecutor $executor, private AnalysisAssetRecovery $assetRecovery, private AnalysisSendPolicy $sendPolicy, private DiscoveryStep $discovery, private ScreeningPolicy $policy, private AnalysisRepresentation $representation,
        private ?NativeEstimateTrack $nativeTrack = null,
        private ?HybridExcelTrack $hybridTrack = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof ScreeningInput) {
            throw new \InvalidArgumentException('Screening input required.');
        }
        try {
            $run = $this->analyses->forScreening($input);
            $snapshot = $run->recipe->tasks->task(TaskPurpose::Screening);
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        if ($run->source === null && in_array($run->recipe->analyzerVersion, ['estimate-pages/1', AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER], true)) {
            try {
                $execution->tick();
                $row = $this->inputs->textCoverage($run->representationId);
                if ($row === null || $row->int('version') !== 1) {
                    FailureClassifier::record(EstimatePipelineFailure::ExtractionIncomplete);

                    return new StageBlocked(BlockedReason::ExtractionIncomplete);
                }
                $source = $this->representation->source($this->representation->text($run, $execution), $run->representationHash, $row->string('coverage'));

                return new StagePartial(new ScreeningProgress(preparedSource: $source), new MissingParts(['source_manifest_committed']));
            } catch (DependencyUnavailable) {
                return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
            } catch (\InvalidArgumentException|OperationDenied) {
                FailureClassifier::record(EstimatePipelineFailure::ExtractionIncomplete);

                return new StageBlocked(BlockedReason::ExtractionIncomplete);
            }
        }
        $progress = $execution->lease()->checkpoint->stageProgress ?? new ScreeningProgress;
        if (! $progress instanceof ScreeningProgress) {
            throw new \InvalidArgumentException('Unknown screening progress codec.');
        }
        if ($progress->blocked !== null) {
            if (($classified = FailureClassifier::fromUnambiguousProcessReason($progress->blocked->value)) !== null) {
                FailureClassifier::record($classified);
            }

            return new StageBlocked($progress->blocked);
        }
        if ($progress->result !== null) {
            if ($progress->hybridExcelCompleted) {
                return new StageSucceeded(new ScreeningCompleted(
                    runId: $run->id,
                    sourceWorkId: $execution->lease()->workId,
                    result: $progress->result,
                    deterministicNative: false,
                    hybridExcel: true,
                ));
            }
            if (! $progress->deterministicNative
                && $this->policy->pipeline($progress->result->document_type)?->usesWindowPlan()
                && $this->policy->decideForRun($progress->result, $run->recipe->screening)->disposition === ScreeningDisposition::Extract) {
                if (! $progress->hybridExcelEscalated) {
                    $hybridTrack = $this->hybridTrack ?? new HybridExcelTrack(
                        representation: $this->representation,
                        generation: $this->generation,
                        executor: $this->executor,
                        validator: $this->validator,
                        assetRecovery: $this->assetRecovery,
                        sendPolicy: $this->sendPolicy,
                        requests: app(AnalysisRequestRepository::class),
                    );
                    if ($hybridTrack->isEligibleForRun($run, $progress->result)) {
                        return $hybridTrack->executeColumnMapperStep($run, $progress, $execution);
                    }
                }
                if ($run->source !== null && ($progress->discovery === null || $progress->discovery->pending !== [])) {
                    return $this->discovery->execute($run, $progress, $execution);
                }
            }

            return new StageSucceeded(new ScreeningCompleted($run->id, $execution->lease()->workId, $progress->result, $progress->deterministicNative));
        }
        $task = $this->contract->taskForSnapshot($snapshot);
        if ($task === null) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $hasPendingProviderOp = $execution->lease()->checkpoint?->providerRecoveryPlan instanceof ProviderRecoveryPlan
            || $this->hasActiveProviderRequest($execution->lease()->workId);
        $supportsNativeResultType = in_array($task->responseType, [ScreeningOutputV2::class, ScreeningResult::class], true);
        $nativeTrack = $this->nativeTrack ?? new NativeEstimateTrack($this->representation);
        if (! $hasPendingProviderOp && $supportsNativeResultType && $nativeTrack->supports($run)) {
            try {
                $syntheticV2 = $nativeTrack->buildSyntheticScreening($run, $execution);
                $synthetic = match ($task->responseType) {
                    ScreeningOutputV2::class => $syntheticV2,
                    ScreeningResult::class => $syntheticV2->toScreeningResult(),
                };

                return new StagePartial(
                    new ScreeningProgress(result: $synthetic, deterministicNative: true),
                    new MissingParts(['screening_finalization']),
                );
            } catch (NativeParseException $exception) {
                $nativeFailure = FailureClassifier::describe($exception->failure());
                ProcessLog::deliveryWarning('native_parser_fallback', [
                    'stage' => 'screening',
                    'analysis_run_id' => $run->id->value,
                    'document_version_id' => $run->documentVersionId,
                    'reason_code' => $exception->reasonCode,
                    'message' => $exception->getMessage(),
                    'failure_code' => $nativeFailure['failure_code'],
                    'failure_recovery' => $nativeFailure['failure_recovery'],
                ]);
            } catch (DependencyUnavailable) {
                return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
            }
        }
        try {
            if (($asset = $this->assetRecovery->inspect($run, $execution)) !== null) {
                return new StagePartial($progress->withRecoveredAsset($asset), new MissingParts(['next_declared_provider_operation']));
            }
            $receipt = $this->generation->screeningReceipt($run, $progress->reaskOrdinal, $task, $execution);
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (DependencyUnavailable) {
            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (\InvalidArgumentException) {
            FailureClassifier::record(EstimatePipelineFailure::InvalidRecipeConfiguration);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $finishReason = 'unknown';
        try {
            $response = $this->executor->decodeGeneration($receipt);
            $finishReason = $response->finishReason;
            $result = $this->validator->validate($task, $response->modelJson, $response->finishReason, unexpectedContent: $response->unexpectedContent);
        } catch (\JsonException $failure) {
            $decodeFailure = FailureClassifier::describe(LlmFailure::UnsupportedProviderOutcome);
            ProcessLog::deliveryWarning('llm_response_decode_failed', [
                'stage' => 'screening',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
                'failure_code' => $decodeFailure['failure_code'],
                'failure_recovery' => $decodeFailure['failure_recovery'],
            ]);
            $result = new StructuredResult(StructuredDisposition::Unsupported);
        }
        $ordinal = $progress->reaskOrdinal;
        $reask = in_array($result->disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true) && $ordinal === 0;
        if ($result->disposition !== StructuredDisposition::Accepted) {
            $dispositionFailure = LlmFailure::fromStructuredDisposition($result->disposition, $reask);
            $dispositionMeta = $dispositionFailure !== null ? FailureClassifier::record($dispositionFailure) : null;
            $warningContext = [
                'stage' => 'screening',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'disposition' => $result->disposition->value,
                'finish_reason' => $finishReason,
                'reask_ordinal' => $ordinal,
                'error_count' => count($result->errors),
            ];
            if ($dispositionMeta !== null) {
                $warningContext['failure_code'] = $dispositionMeta['failure_code'];
                $warningContext['failure_recovery'] = $dispositionMeta['failure_recovery'];
            }
            ProcessLog::deliveryWarning('llm_validation_rejected', $warningContext);
        }
        $blocked = match ($result->disposition) {
            StructuredDisposition::Accepted => null,
            StructuredDisposition::InvalidSchema => $ordinal === 0 ? null : BlockedReason::AiResponseInvalid,
            StructuredDisposition::InvalidSemantics => $ordinal === 0 ? null : BlockedReason::SemanticReviewRequired,
            StructuredDisposition::Refusal => BlockedReason::ModelRefusal,
            StructuredDisposition::Incomplete => BlockedReason::ModelResponseIncomplete,
            StructuredDisposition::Unsupported => BlockedReason::UnsupportedProviderOutcome,
            StructuredDisposition::SplitRequired => BlockedReason::ModelResponseIncomplete,
        };
        $screening = ($result->data instanceof ScreeningOutputV2
            || $result->data instanceof ScreeningResult
            || $result->data instanceof LegacyScreeningResult
            || $result->data instanceof LegacyOptionalFieldsScreeningResult)
            ? $result->data
            : null;

        return new StagePartial(new ScreeningProgress($reask ? 1 : $ordinal, $screening, $blocked,
            new ProcessUuid($receipt->call->authorization->physicalCallId), $receipt), new MissingParts(['screening_finalization']));
    }

    private function hasActiveProviderRequest(WorkId $workId): bool
    {
        return $this->inputs->hasActiveRequest($workId->value->value);
    }
}
