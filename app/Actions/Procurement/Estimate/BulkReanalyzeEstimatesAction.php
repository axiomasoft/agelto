<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class BulkReanalyzeEstimatesAction
{
    public function __construct(
        private ManualDocumentAnalysis $manualAnalysis,
        private DocumentAnalysisRequestRepository $requests,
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

            if (
                ! Document::query()->procurementCatalog()->whereNull('removed_at')->whereKey($documentId)->exists()
                || $this->requests->hasPending($documentId)
            ) {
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
