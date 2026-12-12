<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Actions\Procurement\Process\CancelWork;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;

/** Bounded independent producer; admission, fairness, delivery and recovery have one Process owner. */
final readonly class DocumentFeeder implements ReconcileCategory
{
    public function __construct(
        private DocumentWorkRepository $works,
        private DocumentRevalidator $revalidator,
        private AutomaticDownloadPolicy $downloads,
    ) {}

    public function name(): string
    {
        return 'document_intents';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $created = 0;

        foreach ($this->works->orphanedInitialDownloads() as $orphan) {
            $heartbeat?->__invoke();
            $created += (int) $this->revalidator->requeueOrphan($orphan, app(CancelWork::class));
        }

        // Operator demand is independent of automatic analysis and always targets one document.
        foreach ($this->works->pendingManualDownloadDocumentIds() as $documentId) {
            $heartbeat?->__invoke();
            $created += $this->works->activate(documentId: $documentId, manualOnly: true);
        }

        // Initial downloads are granted by AnalysisFeeder. Only existing versions can be revalidated.
        if ($this->downloads->enabled()) {
            foreach ($this->works->dueRevalidationDocumentIds() as $documentId) {
                $heartbeat?->__invoke();
                $created += (int) ($this->revalidator->allocate(documentId: $documentId) !== null);
            }
            foreach ($this->works->pendingDownloadDocumentIds() as $documentId) {
                $heartbeat?->__invoke();
                $created += $this->works->activate(documentId: $documentId);
            }
        }

        // Missing work only: a blocked/failed item keeps its history and cannot be reset by polling.
        foreach ($this->works->missingPreparationDocumentIds() as $documentId) {
            $heartbeat?->__invoke();
            $created += $this->works->prepare(documentId: $documentId);
        }

        return $created;
    }
}
