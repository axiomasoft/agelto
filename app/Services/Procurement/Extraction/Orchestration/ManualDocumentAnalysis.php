<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Execution\ManualAnalysisCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Exceptions\Procurement\Ai\AnalysisReuseConflict;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;

/** An operator selects a model once. The existing document pipeline supplies the analysis input. */
final readonly class ManualDocumentAnalysis implements ReconcileCategory
{
    private const int PAGE_SIZE = 50;

    private const int MAX_PAGES = 20;

    private const int MAX_CHANGES = 50;

    public function __construct(
        private DocumentAnalysisRequestRepository $requests,
        private DocumentWorkRepository $documents,
        private AnalysisRepository $analyses,
        private AnalysisRunReadRepository $analysisRuns,
        private AnalysisFeeder $firstAnalysis,
        private RerunAnalysisAction $reruns,
        private RunStoreRepository $runs,
        private ProcessTransaction $transactions,
        private ?CancelWork $cancelWork = null,
    ) {}

    public function request(int $documentId, ProcessUuid $commandId, PinnedLlmContext $context, int $actorId, bool $forceFresh = false): void
    {
        $this->transactions->run(fn () => $this->requests->enqueueLocked($documentId, $commandId, $context, $actorId, $forceFresh));
    }

    /**
     * Re-runs an analysis on the target the routing policies choose now, the same way the
     * automatic pipeline admits a document, instead of a fixed environment profile.
     *
     * @throws OperationDenied when every route is exhausted
     */
    public function requestRoutedRerun(Analysis $analysis, int $actorId): void
    {
        // Resolve the target route before cancelling blocked work so an exhausted routing state aborts cleanly.
        $context = $this->reruns->routedContextForVersion($analysis->document_version_id);
        $this->requestRerun($analysis, $context, $actorId);
    }

    public function requestRerun(Analysis $analysis, PinnedLlmContext $context, int $actorId): void
    {
        $documentId = $analysis->documentVersion->document_id
            ?? throw new InvalidArgumentException('Документ не найден.');
        $effectiveRunId = $this->analyses->effectiveRunIdForVersion(
            documentVersionId: $analysis->document_version_id,
            fallbackRunId: $analysis->analysis_run_id,
            isActiveProjection: $analysis->superseded_at === null,
        );
        $blockers = $this->analyses->analyzeRerunBlockers($effectiveRunId);
        if ($blockers['has_unresolved_provider']) {
            throw new InvalidArgumentException('Невозможно перезапустить анализ: есть незавершённый или неподтверждённый запрос к провайдеру ИИ.');
        }
        if ($blockers['has_in_flight']) {
            throw new InvalidArgumentException('Дождитесь завершения или отмените текущую задачу анализа.');
        }
        if ($blockers['uncancelable_blocked_reasons'] !== []) {
            throw new InvalidArgumentException('Текущая задача заблокирована системным ограничением ('.implode(', ', $blockers['uncancelable_blocked_reasons']).') и требует решения через «Очередь задач».');
        }
        if ($blockers['cancelable_blocked_works'] !== []) {
            $this->cancelBlockedWorks($blockers['cancelable_blocked_works'], $actorId, throwOnRefusal: true);
        }

        $command = ProcessUuid::random();
        $this->transactions->run(function () use ($effectiveRunId, $command, $documentId, $context, $actorId): void {
            $previous = $this->analyses->getRun($effectiveRunId);
            $this->analyses->rerunSourceLocked($previous, ProcessUuid::derived('analysis-command:'.$command->value));
            $this->requests->enqueueLocked($documentId, $command, $context, $actorId);
        });
    }

    public function name(): string
    {
        return 'manual_document_analysis';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $changes = 0;
        $afterRequestedAt = null;
        $afterId = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            DaemonStopRequested::checkpoint($heartbeat);
            $requests = $this->requests->pending($afterRequestedAt, $afterId, self::PAGE_SIZE);
            if ($requests === []) {
                break;
            }

            foreach ($requests as $request) {
                DaemonStopRequested::checkpoint($heartbeat);
                try {
                    $command = $this->requests->command($request);
                } catch (\JsonException|InvalidArgumentException $failure) {
                    $changes += (int) $this->rejectInvalid($request, $failure);
                    if ($changes >= self::MAX_CHANGES) {
                        return $changes;
                    }

                    continue;
                }
                try {
                    $hasFile = $this->hasFile($request, $command->restoreVersionId);
                } catch (FilesystemException $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

                    continue;
                }

                $changes += (int) $this->advance($request, $command, $hasFile);
                if ($changes >= self::MAX_CHANGES) {
                    return $changes;
                }
            }

            if (count($requests) < self::PAGE_SIZE) {
                break;
            }

            $last = $requests[count($requests) - 1];
            $afterRequestedAt = $last->string('requested_at');
            $afterId = $last->string('id');
        }

        return $changes;
    }

    private function rejectInvalid(LedgerRow $request, \Throwable $failure): bool
    {
        $id = new ProcessUuid($request->string('id'));
        $rejected = $this->transactions->run(function () use ($request, $id): bool {
            if (! $this->requests->lockPending($request)) {
                return false;
            }
            $this->fail($id, 'document_analysis_unavailable');

            return true;
        });
        if ($rejected) {
            ProcessLog::deliveryWarning('manual_analysis_unavailable', [
                'request_id' => $id->value, 'reason' => 'invalid_snapshot',
            ], $failure);
        }

        return $rejected;
    }

    private function hasFile(LedgerRow $request, ?int $restoreVersionId): bool
    {
        if ($request->bool('deletion_marked')
            || ($restoreVersionId !== null && $restoreVersionId !== $request->nullableInt('current_version_id'))) {
            return false;
        }
        $disk = $request->nullableString('disk');
        $key = $request->nullableString('object_key');

        return $disk !== null && $key !== null && Storage::disk($disk)->fileExists($key);
    }

    private function advance(LedgerRow $request, ManualAnalysisCommand $command, bool $hasFile): bool
    {
        $documentId = $command->documentId;
        $id = $command->requestId;
        $versionId = $request->nullableInt('current_version_id');
        if ($command->previousRunId !== null) {
            try {
                $blockers = $this->analyses->analyzeRerunBlockers($command->previousRunId);
                if (! $blockers['has_unresolved_provider']
                    && ! $blockers['has_in_flight']
                    && $blockers['uncancelable_blocked_reasons'] === []
                    && $blockers['cancelable_blocked_works'] !== []) {
                    $this->cancelBlockedWorks($blockers['cancelable_blocked_works'], $command->actorId, throwOnRefusal: false);
                }
            } catch (InvalidArgumentException) {
                // Missing/drifted previous run is handled cleanly inside the locked transaction below.
            }
        }

        return $this->transactions->run(function () use ($request, $command, $hasFile, $documentId, $id, $versionId): bool {
            $head = $this->requests->lockDocumentHead($documentId);
            if ($head === null || ! $this->requests->lockPending($request)
                || $head->int('head_generation') !== $request->int('head_generation')
                || $head->nullableInt('current_version_id') !== $versionId) {
                return false;
            }
            if ($head->nullableString('removed_at') !== null) {
                $this->fail($id, 'document_removed');

                return true;
            }
            $restoreVersionId = $command->restoreVersionId;
            if ($restoreVersionId !== null && $restoreVersionId !== $versionId) {
                $this->fail($id, 'document_version_changed');

                return true;
            }
            $previous = $command->previousRunId?->value;
            if ($previous !== null && $previous !== $head->nullableString('current_analysis_run_id')) {
                $this->fail($id, 'document_version_changed');

                return true;
            }
            $marked = $this->documents->markedSourceLocked($versionId);
            if ($marked !== null && (! $marked->bool('evicted') || $restoreVersionId === null)) {
                $this->fail($id, 'document_download_unavailable');

                return true;
            }
            if ($marked === null && $request->bool('deletion_marked')) {
                // Storage was restored after the snapshot. Verify the file outside the next transaction.
                return false;
            }
            if ($versionId === null || ! $hasFile || $marked !== null) {
                $archive = $request->nullableInt('parent_version_id');
                $parent = $request->nullableInt('parent_document_id');
                $pending = $archive === null
                    ? $this->documents->ensureAnalysisDownloadLocked($documentId, $id, $head->int('head_generation'))
                    : $parent !== null && $restoreVersionId !== null && ! $request->bool('archive_attempted')
                        && $this->documents->reprepare($parent, $id, $command->actorId, archiveVersionId: $archive);
                if ($pending) {
                    return false;
                }
                $this->fail($id, 'document_download_unavailable');

                return true;
            }

            return $this->startAnalysis($command, $versionId, $head->nullableString('current_analysis_run_id'));
        });
    }

    private function startAnalysis(ManualAnalysisCommand $command, int $versionId, ?string $previousRun): bool
    {
        $id = $command->requestId;
        $candidate = $previousRun === null ? $this->analyses->preparedCandidate($versionId) : null;
        if ($previousRun === null && $candidate === null) {
            if (! $this->documents->preparationEnded($versionId)) {
                return false;
            }
            $this->fail($id, 'document_preparation_unavailable');

            return true;
        }
        if ($previousRun !== null && $this->analysisRuns->activeDefault($versionId) !== null) {
            return false;
        }

        if ($previousRun !== null && $this->documents->needsRepresentationRestore($versionId)) {
            if ($this->documents->reprepare($command->documentId, $id, $command->actorId)
                || ! $this->documents->preparationEnded($versionId)) {
                return false;
            }
            $this->fail($id, 'document_preparation_unavailable');

            return true;
        }

        try {
            if ($candidate !== null) {
                $this->firstAnalysis->launchPreparedCandidate($candidate, $command->context, $command->actorId, $id, $command->forceFresh);
            } else {
                $this->reruns->runFromRun(new ProcessUuid($previousRun), $command->context,
                    commandId: $command->commandId, actorId: $command->actorId, requestQueued: true);
            }
        } catch (AnalysisReuseConflict) {
            return false;
        } catch (InvalidArgumentException $failure) {
            ProcessLog::deliveryWarning('manual_analysis_unavailable', [
                'request_id' => $id->value,
                'document_version_id' => $versionId,
                'exception' => $failure::class,
            ]);
            $this->fail($id, 'document_analysis_unavailable');
        }

        return true;
    }

    private function fail(ProcessUuid $id, string $reason): void
    {
        $this->runs->failCreatedRunLocked($id, $reason, ProcessUuid::derived('document-analysis-failed:'.$id->value),
            ProcessUuid::derived('document-analysis-failed-project:'.$id->value));
    }

    /**
     * @param  list<array{id: string, transition_seq: int}>  $works
     */
    private function cancelBlockedWorks(array $works, int $actorId, bool $throwOnRefusal): void
    {
        $canceller = $this->cancelWork ?? app(CancelWork::class);
        foreach ($works as $work) {
            $result = $canceller->execute(
                workId: new WorkId(new ProcessUuid($work['id'])),
                reason: 'manual_analysis_rerun',
                expectedTransitionSeq: $work['transition_seq'],
                actorId: $actorId,
            );
            if (in_array($result->status, [
                WorkMutationStatus::Applied,
                WorkMutationStatus::Terminal,
                WorkMutationStatus::NotFound,
            ], true)) {
                continue;
            }
            if ($throwOnRefusal) {
                throw new InvalidArgumentException('Не удалось отменить заблокированную задачу перед повторным запуском.');
            }
        }
    }
}
