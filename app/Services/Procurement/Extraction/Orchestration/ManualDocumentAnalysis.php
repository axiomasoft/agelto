<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Ai\AnalysisReuseConflict;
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
    public function __construct(
        private DocumentAnalysisRequestRepository $requests,
        private DocumentWorkRepository $documents,
        private AnalysisRepository $analyses,
        private AnalysisRunReadRepository $analysisRuns,
        private AnalysisFeeder $firstAnalysis,
        private RerunAnalysisAction $reruns,
        private RunStoreRepository $runs,
        private ProcessTransaction $transactions,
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
        $this->requestRerun($analysis, $this->reruns->routedContextForVersion($analysis->document_version_id), $actorId);
    }

    public function requestRerun(Analysis $analysis, PinnedLlmContext $context, int $actorId): void
    {
        $command = ProcessUuid::random();
        $previous = $this->analyses->getRun(new ProcessUuid($analysis->analysis_run_id
            ?? throw new InvalidArgumentException('Для повторного анализа нужен текущий результат.')));
        $documentId = $analysis->documentVersion->document_id
            ?? throw new InvalidArgumentException('Документ не найден.');
        $this->transactions->run(function () use ($previous, $command, $documentId, $context, $actorId): void {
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
        foreach ($this->requests->pending() as $request) {
            $heartbeat?->__invoke();
            try {
                $hasFile = $this->hasFile($request);
            } catch (FilesystemException $failure) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

                continue;
            }

            $changes += (int) $this->advance($request, $hasFile);
        }

        return $changes;
    }

    private function hasFile(LedgerRow $request): bool
    {
        $restoreVersionId = $request->nullableInt('restore_version_id');
        if ($request->bool('deletion_marked')
            || ($restoreVersionId !== null && $restoreVersionId !== $request->nullableInt('current_version_id'))) {
            return false;
        }
        $disk = $request->nullableString('disk');
        $key = $request->nullableString('object_key');

        return $disk !== null && $key !== null && Storage::disk($disk)->fileExists($key);
    }

    private function advance(LedgerRow $request, bool $hasFile): bool
    {
        $documentId = $request->int('document_id');
        $id = new ProcessUuid($request->string('id'));
        $versionId = $request->nullableInt('current_version_id');

        return $this->transactions->run(function () use ($request, $hasFile, $documentId, $id, $versionId): bool {
            $head = $this->requests->lockDocumentHead($documentId);
            if ($head === null || ! $this->requests->lockPending($id)
                || $head->int('head_generation') !== $request->int('head_generation')
                || $head->nullableInt('current_version_id') !== $versionId) {
                return false;
            }
            if ($head->nullableString('removed_at') !== null) {
                $this->fail($id, 'document_removed');

                return true;
            }
            $restoreVersionId = $request->nullableInt('restore_version_id');
            if ($restoreVersionId !== null && $restoreVersionId !== $versionId) {
                $this->fail($id, 'document_version_changed');

                return true;
            }
            $previous = $request->nullableString('previous_analysis_run_id');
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
                        && $this->documents->reprepare($parent, $id, $request->int('requested_by'), archiveVersionId: $archive);
                if ($pending) {
                    return false;
                }
                $this->fail($id, 'document_download_unavailable');

                return true;
            }

            return $this->startAnalysis($request, $id, $versionId, $head->nullableString('current_analysis_run_id'));
        });
    }

    private function startAnalysis(LedgerRow $request, ProcessUuid $id, int $versionId, ?string $previousRun): bool
    {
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

        $actor = $request->int('requested_by');
        try {
            $context = self::restoreContext($request);
            if ($candidate !== null) {
                $this->firstAnalysis->launchPreparedCandidate($candidate, $context, $actor, $id, $request->bool('force_fresh'));
            } else {
                $this->reruns->runFromRun(new ProcessUuid($previousRun), $context,
                    commandId: new ProcessUuid($request->string('command_id')), actorId: $actor, requestQueued: true);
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

    private static function restoreContext(LedgerRow $request): PinnedLlmContext
    {
        try {
            return PinnedLlmContext::restore($request->nullableString('llm') ?? '');
        } catch (\JsonException $failure) {
            throw new InvalidArgumentException('Некорректный снимок модели в заявке.', previous: $failure);
        }
    }

    private function fail(ProcessUuid $id, string $reason): void
    {
        $this->runs->failCreatedRunLocked($id, $reason, ProcessUuid::derived('document-analysis-failed:'.$id->value),
            ProcessUuid::derived('document-analysis-failed-project:'.$id->value));
    }
}
