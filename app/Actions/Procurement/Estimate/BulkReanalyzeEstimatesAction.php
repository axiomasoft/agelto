<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use InvalidArgumentException;

final readonly class BulkReanalyzeEstimatesAction
{
    public function __construct(
        private ManualDocumentAnalysis $manualAnalysis,
        private DocumentAnalysisRequestRepository $requests,
        private DocumentActionRepository $records = new DocumentActionRepository,
    ) {}

    /**
     * @param  iterable<int|string, Estimate>  $estimates
     * @return array{queued: int, skipped: int}
     */
    public function execute(
        User $actor,
        iterable $estimates,
        ProcessUuid $commandId,
        PinnedLlmContext $context,
        bool $forceFresh = true,
    ): array {
        if (! $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin')) {
            throw new AuthorizationException('Недостаточно прав для повторного анализа смет.');
        }

        if ($estimates instanceof EloquentCollection) {
            $estimates->loadMissing('documentVersion:id,document_id');
        }

        /** @var list<int> $candidateDocumentIds */
        $candidateDocumentIds = [];
        /** @var array<int, true> $seenDocumentIds */
        $seenDocumentIds = [];
        $queued = 0;
        $skipped = 0;

        foreach ($estimates as $estimate) {
            $documentId = $estimate->documentVersion?->document_id;
            if ($documentId === null) {
                $skipped++;

                continue;
            }
            if (isset($seenDocumentIds[$documentId])) {
                continue;
            }
            $seenDocumentIds[$documentId] = true;
            $candidateDocumentIds[] = $documentId;
        }

        if ($candidateDocumentIds === []) {
            return ['queued' => 0, 'skipped' => $skipped];
        }

        $activeIds = $this->records->activeIdsInCatalog($candidateDocumentIds);
        $pendingIds = $this->requests->pendingDocumentIds($candidateDocumentIds);

        foreach ($candidateDocumentIds as $documentId) {
            if (! isset($activeIds[$documentId]) || isset($pendingIds[$documentId])) {
                $skipped++;

                continue;
            }

            try {
                $this->manualAnalysis->request(
                    documentId: $documentId,
                    commandId: ProcessUuid::derived("bulk-reanalyze:{$commandId->value}:{$documentId}"),
                    context: $context,
                    actorId: $actor->id,
                    forceFresh: $forceFresh,
                );
                $queued++;
            } catch (InvalidArgumentException|OperationDenied) {
                $skipped++;
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }
}
