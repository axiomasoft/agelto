<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class BulkLaunchDocumentAnalysisAction
{
    public function __construct(
        private ManualDocumentAnalysis $manualAnalysis,
        private DocumentAnalysisRequestRepository $requests,
        private DocumentActionRepository $records = new DocumentActionRepository,
    ) {}

    /**
     * @param  iterable<int|string, Document>  $documents
     * @return array{queued: int, skipped: int}
     */
    public function execute(
        User $actor,
        iterable $documents,
        ProcessUuid $commandId,
        PinnedLlmContext $context,
        bool $forceFresh = false,
    ): array {
        if (! $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin')) {
            throw new AuthorizationException('Недостаточно прав для запуска анализа документов.');
        }

        $queued = 0;
        $skipped = 0;

        foreach ($documents as $document) {
            if (
                $document->removed_at !== null
                || ! $this->records->inCatalog($document->id)
                || $this->requests->hasPending($document->id)
            ) {
                $skipped++;

                continue;
            }

            try {
                $this->manualAnalysis->request(
                    documentId: $document->id,
                    commandId: ProcessUuid::derived("bulk-analyze:{$commandId->value}:{$document->id}"),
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
