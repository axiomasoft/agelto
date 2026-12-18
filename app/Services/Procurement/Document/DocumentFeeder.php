<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Actions\Procurement\Process\CancelWork;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;

/** Bounded independent producer; admission, fairness, delivery and recovery have one Process owner. */
final readonly class DocumentFeeder implements ReconcileCategory
{
    public function __construct(
        private DocumentWorkRepository $works,
        private DocumentRevalidator $revalidator,
        private AutomaticDownloadPolicy $downloads,
        private DocumentBackpressure $pressure = new DocumentBackpressure,
    ) {}

    public function name(): string
    {
        return 'document_intents';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $created = 0;
        $this->pressure->observe();

        foreach ($this->works->orphanedInitialDownloads() as $orphan) {
            DaemonStopRequested::checkpoint($heartbeat);
            $created += (int) $this->revalidator->requeueOrphan($orphan, app(CancelWork::class));
        }

        // Operator demand is independent of automatic analysis and always targets one document.
        DaemonStopRequested::checkpoint($heartbeat);
        if (config()->boolean('documents.backpressure.classified')) {
            if ($this->works->pendingManualDownloadDocumentIds() !== []) {
                $created += $this->works->grantManualDownloads(max(1, $this->downloads->initialDemandLimit()));
            }
        } else {
            foreach ($this->works->pendingManualDownloadDocumentIds() as $documentId) {
                DaemonStopRequested::checkpoint($heartbeat);
                $created += $this->works->activate(documentId: $documentId, manualOnly: true);
            }
        }

        // Initial downloads are granted by AnalysisFeeder. Only existing versions can be revalidated.
        if ($this->downloads->enabled()) {
            DaemonStopRequested::checkpoint($heartbeat);
            foreach ($this->works->dueRevalidationDocumentIds() as $documentId) {
                DaemonStopRequested::checkpoint($heartbeat);
                $created += (int) ($this->revalidator->allocate(documentId: $documentId) !== null);
            }
            DaemonStopRequested::checkpoint($heartbeat);
            foreach ($this->works->pendingDownloadDocumentIds() as $documentId) {
                DaemonStopRequested::checkpoint($heartbeat);
                $created += $this->works->activate(documentId: $documentId);
            }
        }

        // Missing work only: a blocked/failed item keeps its history and cannot be reset by polling.
        DaemonStopRequested::checkpoint($heartbeat);
        foreach ($this->works->missingPreparationDocumentIds() as $documentId) {
            DaemonStopRequested::checkpoint($heartbeat);
            $created += $this->works->prepare(documentId: $documentId);
        }

        return $created;
    }
}
