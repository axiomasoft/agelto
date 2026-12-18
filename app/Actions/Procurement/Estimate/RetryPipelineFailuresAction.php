<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Estimate\Review\RetrySelectionRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class RetryPipelineFailuresAction
{
    /** @var list<string> */
    private const array PIPELINE_STAGES = [
        'download',
        'prepare',
        'screening',
        'extraction',
        'publication',
    ];

    public function __construct(
        private ProcessOperatorCommands $commands,
        private ManualDocumentAnalysis $manualAnalysis,
        private DocumentAnalysisRequestRepository $analysisRequests,
        private AnalysisRunReadRepository $analysisRuns,
        private RerunAnalysisAction $reruns,
        private ProcessTransaction $transactions,
        private RunStoreRepository $runs,
        private RetrySelectionRepository $records = new RetrySelectionRepository,
    ) {}

    /**
     * @return array{retried_work_items: int, requeued_discrepancy_estimates: int, skipped: int, skip_reasons: array<string, int>}
     */
    public function execute(User $actor, ProcessUuid $commandId, string $reason): array
    {
        if (
            ! $actor->hasPermission(ProcessControlPermission::EstimatePipelineControlPageView, panelId: 'admin')
            || ! $actor->hasPermission(ProcessControlPermission::RetryFailedItem, panelId: 'admin')
        ) {
            throw new AuthorizationException('Недостаточно прав для массового повтора сбойных задач.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Укажите причину повторного запуска.');
        }

        $runId = ProcessUuid::derived('pipeline-retry-bulk:'.$commandId->value);
        $triggerKey = 'pipeline-retry-bulk:'.$commandId->value;
        $canRequeueDiscrepancies = $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin');

        // Persist the fixed target selection under $commandId BEFORE executing any item so replays
        // operate exclusively on the original batch and never grab item #51.
        $selection = $this->transactions->run(function () use ($actor, $commandId, $runId, $triggerKey, $canRequeueDiscrepancies): array {
            $existing = $this->runs->lockCommandSnapshot($runId);
            if ($existing !== null) {
                return self::decodeSelection(CanonicalJson::decodeAssocObject($existing->string('snapshot')));
            }

            $failedWorkRows = $this->records->unretriedFailures(self::PIPELINE_STAGES);

            /** @var list<array{id: string, transition_seq: int}> $workTargets */
            $workTargets = [];
            foreach ($failedWorkRows as $row) {
                if (is_string($row->id) && is_numeric($row->transition_seq)) {
                    $workTargets[] = [
                        'id' => $row->id,
                        'transition_seq' => (int) $row->transition_seq,
                    ];
                }
            }

            /** @var list<array{document_id: int, version_id: int}> $discrepancyTargets */
            $discrepancyTargets = [];
            if ($canRequeueDiscrepancies) {
                $discrepancyEstimates = $this->records->discrepancies();

                /** @var array<int, true> $seenDocs */
                $seenDocs = [];
                foreach ($discrepancyEstimates as $estimate) {
                    $version = $estimate->documentVersion;
                    if ($version === null || isset($seenDocs[$version->document_id])) {
                        continue;
                    }
                    $seenDocs[$version->document_id] = true;
                    $discrepancyTargets[] = [
                        'document_id' => (int) $version->document_id,
                        'version_id' => (int) $version->id,
                    ];
                    if (count($discrepancyTargets) >= 50) {
                        break;
                    }
                }
            }

            $this->runs->storeRun(
                id: $runId,
                kind: RunKind::Manual,
                triggerKey: $triggerKey,
                profileId: null,
                configuration: new VersionedPayload(CanonicalJson::encode([
                    'pipeline' => 'pipeline_retry_bulk',
                    'command_id' => $commandId->value,
                    'work_targets' => $workTargets,
                    'discrepancy_targets' => $discrepancyTargets,
                ]), 1),
                requestedBy: $actor->id,
                eventId: ProcessUuid::derived('pipeline-retry-bulk-evt:'.$commandId->value),
                projectionMessageId: ProcessUuid::derived('pipeline-retry-bulk-proj:'.$commandId->value),
            );

            return [
                'work_targets' => $workTargets,
                'discrepancy_targets' => $discrepancyTargets,
            ];
        });

        $retriedWorkItems = 0;
        $requeuedDiscrepancies = 0;
        $skipped = 0;
        /** @var array<string, int> $skipReasons */
        $skipReasons = [];
        $recordSkip = static function (string $reasonCode) use (&$skipped, &$skipReasons): void {
            $skipped++;
            $skipReasons[$reasonCode] = ($skipReasons[$reasonCode] ?? 0) + 1;
        };

        foreach ($selection['work_targets'] as $target) {
            $workUuid = $target['id'];
            $itemCommandId = ProcessUuid::derived("pipeline-retry-work:{$commandId->value}:{$workUuid}");
            $result = $this->commands->retryFailedItem(
                actor: $actor,
                workId: new WorkId(new ProcessUuid($workUuid)),
                expectedTransitionSeq: $target['transition_seq'],
                commandId: $itemCommandId,
                reason: $trimmedReason,
            );
            if ($result->status->isSettled()) {
                $retriedWorkItems++;
            } else {
                $recordSkip('work_not_retried');
            }
        }

        if ($canRequeueDiscrepancies && $selection['discrepancy_targets'] !== []) {
            foreach ($selection['discrepancy_targets'] as $target) {
                $docId = $target['document_id'];
                $versionId = $target['version_id'];
                $itemCommandId = ProcessUuid::derived("pipeline-retry-discrepancy:{$commandId->value}:{$docId}");
                $itemRunId = ProcessUuid::derived('analysis-command:'.$itemCommandId->value);

                if ($this->runs->hasRun($itemRunId)) {
                    $requeuedDiscrepancies++;

                    continue;
                }

                if (
                    $this->analysisRequests->hasPending($docId)
                    || $this->analysisRuns->findActive($versionId) !== null
                ) {
                    $recordSkip('already_active');

                    continue;
                }

                try {
                    $context = $this->reruns->routedContextForVersion($versionId);
                    $this->manualAnalysis->request(
                        documentId: $docId,
                        commandId: $itemCommandId,
                        context: $context,
                        actorId: $actor->id,
                        forceFresh: true,
                    );
                    $requeuedDiscrepancies++;
                } catch (InvalidArgumentException) {
                    $recordSkip('missing_representation');
                } catch (OperationDenied) {
                    $recordSkip('routes_exhausted');
                }
            }
        }

        $this->transactions->run(function () use ($runId, $commandId, $actor): void {
            $runRow = $this->runs->lockDiscovery($runId);
            if ($runRow !== null && $runRow->string('discovery_outcome') === 'collecting') {
                $this->runs->completeCreatedRunLocked(
                    runId: $runId,
                    eventId: ProcessUuid::derived('pipeline-retry-bulk-close:'.$commandId->value),
                    projectionMessageId: ProcessUuid::derived('pipeline-retry-bulk-close-proj:'.$commandId->value),
                    actor: ActorKind::Operator,
                    actorId: $actor->id,
                );
            }
        });

        return [
            'retried_work_items' => $retriedWorkItems,
            'requeued_discrepancy_estimates' => $requeuedDiscrepancies,
            'skipped' => $skipped,
            'skip_reasons' => $skipReasons,
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array{work_targets: list<array{id: string, transition_seq: int}>, discrepancy_targets: list<array{document_id: int, version_id: int}>}
     */
    private static function decodeSelection(array $decoded): array
    {
        $workTargets = [];
        $rawWork = is_array($decoded['work_targets'] ?? null) ? $decoded['work_targets'] : [];
        foreach ($rawWork as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && is_numeric($entry['transition_seq'] ?? null)) {
                $workTargets[] = [
                    'id' => $entry['id'],
                    'transition_seq' => (int) $entry['transition_seq'],
                ];
            }
        }

        $discrepancyTargets = [];
        $rawDiscrepancies = is_array($decoded['discrepancy_targets'] ?? null) ? $decoded['discrepancy_targets'] : [];
        foreach ($rawDiscrepancies as $entry) {
            if (is_array($entry) && is_numeric($entry['document_id'] ?? null) && is_numeric($entry['version_id'] ?? null)) {
                $discrepancyTargets[] = [
                    'document_id' => (int) $entry['document_id'],
                    'version_id' => (int) $entry['version_id'],
                ];
            }
        }

        return [
            'work_targets' => $workTargets,
            'discrepancy_targets' => $discrepancyTargets,
        ];
    }
}
