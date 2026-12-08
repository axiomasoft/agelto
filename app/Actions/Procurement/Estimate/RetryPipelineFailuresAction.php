<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Routing\AllTargetsExhausted;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\ComplexityTier;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Exceptions\Llm\OperationDenied;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\Routing\SmartTargetResolver;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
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
        private AnalysisProviderConnections $connections,
        private SmartTargetResolver $targetResolver,
        private ProcessTransaction $transactions,
        private RunStoreRepository $runs,
    ) {}

    /**
     * @return array{retried_work_items: int, requeued_discrepancy_estimates: int, skipped: int}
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
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$runId->value]);

            $existing = LedgerRow::one(
                'SELECT configuration_snapshot::text AS snapshot FROM prc_process_runs WHERE id = ? FOR UPDATE',
                [$runId->value],
            );
            if ($existing !== null) {
                return self::decodeSelection(CanonicalJson::decodeAssocObject($existing->string('snapshot')));
            }

            $failedWorkRows = DB::table('prc_process_work as w')
                ->whereIn('w.stage', self::PIPELINE_STAGES)
                ->where('w.state', 'failed_item')
                ->whereNotExists(static function (Builder $query): void {
                    $query->select(DB::raw('1'))
                        ->from('prc_process_work as s')
                        ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
                })
                ->orderByDesc('w.updated_at')
                ->orderByDesc('w.id')
                ->limit(50)
                ->get(['w.id', 'w.transition_seq']);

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
                $discrepancyEstimates = Estimate::query()
                    ->publicPlatform()
                    ->primary()
                    ->with('documentVersion:id,document_id')
                    ->where('validation_status', EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value)
                    ->whereHas('documentVersion.document', static function ($documents): void {
                        $documents->whereNull('removed_at')
                            ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id');
                    })
                    ->orderByDesc('id')
                    ->limit(200)
                    ->get(['id', 'document_version_id']);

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
                $skipped++;
            }
        }

        if ($canRequeueDiscrepancies && $selection['discrepancy_targets'] !== []) {
            $context = $this->resolveRetryContext();
            foreach ($selection['discrepancy_targets'] as $target) {
                $docId = $target['document_id'];
                $versionId = $target['version_id'];
                $itemCommandId = ProcessUuid::derived("pipeline-retry-discrepancy:{$commandId->value}:{$docId}");
                $itemRunId = ProcessUuid::derived('analysis-command:'.$itemCommandId->value);

                if (LedgerRow::one('SELECT id FROM prc_process_runs WHERE id = ?', [$itemRunId->value]) !== null) {
                    $requeuedDiscrepancies++;

                    continue;
                }

                if (
                    $context === null
                    || $this->analysisRequests->hasPending($docId)
                    || $this->analysisRuns->findActive($versionId) !== null
                ) {
                    $skipped++;

                    continue;
                }

                try {
                    $this->manualAnalysis->request(
                        documentId: $docId,
                        commandId: $itemCommandId,
                        context: $context,
                        actorId: $actor->id,
                        forceFresh: true,
                    );
                    $requeuedDiscrepancies++;
                } catch (InvalidArgumentException|OperationDenied) {
                    $skipped++;
                }
            }
        }

        $this->transactions->run(function () use ($runId, $commandId, $actor): void {
            $runRow = LedgerRow::one('SELECT discovery_outcome FROM prc_process_runs WHERE id = ? FOR UPDATE', [$runId->value]);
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

    private function resolveRetryContext(): ?PinnedLlmContext
    {
        $resolved = $this->targetResolver->resolve(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
            tier: ComplexityTier::High,
        ));
        if ($resolved instanceof AllTargetsExhausted) {
            $resolved = $this->targetResolver->resolve(new TargetSelectionRequest(
                docType: 'estimate',
                purpose: TaskPurpose::Rows,
                tier: ComplexityTier::High,
            ));
        }
        if (! $resolved instanceof AllTargetsExhausted) {
            return SmartTargetResolver::toPinnedContext($resolved);
        }

        try {
            return $this->connections->preferred()->context;
        } catch (\Throwable) {
            return null;
        }
    }
}
