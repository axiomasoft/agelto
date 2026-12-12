<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

/** Allocates durable due cycles only. DocumentFeeder owns activation; ReconcileDaemon owns source recovery. */
final readonly class DocumentRevalidator
{
    public function __construct(
        private ProcessTransaction $transactions,
        private DocumentWorkRepository $works,
        private AutomaticDownloadPolicy $downloads,
    ) {}

    /** Preserve prior transitions; a new pending cycle still needs an independent grant. */
    public function requeueOrphan(LedgerRow $orphan, CancelWork $cancel): bool
    {
        return $this->transactions->run(function () use ($orphan, $cancel): bool {
            $workId = new WorkId(new ProcessUuid($orphan->string('id')));
            $documentId = $orphan->int('document_id');
            $head = $orphan->int('head_generation');
            if (! $this->works->stillOrphaned($workId, $orphan->int('transition_seq'))) {
                return false;
            }

            $result = $cancel->execute($workId, 'initial_download_demand_withdrawn', $orphan->int('transition_seq'));
            if ($result->status !== WorkMutationStatus::Applied) {
                return false;
            }

            return $this->works->ensureAnalysisDownloadLocked($documentId,
                ProcessUuid::derived('requeue-download:'.$workId->value->value), $head);
        });
    }

    /**
     * @param  (Closure(): void)|null  $heartbeat
     */
    public function recoverPreparationSources(?Closure $heartbeat = null, ?ProcessUuid &$cursor = null, int $limit = 50): int
    {
        if (! $this->downloads->enabled()) {
            return 0;
        }

        $rows = $this->works->preparationStorageWaits(afterId: $cursor, limit: $limit);
        if ($rows === [] && $cursor !== null) {
            $cursor = null;
            $rows = $this->works->preparationStorageWaits(limit: $limit);
        }

        $recovered = 0;
        foreach ($rows as $work) {
            $cursor = new ProcessUuid($work->string('id'));
            $heartbeat?->__invoke();
            try {
                $present = Storage::disk($work->string('disk'))->fileExists($work->string('object_key'));
            } catch (FilesystemException) {
                continue;
            }

            if (! $present) {
                $scheduled = $this->transactions->run(fn (): bool => $this->works->ensureAnalysisDownloadLocked(
                    $work->int('document_id'),
                    ProcessUuid::derived('prepare-download-recovery:'.$work->string('id')),
                    $work->int('head_generation'),
                ));
                if ($scheduled) {
                    $recovered++;
                }
            }
        }

        if (count($rows) < $limit) {
            $cursor = null;
        }

        return $recovered;
    }

    public function allocate(int $documentId): ?ProcessUuid
    {
        if ($documentId < 1) {
            throw new \InvalidArgumentException('Document identity required.');
        }
        if (! $this->downloads->enabled()) {
            return null;
        }
        $intent = new ProcessUuid((string) Str::uuid());

        return $this->transactions->run(fn (): ?ProcessUuid => $this->works->allocateRevalidationLocked(
            documentId: $documentId,
            intentId: $intent,
        ));
    }
}
