<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Ai\PrimarySelectionConflict;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

final readonly class SelectPrimaryEstimateAction
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisPromotionRepository $promotions,
        private ProcessTransaction $transactions,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
    ) {}

    public function selectPrimary(SelectPrimaryCommand $command): SelectPrimaryResult
    {
        $commandId = new ProcessUuid($command->commandId);
        $target = new ProcessUuid($command->targetRunId);
        if (trim($command->reason) === '' || in_array($command->reason, ['auto_initial_publish', 'auto_publish'], true)) {
            throw new \InvalidArgumentException('Требуется причина ручного выбора.');
        }

        return $this->transactions->run(function () use ($command, $commandId, $target): SelectPrimaryResult {
            $versionId = $command->documentVersionId;
            $document = LedgerRow::one('SELECT d.id, d.procurement_id, d.current_version_id FROM prc_documents d JOIN prc_document_versions v ON v.document_id=d.id WHERE v.id=? FOR UPDATE OF d', [$versionId]);
            $version = LedgerRow::one('SELECT published_analysis_run_id FROM prc_document_versions WHERE id=? FOR UPDATE', [$versionId]);
            $previous = $this->promotions->findByCommandId($commandId);
            if ($previous !== null) {
                if ($previous->documentVersionId !== $versionId || $previous->activeRunId !== $target->value) {
                    throw new \InvalidArgumentException('Команда уже использована для другого разбора.');
                }

                return $previous;
            }
            if ($version === null || $document?->nullableInt('current_version_id') !== $versionId) {
                throw new \InvalidArgumentException('Версия документа устарела.');
            }
            $run = LedgerRow::one("SELECT encode(r.publication_digest,'hex') AS digest FROM prc_analysis_runs r
                WHERE r.id=? AND r.document_version_id=? AND r.publication_status='published'
                AND EXISTS (SELECT 1 FROM prc_estimates e WHERE e.analysis_run_id=r.id) FOR UPDATE OF r", [$target->value, $versionId]);
            if ($run === null) {
                throw new \InvalidArgumentException('Для этой версии требуется готовая смета.');
            }
            $revision = $this->promotions->currentSelectionRevisionLocked($versionId);
            if ($revision !== $command->expectedSelectionRevision) {
                throw new PrimarySelectionConflict($revision);
            }

            $result = $this->promotions->activateLocked($this->analyses->getRun($target), new ContentHash($run->string('digest')), $commandId,
                $version->nullableString('published_analysis_run_id'), $revision + 1, $command->actorId, $command->reason);

            $documentId = $document->int('id');
            $procurementIds = [];
            $primaryProcId = $document->nullableInt('procurement_id');
            if ($primaryProcId !== null && $primaryProcId > 0) {
                $procurementIds[$primaryProcId] = true;
            }
            foreach (LedgerRow::all(
                'SELECT procurement_id FROM prc_procurement_documents WHERE document_id=? AND removed_at IS NULL ORDER BY procurement_id',
                [$documentId],
            ) as $link) {
                $linkedProcId = $link->int('procurement_id');
                if ($linkedProcId > 0) {
                    $procurementIds[$linkedProcId] = true;
                }
            }
            $sortedProcIds = array_keys($procurementIds);
            sort($sortedProcIds, SORT_NUMERIC);
            $deduplicator = $this->deduplicator ?? app(ProcurementSiblingDeduplicator::class);
            foreach ($sortedProcIds as $procId) {
                $deduplicator->deduplicateEstimatesForProcurementLocked($procId);
            }

            return $result;
        });
    }
}
